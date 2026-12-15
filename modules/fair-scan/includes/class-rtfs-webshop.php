<?php
/**
 * What the webshop's customers have to do with a record that is about to be
 * sold by scan (0.7.7): the copies they are paying for, paid for or left in
 * an unpaid order while the stock does not show it yet (claims()), and what
 * took the last copy (last_sale()). Only reads; what an order means is
 * decided in WebshopClaims. Anything that fails counts as "not checked":
 * the sale goes on as before.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\ScanLog;
use RecordToko\FairScan\WebshopClaims;

final class RTFS_Webshop {
	/** Order statuses looked at: every one in which a customer can still get the record. */
	const STATUSES = array( 'pending', 'on-hold', 'processing', 'completed', 'failed', 'checkout-draft' );
	/** The ones in which WooCommerce keeps the stock of the order lowered. */
	const SOLD = array( 'processing', 'completed', 'on-hold' );
	/** Days back, and orders at most. */
	const DAYS  = 7;
	const LIMIT = 20;
	/** Seconds back a sale by scan, or on Discogs, can be the last sale. */
	const SCAN_SALE    = 86400;
	const DISCOGS_SALE = 172800;

	/** @var bool a check failed in this request: logged already */
	private static $failed = false;

	/**
	 * The claims on this record (WebshopClaims::assess()).
	 *
	 * @param int $exclude_order the order of this very scan, when an earlier try made one
	 * @return array|null null: the stock is not managed, or the orders could not be read
	 */
	public static function claims( WC_Product $product, int $exclude_order = 0 ): ?array {
		if ( ! $product->managing_stock() ) {
			return null;
		}
		try {
			$stock_id = (int) $product->get_stock_managed_by_id();
			$open     = self::order_ids( $stock_id, self::STATUSES, "( rs.meta_id IS NULL OR rs.meta_value IN ( '', '0' ) )" );
			$held     = self::held( $stock_id );
			$ids      = array_diff( array_unique( array_merge( $open, array_keys( $held ) ) ), array( $exclude_order ) );
			return WebshopClaims::assess(
				(int) $product->get_stock_quantity(),
				self::lines( $ids, $stock_id, $held ),
				(int) wc_get_held_stock_quantity( $product, $exclude_order ),
				time()
			);
		} catch ( \Throwable $e ) {
			self::failed( $e );
			return null;
		}
	}

	/**
	 * What took the last copy of a record that is out of stock: the newest of
	 * the sales by scan, in the webshop and on Discogs.
	 *
	 * @param int|null $scanned_at when the record was scanned; null: not asked
	 * @return array{source: string, order: ?string, at: ?int, after_scan: ?bool}|null
	 *         source fair, webshop, discogs, or other (none of them known); null: in stock, the
	 *         stock is not managed, or it could not be found out
	 */
	public static function last_sale( WC_Product $product, ?int $scanned_at = null ): ?array {
		if ( ! $product->managing_stock() || (int) $product->get_stock_quantity() > 0 ) {
			return null;
		}
		try {
			$stock_id = (int) $product->get_stock_managed_by_id();
			$sold     = self::order_ids( $stock_id, self::SOLD, 'rs.meta_value > 0' );
			$last     = array(
				'source' => 'other',
				'order'  => null,
				'at'     => null,
			);
			foreach ( array( self::scan_sale( $product ), WebshopClaims::lastSale( self::lines( $sold, $stock_id, array() ), null, time() ), self::discogs_sale( $product ) ) as $sale ) {
				if ( null !== $sale && $sale['at'] > (int) $last['at'] ) {
					$last = array(
						'source' => $sale['source'],
						'order'  => $sale['order'],
						'at'     => $sale['at'],
					);
				}
			}
			return $last + array( 'after_scan' => \RecordToko\FairScan\SaleDecision::firstAtFair( $scanned_at, $last['at'] ) );
		} catch ( \Throwable $e ) {
			self::failed( $e );
			return null;
		}
	}

	/**
	 * The newest orders with a line of this record, in these statuses, whose
	 * stock movement is as asked. From the open orders of the last days, so
	 * the (unindexed) product id of a line is compared for few lines only.
	 *
	 * @param string $moved SQL condition on rs, the line's _reduced_stock
	 * @return int[]
	 */
	private static function order_ids( int $stock_id, array $statuses, string $moved ): array {
		global $wpdb;
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		list( $table, $id, $type, $status, $created ) = $hpos
			? array( $wpdb->prefix . 'wc_orders', 'id', 'type', 'status', 'date_created_gmt' )
			: array( $wpdb->posts, 'ID', 'post_type', 'post_status', 'post_date_gmt' );
		$marks = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WooCommerce's order tables (no API filters on item meta); table and column names and $moved are fixed texts above; every value goes through prepare(), as one array the sniff cannot count; must be fresh at a sale.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT o.{$id} FROM {$table} o
				 INNER JOIN {$wpdb->prefix}woocommerce_order_items oi ON oi.order_id = o.{$id} AND oi.order_item_type = 'line_item'
				 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key IN ( '_product_id', '_variation_id' ) AND pid.meta_value = %s
				 LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta rs ON rs.order_item_id = oi.order_item_id AND rs.meta_key = '_reduced_stock'
				 WHERE o.{$type} = 'shop_order' AND o.{$status} IN ( {$marks} ) AND o.{$created} >= %s AND {$moved}
				 ORDER BY o.{$id} DESC LIMIT %d",
				array_merge(
					array( (string) $stock_id ),
					array_map(
						static function ( string $s ): string {
							return 'wc-' . $s;
						},
						$statuses
					),
					array( gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS ), self::LIMIT )
				)
			)
		);
		// phpcs:enable
		self::check();
		return array_map( 'intval', (array) $ids );
	}

	/** @return array<int,int> order id => copies WooCommerce holds for it now ("Hold stock") */
	private static function held( int $stock_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's own reservation table, the way it reads it itself; must be fresh at a sale.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, stock_quantity FROM {$wpdb->wc_reserved_stock} WHERE product_id = %d AND expires > NOW()", $stock_id ) );
		self::check();
		$held = array();
		foreach ( (array) $rows as $row ) {
			$held[ (int) $row->order_id ] = (int) $row->stock_quantity;
		}
		return $held;
	}

	/** A query the database refused (wpdb returns nothing then) is a failure, not "no orders". */
	private static function check(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( esc_html( $wpdb->last_error ) );
		}
	}

	/**
	 * The orders as WebshopClaims reads them.
	 *
	 * @param int[]          $ids
	 * @param array<int,int> $held order id => copies held for it
	 */
	private static function lines( array $ids, int $stock_id, array $held ): array {
		$lines = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && in_array( $order->get_status(), self::STATUSES, true ) ) {
				$lines[] = self::line( $order, $stock_id, $held[ $id ] ?? 0 );
			}
		}
		return $lines;
	}

	private static function line( WC_Order $order, int $stock_id, int $held ): array {
		$qty     = 0;
		$reduced = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! in_array( $stock_id, array( (int) $item->get_product_id(), (int) $item->get_variation_id() ), true ) ) {
				continue;
			}
			// A copy refunded and put back no longer counts as taken off the stock, nor as sold.
			$qty     += (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
			$reduced += max( 0, (int) $item->get_meta( '_reduced_stock', true ) );
		}
		$store = $order->get_data_store();
		if ( is_object( $store ) && is_callable( array( $store, 'get_stock_reduced' ) ) && $store->get_stock_reduced( (int) $order->get_id() ) ) {
			// WooCommerce has lowered the stock for this order. A line it passed over
			// then (a stock that was not managed at the time) stays passed over.
			$qty = min( $qty, $reduced );
		}
		$created = $order->get_date_created();
		$paid    = $order->get_date_paid();
		return array(
			'order'   => (int) $order->get_id(),
			'number'  => (string) $order->get_order_number(),
			'status'  => $order->get_status(),
			'fair'    => 'rtfs' === $order->get_created_via() || '' !== (string) $order->get_meta( '_rtfs_scan_id' ),
			'created' => $created ? (int) $created->getTimestamp() : 0,
			'paid'    => $paid ? (int) $paid->getTimestamp() : null,
			'qty'     => $qty,
			'reduced' => $reduced,
			'held'    => $held,
		);
	}

	/** The newest sale of this record by scan that was not undone. */
	private static function scan_sale( WC_Product $product ): ?array {
		$raw   = get_option( 'rtfs_scan_log', array() );
		$scans = ScanLog::fromArray( is_array( $raw ) ? $raw : array() );
		$at    = 0;
		foreach ( $scans->toArray() as $id => $scan ) {
			if ( 'sell' === $scan['action'] && $scan['product'] === (int) $product->get_id() && $scan['time'] > max( $at, time() - self::SCAN_SALE ) && ! $scans->has( 'undo:' . $id ) ) {
				$at = $scan['time'];
			}
		}
		return 0 === $at ? null : array(
			'source' => 'fair',
			'order'  => null,
			'at'     => $at,
		);
	}

	/**
	 * The newest sale of this record on Discogs that the shop took off, from
	 * RecordToko's log. A record whose link the daily run archived after that
	 * sale goes by its most recent archived link.
	 */
	private static function discogs_sale( WC_Product $product ): ?array {
		global $wpdb;
		$listing = (int) $product->get_meta( '_recordtoko_listing_id' );
		if ( $listing <= 0 ) {
			$history  = json_decode( (string) $product->get_meta( '_recordtoko_listing_history' ), true );
			$archived = is_array( $history ) && array() !== $history ? end( $history ) : null;
			$listing  = is_array( $archived ) ? (int) ( $archived['listing_id'] ?? 0 ) : 0;
		}
		$skus    = array_values( array_unique( array_filter( array( (string) $product->get_sku(), $listing > 0 ? 'RTK-' . $listing : '' ) ) ) );
		if ( array() === $skus ) {
			return null;
		}
		$marks = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own plugin table, index sku_action.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT time, detail FROM {$wpdb->prefix}recordtoko_log WHERE action = %s AND sku IN ( {$marks} ) ORDER BY id DESC LIMIT 1", array_merge( array( 'discogs-sale' ), $skus ) ) );
		self::check();
		$at = $row ? (int) strtotime( get_gmt_from_date( $row->time ) . ' UTC' ) : 0; // the log keeps the shop's own time
		if ( $at < time() - self::DISCOGS_SALE ) {
			return null;
		}
		return array(
			'source' => 'discogs',
			'order'  => preg_match( '/\(order ([^,)]+)/', (string) $row->detail, $m ) ? $m[1] : null,
			'at'     => $at,
		);
	}

	/** One line in RecordToko's log per request: whoever scans goes on, whoever looks after the shop can see why nothing was checked. */
	private static function failed( \Throwable $e ): void {
		if ( self::$failed || ! class_exists( 'RecordToko_WP_Change_Logger' ) ) {
			return;
		}
		self::$failed = true;
		( new RecordToko_WP_Change_Logger() )->log( '-', 'fair-scan-check', sprintf( 'scan app: the webshop orders could not be checked (%s)', $e->getMessage() ) );
	}
}
