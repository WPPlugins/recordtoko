<?php
/**
 * Fair sale and undo. Decisions come from SaleDecision; this class only reads
 * the product, applies the decision and records the scan id so a replayed
 * scan changes stock once.
 *
 * Stock is written ONLY through $product->set_stock_quantity() + save():
 * that fires woocommerce_product_object_updated_props, on which RecordToko
 * queues the Discogs push (single copy → Draft, more copies → quantity down,
 * back in stock → For Sale). wc_update_product_stock() would bypass it.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\LockToken;
use RecordToko\FairScan\ModeLog;
use RecordToko\FairScan\SaleDecision;
use RecordToko\FairScan\ScanLog;

final class RTFS_Sales {
	const LOG_OPTION   = 'rtfs_scan_log';
	const ORDER_OPTION = 'rtfs_record_order';
	/** When the shop switched between Fair and Shop mode (ModeLog), 0.7.6. */
	const MODE_LOG_OPTION = 'rtfs_record_order_log';
	const LOCK_NAME    = '_rtfs_lock';
	const LOCK_TTL     = 10;  // seconds before a lock counts as abandoned
	const LOCK_WAIT    = 50;  // tries × 100 ms
	/**
	 * Product meta: the latest scan ids that changed this product's stock in
	 * Fair mode ("<scan id>" for a sale, "undo:<scan id>" for an undo),
	 * written in the same save as the stock (0.7.6). It tells a retry of a
	 * request that died whether its own stock write happened.
	 */
	const SCANS_META = '_rtfs_scans';
	const SCANS_KEEP = 20;
	/** Order statuses in which WooCommerce keeps the stock of the order lowered. */
	const LIVE = array( 'completed', 'processing', 'on-hold' );

	/**
	 * $scanned_at (0.7.6): when the phone scanned it, on the shop's clock;
	 * null = now. A scan that waited on a phone without a connection is
	 * booked in the mode the shop was in at that moment (ModeLog), and in
	 * Shop mode its order gets that date.
	 *
	 * @return array{result: string, stock: ?int, summary: ?array, order_mode: bool}
	 *         result: sell|duplicate|unmanaged|already_offline|not_found|busy;
	 *         order_mode: the mode the shop is in now, for the app's banner
	 */
	public static function sell( int $product_id, string $scan_id, ?int $scanned_at = null ): array {
		$lock = self::lock();
		if ( null === $lock ) {
			return array(
				'result'     => 'busy',
				'stock'      => null,
				'summary'    => null,
				'order_mode' => self::order_mode(),
			);
		}
		$order_id  = 0;
		$new_stock = null;
		try {
			$product  = RTFS_Products::get( $product_id );
			$log      = self::load_log();
			$stock    = $product && $product->managing_stock() ? $product->get_stock_quantity() : null;
			$entry    = $log->get( $scan_id );
			$done     = self::sale_done( $entry, $scan_id, $product, null === $stock ? null : (int) $stock );
			$decision = SaleDecision::decide(
				null !== $product,
				$product ? (bool) $product->managing_stock() : false,
				null === $stock ? null : (int) $stock,
				$done
			);
			if ( $done && 'intent' === $entry['action'] ) {
				// The earlier request wrote the stock but died before logging it.
				$log->add( $scan_id, 'sell', $product_id, (int) $entry['time'], $entry );
				self::save_log( $log );
			}
			if ( 'sell' === $decision['action'] ) {
				$copies = max( 0, (int) get_post_meta( $product_id, '_recordtoko_last_qty', true ) );
				$extra  = array(
					'copies' => $copies,
					'target' => (int) $decision['new_stock'],
					'user'   => get_current_user_id(),
				);
				// An order an earlier try of this scan made but never got the stock
				// lowered for: that one is completed now, not a second one made.
				// One the shop cancelled, refunded or trashed meanwhile stays as it is.
				$order = null !== $entry && 'intent' === $entry['action'] ? self::scan_order( (int) $entry['order'], $scan_id ) : null;
				if ( $order && ! in_array( $order->get_status(), array_merge( array( 'pending' ), self::LIVE ), true ) ) {
					$order = null;
				}
				// Intent first: if this request dies after the stock write, the
				// replay finds the proof of it (sale_done()) and answers "duplicate".
				$log->add( $scan_id, 'intent', $product_id, time(), $extra + array( 'order' => $order ? (int) $order->get_id() : 0 ) );
				self::save_log( $log );
				if ( self::order_mode_at( $scanned_at ) ) {
					if ( null === $order ) {
						$order = self::new_order( $scan_id );
						// The intent knows its order as soon as it exists.
						$log->add( $scan_id, 'intent', $product_id, time(), $extra + array( 'order' => (int) $order->get_id() ) );
						self::save_log( $log );
					}
					$order_id = self::complete_order( $order, $product, $scanned_at );
					$product  = RTFS_Products::get( $product_id );
				} else {
					$product->set_stock_quantity( (int) $decision['new_stock'] );
					$product->update_meta_data( self::SCANS_META, self::with_scan( $product, $scan_id ) );
					$product->save();
					if ( null !== $scanned_at && self::order_mode() ) {
						self::log_fair_by_age( $product, $scan_id, $scanned_at );
					}
				}
				$new_stock = $product ? (int) $product->get_stock_quantity() : (int) $decision['new_stock'];
				$log->add( $scan_id, 'sell', $product_id, time(), $extra + array( 'order' => $order_id ) );
				$log->prune( time() );
				self::save_log( $log );
			}
		} finally {
			self::unlock( $lock );
		}
		if ( 'sell' === $decision['action'] ) {
			/**
			 * A fair sale lowered the stock by one.
			 *
			 * @param int $product_id
			 * @param int $new_stock
			 * @param int $order_id   0 unless "record as order" is on.
			 */
			do_action( 'rtfs_after_sell', $product_id, (int) $new_stock, $order_id );
		}
		return array(
			'result'     => $decision['action'],
			'stock'      => $product && $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			'summary'    => $product ? RTFS_Products::summary( $product ) : null,
			'order_mode' => self::order_mode(),
		);
	}

	/**
	 * @return array{result: string, stock: ?int, hint: string, message: string, summary: ?array}
	 *         result: restore|nothing|not_found|busy; hint: raise_discogs_qty
	 *         (raise the Discogs quantity by hand), order_closed (0.7.6: the
	 *         shop already cancelled or refunded the sale's order, nothing
	 *         was changed) or ''
	 */
	public static function undo( int $product_id, string $scan_id ): array {
		$lock = self::lock();
		if ( null === $lock ) {
			return array(
				'result'     => 'busy',
				'stock'      => null,
				'hint'       => '',
				'message'    => '',
				'summary'    => null,
				'order_mode' => self::order_mode(),
			);
		}
		$order_id = 0;
		try {
			$product  = RTFS_Products::get( $product_id );
			$log      = self::load_log();
			$sold     = $log->get( $scan_id );
			$undo_key = 'undo:' . $scan_id;
			$undo     = $log->get( $undo_key ); // 'undo' when done; 'undo_intent' when an earlier try died (0.7.6)
			$stock    = $product && $product->managing_stock() ? $product->get_stock_quantity() : null;
			$linked   = $product && '' !== (string) $product->get_meta( '_recordtoko_listing_id' )
				&& '0' !== (string) $product->get_meta( '_recordtoko_sync_to_discogs' );
			$decision = SaleDecision::undo(
				null !== $product,
				$product ? (bool) $product->managing_stock() : false,
				null === $stock ? null : (int) $stock,
				null !== $sold && (int) $sold['product'] === $product_id && self::sale_done( $sold, $scan_id, $product, null === $stock ? null : (int) $stock ),
				null !== $undo && 'undo_intent' !== $undo['action'],
				SaleDecision::copiesForHint(
					$linked,
					null === $sold ? null : $sold['copies'],
					max( 0, (int) get_post_meta( $product_id, '_recordtoko_last_qty', true ) )
				)
			);
			if ( 'restore' === $decision['action'] ) {
				$sale_order = self::scan_order( (int) $sold['order'], $scan_id );
				// An earlier try of this undo died: whether it got as far as its stock
				// write shows on the order (no longer keeping the stock lowered) or,
				// in Fair mode, on the product (SCANS_META, written in the same save).
				$earlier = null !== $undo && ( $sale_order ? ! self::stock_reduced( $sale_order ) : self::marked( $product, $undo_key ) );
				if ( $earlier ) {
					$order_id = $sale_order ? (int) $sale_order->get_id() : 0;
				} elseif ( $sale_order && ! in_array( $sale_order->get_status(), self::LIVE, true ) ) {
					// The shop already cancelled or refunded the order in WooCommerce,
					// which put the copy back (or chose not to): the stock is left as it
					// is, and the app says why (0.7.6).
					$decision = array(
						'action'    => 'nothing',
						'new_stock' => null,
						'hint'      => 'order_closed',
					);
				} else {
					// Intent first: if this request dies after the stock write, the
					// replay finds the proof of it and writes nothing again.
					$log->add(
						$undo_key,
						'undo_intent',
						$product_id,
						time(),
						array(
							'user'   => get_current_user_id(),
							'target' => (int) $decision['new_stock'],
						)
					);
					self::save_log( $log );
					$order = self::order_for_scan( (int) $sold['order'], $scan_id );
					if ( $order ) {
						$order_id = (int) $order->get_id();
						// Cancelling restores the stock through WooCommerce itself.
						$order->update_status( 'cancelled', __( 'Fair sale undone.', 'recordtoko' ) );
						$product = RTFS_Products::get( $product_id );
					} else {
						$product->set_stock_quantity( (int) $decision['new_stock'] );
						$product->update_meta_data( self::SCANS_META, self::with_scan( $product, $undo_key ) );
						$product->save();
					}
				}
				$log->add( $undo_key, 'undo', $product_id, time(), array( 'user' => get_current_user_id() ) );
				$log->prune( time() );
				self::save_log( $log );
			}
		} finally {
			self::unlock( $lock );
		}
		$new_stock = $product && $product->managing_stock() ? (int) $product->get_stock_quantity() : null;
		$message   = '';
		if ( 'restore' === $decision['action'] ) {
			/**
			 * A fair sale was undone: the stock went up by one.
			 *
			 * @param int $product_id
			 * @param int $new_stock
			 * @param int $order_id   the cancelled order, 0 without order mode.
			 */
			do_action( 'rtfs_after_undo', $product_id, (int) $new_stock, $order_id );
			/** Extra text for the app after an undo (e.g. "raise bol.com yourself"). */
			$message = (string) apply_filters( 'rtfs_undo_message', '', $product_id, (int) $new_stock );
		}
		return array(
			'result'     => $decision['action'],
			'stock'      => $new_stock,
			'hint'       => $decision['hint'],
			'message'    => $message,
			'summary'    => $product ? RTFS_Products::summary( $product ) : null,
			'order_mode' => self::order_mode(),
		);
	}

	public static function order_mode(): bool {
		return '1' === (string) get_option( self::ORDER_OPTION, '0' );
	}

	/** Shop mode (true) or Fair mode (false) at $time (the shop's clock); null = now. */
	public static function order_mode_at( ?int $time ): bool {
		$now = self::order_mode();
		return null === $time ? $now : ModeLog::at( (array) get_option( self::MODE_LOG_OPTION, array() ), $time, $now );
	}

	/**
	 * A sale the shop's Shop mode would have made an order of, booked in Fair
	 * mode (stock only, no order) because the phone says it was scanned
	 * before the switch (0.7.6). One line in RecordToko's log, so it stays
	 * visible after the scan log forgets it.
	 */
	private static function log_fair_by_age( WC_Product $product, string $scan_id, int $scanned_at ): void {
		if ( ! class_exists( 'RecordToko_WP_Change_Logger' ) ) {
			return;
		}
		$sku = (string) $product->get_sku();
		( new RecordToko_WP_Change_Logger() )->log(
			'' !== $sku ? $sku : '-',
			'fair-scan-sale',
			sprintf(
				'scan app: product %1$d sold by user %2$d without an order (scan %3$s, scanned %4$s UTC, before the switch to Shop mode)',
				(int) $product->get_id(),
				(int) get_current_user_id(),
				$scan_id,
				gmdate( 'Y-m-d H:i', $scanned_at )
			)
		);
	}

	/** update_option_rtfs_record_order: remembers when the shop switched modes. */
	public static function mode_changed( $old, $new ): void {
		$shop = '1' === (string) $new;
		if ( ( '1' === (string) $old ) === $shop ) {
			return;
		}
		update_option( self::MODE_LOG_OPTION, ModeLog::changed( (array) get_option( self::MODE_LOG_OPTION, array() ), time(), $shop ), false );
	}

	/** add_option_rtfs_record_order: the first save; before it the shop was in Fair mode (the default). */
	public static function mode_added( $option, $value ): void {
		self::mode_changed( '0', $value );
	}

	/** Completed order for one copy; WooCommerce lowers the stock itself. */
	/**
	 * Shop mode records every scan as an order; WooCommerce would mail the shop
	 * a "New order" for each one. Not for these: filterable for who wants them.
	 *
	 * @param bool          $enabled
	 * @param WC_Order|null $order
	 */
	public static function no_new_order_mail( $enabled, $order = null ) {
		if ( $order instanceof WC_Order && 'rtfs' === $order->get_created_via() ) {
			return (bool) apply_filters( 'rtfs_new_order_email', false, $order );
		}
		return $enabled;
	}

	/** A new, empty order for this scan; complete_order() fills and completes it. */
	private static function new_order( string $scan_id ): WC_Order {
		$order = wc_create_order( array( 'created_via' => 'rtfs' ) );
		if ( is_wp_error( $order ) ) {
			throw new RuntimeException( esc_html( $order->get_error_message() ) );
		}
		$order->update_meta_data( '_rtfs_scan_id', $scan_id );
		$order->save();
		return $order;
	}

	/**
	 * Completes the scan's order for one copy; WooCommerce lowers the stock
	 * itself. An order an earlier try left behind is finished where it
	 * stopped: still pending, it gets its line and is completed; already
	 * completed without its stock lowered, WooCommerce lowers it now.
	 */
	private static function complete_order( WC_Order $order, WC_Product $product, ?int $scanned_at ): int {
		if ( in_array( $order->get_status(), self::LIVE, true ) ) {
			if ( function_exists( 'wc_maybe_reduce_stock_levels' ) ) {
				wc_maybe_reduce_stock_levels( (int) $order->get_id() );
			}
			return (int) $order->get_id();
		}
		if ( ! $order->get_items() ) {
			$order->add_product( $product, 1 );
		}
		// With taxes, so the total is the shop price also in a shop that charges
		// normal VAT (the order has no address: WooCommerce uses the shop's base
		// address). Products under the margin scheme or exemption are not taxable.
		$order->calculate_totals( true );
		if ( null !== $scanned_at && $scanned_at < time() - 60 ) {
			// Sent later from a phone without a connection: the order is dated when it was sold.
			$order->set_date_created( $scanned_at );
			$order->set_date_paid( $scanned_at );
		}
		$order->save();
		$order->add_order_note( __( 'Fair sale', 'recordtoko' ) );
		$order->update_status( 'completed' );
		return (int) $order->get_id();
	}

	/**
	 * Whether this scan's sale already happened (0.7.6). A logged 'sell' did.
	 * An 'intent' (the request died before the final log write) did only with
	 * proof besides the stock, which another sale can have lowered meanwhile:
	 * see SaleDecision::intentDone().
	 */
	private static function sale_done( ?array $entry, string $scan_id, ?WC_Product $product, ?int $stock ): bool {
		if ( null === $entry || 'intent' !== $entry['action'] ) {
			return SaleDecision::scanDone( $entry, $stock );
		}
		$order = self::scan_order( (int) $entry['order'], $scan_id );
		return SaleDecision::intentDone( $entry, $stock, null !== $product && self::marked( $product, $scan_id ), $order ? self::stock_reduced( $order ) : null );
	}

	/** Whether this scan id is among the product's latest stock writes (SCANS_META). */
	private static function marked( WC_Product $product, string $scan_id ): bool {
		return in_array( $scan_id, (array) $product->get_meta( self::SCANS_META ), true );
	}

	/** SCANS_META with $scan_id added: the latest SCANS_KEEP, newest last. */
	private static function with_scan( WC_Product $product, string $scan_id ): array {
		$scans   = array_values( array_diff( array_filter( (array) $product->get_meta( self::SCANS_META ), 'is_string' ), array( $scan_id ) ) );
		$scans[] = $scan_id;
		return array_slice( $scans, -self::SCANS_KEEP );
	}

	/** Whether WooCommerce lowered the stock for this order (and has not put it back). */
	private static function stock_reduced( WC_Order $order ): bool {
		$store = $order->get_data_store();
		if ( is_object( $store ) && method_exists( $store, 'get_stock_reduced' ) ) {
			return (bool) $store->get_stock_reduced( (int) $order->get_id() );
		}
		return in_array( $order->get_status(), self::LIVE, true );
	}

	/**
	 * The order this fair sale created, in any status, or null. Only ever the
	 * order id that was stored with the scan, and only if it carries the same
	 * scan id: an undo must never touch a webshop customer's order. (No order
	 * search: wc_get_orders ignores meta_query on the posts order storage.)
	 */
	private static function scan_order( int $order_id, string $scan_id ): ?WC_Order {
		if ( $order_id <= 0 ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $scan_id !== (string) $order->get_meta( '_rtfs_scan_id' ) ) {
			return null;
		}
		return $order;
	}

	/** The order this fair sale created, while it still keeps the stock lowered; else null. */
	private static function order_for_scan( int $order_id, string $scan_id ): ?WC_Order {
		$order = self::scan_order( $order_id, $scan_id );
		return $order && in_array( $order->get_status(), self::LIVE, true ) ? $order : null;
	}

	/**
	 * The daily clean-up (RecordToko_Fair_Scan_Module::prune_scan_log(),
	 * 0.7.6): scans older than 30 days leave the log even when nobody scans
	 * for months, as the privacy text says. Under the sale lock; when a sale
	 * holds it, the next day's run does it.
	 *
	 * @return bool true when old scans were removed.
	 */
	public static function prune_log(): bool {
		$token = self::lock();
		if ( null === $token ) {
			return false;
		}
		try {
			$log    = self::load_log();
			$before = count( $log->toArray() );
			$log->prune( time() );
			if ( count( $log->toArray() ) === $before ) {
				return false; // nothing old: no write
			}
			self::save_log( $log );
			return true;
		} finally {
			self::unlock( $token );
		}
	}

	private static function load_log(): ScanLog {
		wp_cache_delete( self::LOG_OPTION, 'options' ); // fresh copy inside the lock
		$raw = get_option( self::LOG_OPTION, array() );
		return ScanLog::fromArray( is_array( $raw ) ? $raw : array() );
	}

	private static function save_log( ScanLog $log ): void {
		update_option( self::LOG_OPTION, $log->toArray(), false );
	}

	/**
	 * One global lock for sell/undo: INSERT IGNORE on the unique option_name is
	 * atomic, unlike transients or add_option (ON DUPLICATE KEY UPDATE). It
	 * guards both the last copy of a record and the shared scan log.
	 */
	private static function lock(): ?string {
		global $wpdb;
		$mine = bin2hex( random_bytes( 6 ) );
		for ( $i = 0; $i < self::LOCK_WAIT; $i++ ) {
			$now   = time();
			$token = LockToken::make( $now, $mine );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row must be atomic and bypass the options cache.
			$got   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_NAME, $token ) );
			if ( 1 === (int) $got ) {
				return $token;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row must be atomic and bypass the options cache.
			$held  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_NAME ) );
			$since = LockToken::since( $held );
			if ( $since > 0 && $since < $now - self::LOCK_TTL ) {
				// Abandoned: remove exactly that row, never one taken since.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row must be atomic and bypass the options cache.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_NAME, $held ) );
				continue;
			}
			usleep( 100000 );
		}
		return null;
	}

	/** Only our own lock: after a takeover (TTL) the row belongs to someone else. */
	private static function unlock( string $token ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row must be atomic and bypass the options cache.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_NAME, $token ) );
	}
}

function rtfs_sell( int $product_id, string $scan_id, ?int $scanned_at = null ): array {
	return RTFS_Sales::sell( $product_id, $scan_id, $scanned_at );
}

function rtfs_undo( int $product_id, string $scan_id ): array {
	return RTFS_Sales::undo( $product_id, $scan_id );
}
