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
use RecordToko\FairScan\SaleDecision;
use RecordToko\FairScan\ScanLog;

final class RTFS_Sales {
	const LOG_OPTION   = 'rtfs_scan_log';
	const ORDER_OPTION = 'rtfs_record_order';
	const LOCK_NAME    = '_rtfs_lock';
	const LOCK_TTL     = 10;  // seconds before a lock counts as abandoned
	const LOCK_WAIT    = 50;  // tries × 100 ms

	/**
	 * @return array{result: string, stock: ?int, summary: ?array}
	 *         result: sell|duplicate|unmanaged|already_offline|not_found|busy
	 */
	public static function sell( int $product_id, string $scan_id ): array {
		$lock = self::lock();
		if ( null === $lock ) {
			return array(
				'result'  => 'busy',
				'stock'   => null,
				'summary' => null,
			);
		}
		$order_id  = 0;
		$new_stock = null;
		try {
			$product  = RTFS_Products::get( $product_id );
			$log      = self::load_log();
			$stock    = $product && $product->managing_stock() ? $product->get_stock_quantity() : null;
			$entry    = $log->get( $scan_id );
			$done     = SaleDecision::scanDone( $entry, null === $stock ? null : (int) $stock );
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
				// Intent first: if this request dies after the stock write, the
				// replay sees the stock at its target and answers "duplicate".
				$log->add( $scan_id, 'intent', $product_id, time(), $extra );
				self::save_log( $log );
				if ( self::order_mode() ) {
					$order_id = self::create_order( $product, $scan_id );
					$product  = RTFS_Products::get( $product_id );
				} else {
					$product->set_stock_quantity( (int) $decision['new_stock'] );
					$product->save();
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
			'result'  => $decision['action'],
			'stock'   => $product && $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			'summary' => $product ? RTFS_Products::summary( $product ) : null,
		);
	}

	/**
	 * @return array{result: string, stock: ?int, hint: string, message: string, summary: ?array}
	 *         result: restore|nothing|not_found|busy
	 */
	public static function undo( int $product_id, string $scan_id ): array {
		$lock = self::lock();
		if ( null === $lock ) {
			return array(
				'result'  => 'busy',
				'stock'   => null,
				'hint'    => '',
				'message' => '',
				'summary' => null,
			);
		}
		$order_id = 0;
		try {
			$product  = RTFS_Products::get( $product_id );
			$log      = self::load_log();
			$sold     = $log->get( $scan_id );
			$stock    = $product && $product->managing_stock() ? $product->get_stock_quantity() : null;
			$linked   = $product && '' !== (string) $product->get_meta( '_recordtoko_listing_id' )
				&& '0' !== (string) $product->get_meta( '_recordtoko_sync_to_discogs' );
			$decision = SaleDecision::undo(
				null !== $product,
				$product ? (bool) $product->managing_stock() : false,
				null === $stock ? null : (int) $stock,
				null !== $sold && (int) $sold['product'] === $product_id && SaleDecision::scanDone( $sold, null === $stock ? null : (int) $stock ),
				$log->has( 'undo:' . $scan_id ),
				SaleDecision::copiesForHint(
					$linked,
					null === $sold ? null : $sold['copies'],
					max( 0, (int) get_post_meta( $product_id, '_recordtoko_last_qty', true ) )
				)
			);
			if ( 'restore' === $decision['action'] ) {
				$order = self::order_for_scan( (int) $sold['order'], $scan_id );
				if ( $order ) {
					$order_id = (int) $order->get_id();
					// Cancelling restores the stock through WooCommerce itself.
					$order->update_status( 'cancelled', __( 'Fair sale undone.', 'recordtoko' ) );
					$product = RTFS_Products::get( $product_id );
				} else {
					$product->set_stock_quantity( (int) $decision['new_stock'] );
					$product->save();
				}
				$log->add( 'undo:' . $scan_id, 'undo', $product_id, time(), array( 'user' => get_current_user_id() ) );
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
			'result'  => $decision['action'],
			'stock'   => $new_stock,
			'hint'    => $decision['hint'],
			'message' => $message,
			'summary' => $product ? RTFS_Products::summary( $product ) : null,
		);
	}

	public static function order_mode(): bool {
		return '1' === (string) get_option( self::ORDER_OPTION, '0' );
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

	private static function create_order( WC_Product $product, string $scan_id ): int {
		$order = wc_create_order( array( 'created_via' => 'rtfs' ) );
		if ( is_wp_error( $order ) ) {
			throw new RuntimeException( esc_html( $order->get_error_message() ) );
		}
		$order->add_product( $product, 1 );
		$order->update_meta_data( '_rtfs_scan_id', $scan_id );
		// With taxes, so the total is the shop price also in a shop that charges
		// normal VAT (the order has no address: WooCommerce uses the shop's base
		// address). Products under the margin scheme or exemption are not taxable.
		$order->calculate_totals( true );
		$order->save();
		$order->add_order_note( __( 'Fair sale', 'recordtoko' ) );
		$order->update_status( 'completed' );
		return (int) $order->get_id();
	}

	/**
	 * The order this fair sale created, or null. Only ever the order id that
	 * was stored with the scan, and only if it carries the same scan id: an
	 * undo must never touch a webshop customer's order. (No order search:
	 * wc_get_orders ignores meta_query on the posts order storage.)
	 */
	private static function order_for_scan( int $order_id, string $scan_id ): ?WC_Order {
		if ( $order_id <= 0 ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $scan_id !== (string) $order->get_meta( '_rtfs_scan_id' ) ) {
			return null;
		}
		return in_array( $order->get_status(), array( 'completed', 'processing', 'on-hold' ), true ) ? $order : null;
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

function rtfs_sell( int $product_id, string $scan_id ): array {
	return RTFS_Sales::sell( $product_id, $scan_id );
}

function rtfs_undo( int $product_id, string $scan_id ): array {
	return RTFS_Sales::undo( $product_id, $scan_id );
}
