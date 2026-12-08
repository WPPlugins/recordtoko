<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Listens to WooCommerce events (paid orders, stock reductions, price/stock
 * edits) and queues the matching Discogs writes as background actions. All
 * actual Discogs traffic goes through \RecordToko\DiscogsWriter, which
 * honours practice mode.
 *
 * Copies model. A Discogs listing has N copies (_recordtoko_last_qty, the
 * quantity as last read; 0 = never read, treated as one copy). Shop sales
 * that Discogs does not reflect yet are counted per product in
 * _recordtoko_pending; the Discogs target quantity is max(0, N - pending).
 * _recordtoko_last_shop_stock is the shop stock as the plugin last saw it,
 * so a hand edit of the stock can be turned into a pending delta.
 *
 * Every shop-side stock movement reaches pending through exactly one door,
 * so nothing is ever counted twice:
 *
 *  - order stock (reduce, restore, refund restock): sync_booked() mirrors
 *    WooCommerce's own per-line-item _reduced_stock into the item meta
 *    _recordtoko_booked and books the difference. Idempotent, so it does
 *    not matter how often or in which order WooCommerce's hooks fire.
 *  - hand edits saved through the product object (product screen, quick
 *    edit, REST): on_product_updated() books the delta against the baseline.
 *  - direct stock writes (wc_update_product_stock: orders, bulk edit,
 *    third-party stock tools): never a hand edit, so on_direct_stock_write()
 *    only moves the baseline. That hook fires before WooCommerce saves the
 *    product, which is what keeps the order door and the hand-edit door
 *    apart: current WooCommerce bypasses the change tracker for direct
 *    writes (no stock_quantity in the updated props), and should a version
 *    ever report it, the baseline already equals the new stock and the
 *    delta is 0.
 *
 * "Sold is sold": this class never raises a Discogs quantity or shop stock
 * on the strength of a status alone. Booking (pending, last seen stock) is
 * plain bookkeeping and always runs; only the Discogs writes are gated by
 * the push setting and practice mode.
 */
class RecordToko_Order_Listener {
    /** True while RecordToko itself is writing products, to break echo loops. */
    public static $suppress = false;

    public static function init(): void {
        add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_paid' ) );
        add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_paid' ) );
        add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_paid' ) );
        add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_order_reversed' ) );
        add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_order_reversed' ) );
        add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'on_order_stock_changed' ) );
        add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'on_order_stock_changed' ) );
        add_action( 'woocommerce_restock_refunded_item', array( __CLASS__, 'on_refund_restocked' ), 10, 4 );
        add_action( 'woocommerce_updated_product_stock', array( __CLASS__, 'on_direct_stock_write' ) );
        add_action( 'woocommerce_update_order', array( __CLASS__, 'on_order_saved' ), 10, 2 );
        add_action( 'woocommerce_before_delete_order_item', array( __CLASS__, 'on_item_deleted' ) );
        add_action( 'init', array( __CLASS__, 'mark_legacy_lines' ) );
        // The booking markers are bookkeeping, not something to edit on the order screen.
        add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_booking_meta' ) );
        // WooCommerce's "Duplicate" must not copy a Discogs link or its bookkeeping.
        add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'exclude_from_duplicate' ), 10, 2 );
        add_filter( 'woocommerce_update_product_stock_query', array( __CLASS__, 'remember_stock_before_write' ), 10, 2 );
        add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'on_bulk_edit_saved' ) );
        add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'capture_baseline' ) );
        add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'on_product_updated' ), 10, 2 );
        add_action( 'recordtoko_push_pause', array( __CLASS__, 'push_pause' ), 10, 2 );
        add_action( 'recordtoko_push_resume', array( __CLASS__, 'push_resume' ), 10, 2 );
        add_action( 'recordtoko_push_qty', array( __CLASS__, 'push_qty' ), 10, 3 );
        add_action( 'recordtoko_push_price', array( __CLASS__, 'push_price' ) );
    }

    private static function push_enabled(): bool {
        $s = RecordToko_Sync_Scheduler::sync_settings();
        return '1' === $s['enabled_push']
            && '' !== (string) get_option( 'recordtoko_token', '' )
            && function_exists( 'as_enqueue_async_action' );
    }

    /** Returns listing id for a syncable RecordToko product, or 0. */
    private static function syncable_listing( $product ): int {
        if ( ! $product ) {
            return 0;
        }
        $listing = (string) $product->get_meta( '_recordtoko_listing_id' );
        if ( '' === $listing ) {
            return 0;
        }
        if ( '0' === (string) $product->get_meta( '_recordtoko_sync_to_discogs' ) ) {
            return 0; // per-record "do not list on Discogs" switch
        }
        return (int) $listing;
    }

    private static function queue_once( string $hook, array $args ): void {
        if ( false === as_has_scheduled_action( $hook, $args, RecordToko_Sync_Scheduler::GROUP ) ) {
            as_enqueue_async_action( $hook, $args, RecordToko_Sync_Scheduler::GROUP );
        }
    }

    /* ---- copies bookkeeping (postmeta, always ints, never negative) ---- */

    /** Open shop sales of this record that Discogs does not reflect yet. */
    private static function pending( int $product_id ): int {
        return max( 0, (int) get_post_meta( $product_id, '_recordtoko_pending', true ) );
    }

    private static function set_pending( int $product_id, int $pending ): void {
        update_post_meta( $product_id, '_recordtoko_pending', (int) max( 0, $pending ) );
    }

    /** Copies on the Discogs listing as last read; 0 = never read, so not known yet. */
    private static function copies( int $product_id ): int {
        return max( 0, (int) get_post_meta( $product_id, '_recordtoko_last_qty', true ) );
    }

    /**
     * Which push a shop-side removal needs. A known single-copy listing goes
     * offline (push_pause); anything else — several copies, or a listing
     * never read, which may hold several — has its quantity lowered against
     * what Discogs reports right now (push_qty), and goes offline only when
     * that would leave nothing (see push_qty()).
     */
    private static function removal_hook( int $product_id ): string {
        return 1 === self::copies( $product_id ) ? 'recordtoko_push_pause' : 'recordtoko_push_qty';
    }

    /** Records the shop stock as the plugin saw it, the baseline for hand-edit deltas. */
    private static function remember_stock( $product ): void {
        update_post_meta( $product->get_id(), '_recordtoko_last_shop_stock', (int) $product->get_stock_quantity() );
    }

    /**
     * Brings the booked copies of an order in line with what WooCommerce has
     * actually taken out of stock for it: the per-line-item _reduced_stock
     * meta, which WooCommerce sets on reduce, lowers on a refund restock and
     * removes on restore. See book_line() for one line. Pure bookkeeping, so
     * it runs regardless of the push setting and of practice mode. Orders
     * and items are only touched through the CRUD objects (HPOS-safe).
     *
     * @return int[] products that got a new shop-side removal booked
     */
    private static function sync_booked( $order ): array {
        $order = $order instanceof WC_Abstract_Order ? $order : wc_get_order( $order );
        if ( ! $order ) {
            return array();
        }
        $removed = array();
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $product_id = self::book_line( $item );
            if ( $product_id > 0 ) {
                $removed[] = $product_id;
            }
        }
        return array_values( array_unique( $removed ) );
    }

    /**
     * Books one line item: the difference between what WooCommerce took out
     * of stock for it (_reduced_stock) and what was booked before
     * (_recordtoko_booked). Idempotent: nothing moved, nothing booked.
     *
     *  - Copies leaving the shop (the difference is positive) belong to the
     *    link the product has NOW, whatever it had when the order was made:
     *    they go into that listing's pending. A product without a link books
     *    nothing (the line is marked, so it never counts later).
     *  - Copies coming back (negative) leave the pending of the listing the
     *    line was booked for (_recordtoko_booked_listing) — only if that is
     *    still the product's link; a line booked for an archived link gives
     *    nothing back to the new one. What pending cannot give back comes off
     *    _recordtoko_extra_sold (sales from a shop-listed record's extra
     *    copies, 0.7.1).
     *  - A line WooCommerce took stock out for before this version, which the
     *    listener never booked (_recordtoko_legacy, see mark_legacy_lines()),
     *    is left alone in every hook: the first read counts it
     *    (ProductStore::unbookedShopSales()). Every other line — also one of
     *    an old order that is paid only now — is the listener's to book.
     *
     * @return int the product id when a removal was booked, else 0
     */
    private static function book_line( $item ): int {
        if ( ! $item instanceof WC_Order_Item_Product ) {
            return 0;
        }
        $product = $item->get_product();
        if ( ! $product ) {
            return 0;
        }
        $has_booked = '' !== (string) $item->get_meta( '_recordtoko_booked', true );
        if ( ! $has_booked && '' !== (string) $item->get_meta( '_recordtoko_legacy', true ) ) {
            return 0;
        }
        $reduced = max( 0, (int) $item->get_meta( '_reduced_stock', true ) );
        $booked  = max( 0, (int) $item->get_meta( '_recordtoko_booked', true ) );
        if ( $reduced === $booked ) {
            return 0;
        }
        $product_id = (int) $product->get_id();
        $listing    = max( 0, (int) $product->get_meta( '_recordtoko_listing_id' ) );
        $booked_for = (string) $item->get_meta( '_recordtoko_booked_listing', true );
        $delta      = $reduced - $booked;
        $removed    = 0;
        if ( $delta > 0 ) {
            if ( $listing > 0 ) {
                self::set_pending( $product_id, self::pending( $product_id ) + $delta );
                self::remember_stock( $product );
                $removed = $product_id;
            }
            $item->update_meta_data( '_recordtoko_booked_listing', $listing );
        } else {
            $owner = '' !== $booked_for ? (int) $booked_for : $listing;
            if ( '' === $booked_for ) {
                // Booked before 0.6.0 (no owner marker): the current link, unless the
                // line is older than that link.
                $order   = $item->get_order();
                $created = $order && $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
                if ( $created > 0 && $created < self::linked_since( $product ) ) {
                    $owner = 0;
                }
                $item->update_meta_data( '_recordtoko_booked_listing', $owner );
            }
            if ( $listing > 0 && $owner === $listing ) {
                $pending = self::pending( $product_id );
                self::set_pending( $product_id, $pending + $delta );
                // More copies back than are open: the rest were sales the first read took
                // from the extra copies of a record listed from the shop (extra_sold, 0.7.1).
                // They are not sold any more, so they must not count at a later read.
                $rest  = -$delta - $pending;
                $extra = max( 0, (int) get_post_meta( $product_id, '_recordtoko_extra_sold', true ) );
                if ( $rest > 0 && $extra > 0 ) {
                    update_post_meta( $product_id, '_recordtoko_extra_sold', max( 0, $extra - $rest ) );
                }
                self::remember_stock( $product );
            }
        }
        $item->update_meta_data( '_recordtoko_booked', $reduced );
        $item->save();
        return $removed;
    }

    /**
     * Once per site, the first time this version runs (on init, for every
     * kind of request): marks every order line WooCommerce already took
     * stock out for and the listener never booked as _recordtoko_legacy.
     * Those are left to the first read; a line whose stock is taken later —
     * an old unpaid order paid after the update — is booked as usual.
     *
     * In the same pass, stock baselines that 0.5.x left on products whose
     * link it archived are removed: nothing kept them current while the
     * product was unlinked, and a stale one would swallow the first hand
     * edit after the record is listed again.
     */
    public static function mark_legacy_lines(): void {
        if ( false !== get_option( 'recordtoko_legacy_lines_marked', false ) || ! RecordToko_Upgrade::claim( 'recordtoko_legacy_lines_running' ) ) {
            return;
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time bulk marking in WooCommerce's order item meta and the plugin's own postmeta; no API covers a set-based update.
        $marked  = $wpdb->query(
            "INSERT INTO {$wpdb->prefix}woocommerce_order_itemmeta (order_item_id, meta_key, meta_value)
             SELECT rs.order_item_id, '_recordtoko_legacy', '1'
             FROM {$wpdb->prefix}woocommerce_order_itemmeta rs
             LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta bk ON bk.order_item_id = rs.order_item_id AND bk.meta_key = '_recordtoko_booked'
             LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta lg ON lg.order_item_id = rs.order_item_id AND lg.meta_key = '_recordtoko_legacy'
             WHERE rs.meta_key = '_reduced_stock' AND CAST(rs.meta_value AS SIGNED) > 0 AND bk.meta_id IS NULL AND lg.meta_id IS NULL"
        );
        $cleaned = $wpdb->query(
            "DELETE bl FROM {$wpdb->postmeta} bl
             LEFT JOIN {$wpdb->postmeta} lk ON lk.post_id = bl.post_id AND lk.meta_key = '_recordtoko_listing_id' AND lk.meta_value <> ''
             WHERE bl.meta_key = '_recordtoko_last_shop_stock' AND lk.meta_id IS NULL"
        );
        $unmanaged = $wpdb->get_col(
            "SELECT lk.post_id FROM {$wpdb->postmeta} lk
             INNER JOIN {$wpdb->postmeta} ms ON ms.post_id = lk.post_id AND ms.meta_key = '_manage_stock' AND ms.meta_value = 'no'
             WHERE lk.meta_key = '_recordtoko_listing_id' AND lk.meta_value <> ''"
        );
        // phpcs:enable
        if ( false === $marked || false === $cleaned ) {
            RecordToko_Upgrade::release( 'recordtoko_legacy_lines_running' );
            return; // try again on the next request
        }
        if ( class_exists( 'WC_Cache_Helper' ) ) {
            WC_Cache_Helper::invalidate_cache_group( 'orders' );
            WC_Cache_Helper::invalidate_cache_group( 'order-items' );
        }
        wp_cache_flush_group( 'post_meta' );
        // Records linked with unmanaged stock (List tab before 0.6.0): their stock reads 0
        // whatever happens, so neither a Discogs sale nor a reconcile could take them out of
        // stock. Give them managed stock, as a new link from the shop gets.
        foreach ( array_map( 'intval', (array) $unmanaged ) as $product_id ) {
            // What it said before: the repair of 0.5.x first reads needs it (they read 0).
            update_post_meta( $product_id, '_recordtoko_was_unmanaged', (string) get_post_meta( $product_id, '_stock_status', true ) );
            self::prepare_linked_product( $product_id );
        }
        add_option( 'recordtoko_legacy_lines_marked', time(), '', false );
        RecordToko_Upgrade::release( 'recordtoko_legacy_lines_running' );
    }

    /**
     * A product just linked to a new listing from the shop (List tab, bulk
     * lister): it needs managed stock (an unmanaged stock always reads 0, so
     * the reconcile could never follow Discogs) and a fresh baseline, so the
     * first hand edit after listing is booked against today's stock.
     *
     * $listed_price: the price the listing was created with (0.7.1). It is
     * the Discogs price until the reconcile reads the listing (currency
     * unknown until then), so a sticker printed right after listing can
     * show it.
     */
    public static function prepare_linked_product( int $product_id, ?float $listed_price = null ): void {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return;
        }
        $price = null !== $listed_price ? \RecordToko\DiscogsPrice::normalize( $listed_price, null ) : null;
        if ( null !== $price ) {
            update_post_meta( $product_id, '_recordtoko_discogs_price', $price['price'] );
            update_post_meta( $product_id, '_recordtoko_discogs_currency', '' );
        }
        if ( ! $product->get_manage_stock() ) {
            // The List tab only offers unmanaged products marked in stock: that is one copy.
            $product->set_manage_stock( true );
            $product->set_stock_quantity( 'instock' === $product->get_stock_status() ? 1 : 0 );
            self::$suppress = true;
            try {
                $product->save();
            } finally {
                self::$suppress = false;
            }
        }
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', (int) $product->get_stock_quantity() );
    }

    /** @param string[] $keys */
    public static function hide_booking_meta( $keys ): array {
        return array_merge( (array) $keys, array( '_recordtoko_booked', '_recordtoko_booked_listing', '_recordtoko_legacy', '_recordtoko_pushed' ) );
    }

    /** @param string[] $exclude  @param string[] $meta_keys the product's meta keys */
    public static function exclude_from_duplicate( $exclude, $meta_keys = array() ): array {
        // Only the link and its bookkeeping: VAT margin, purchase cost, release data and
        // conditions belong to the record and are useful on the copy.
        return array_values( array_unique( array_merge( (array) $exclude, array(
            '_recordtoko_listing_id',
            '_recordtoko_listing_status',
            '_recordtoko_listing_history',
            '_recordtoko_pending',
            '_recordtoko_last_qty',
            '_recordtoko_sales_since',
            '_recordtoko_took_since',
            '_recordtoko_extra_sold',
            '_recordtoko_last_shop_stock',
            '_recordtoko_last_pushed_price',
            RecordToko_WC_Product_Store::DISCOGS_PRICE_META,
            RecordToko_WC_Product_Store::DISCOGS_CURRENCY_META,
            RecordToko_WC_Product_Store::NOTES_META,
        ) ) ) );
    }

    /** When the product's current link started, as far as we know: the last archived link's end. */
    private static function linked_since( $product ): int {
        $history = json_decode( (string) $product->get_meta( '_recordtoko_listing_history' ), true );
        $since   = 0;
        foreach ( is_array( $history ) ? $history : array() as $entry ) {
            $t = isset( $entry['detached_at'] ) ? strtotime( (string) $entry['detached_at'] ) : false;
            if ( false !== $t && $t > $since ) {
                $since = $t;
            }
        }
        return $since;
    }

    /**
     * Any save of an order (wp-admin, REST, a status change): books line
     * items whose stock moved without the order stock hooks — adding a record
     * to an existing paid order, changing a quantity, removing a line
     * (wc_maybe_adjust_line_item_product_stock() writes _reduced_stock but
     * fires neither woocommerce_reduce_order_stock nor
     * woocommerce_restore_order_stock). Idempotent like every sync_booked()
     * call. Lines from before this version that the listener never saw are
     * left to the first read (see book_line()), so re-saving an old order
     * never books an old sale out of the blue.
     */
    public static function on_order_saved( $order_id, $order = null ): void {
        // Always a fresh read: the order object WooCommerce passes along can hold
        // line items from before wc_maybe_adjust_line_item_product_stock() saved them.
        $removed = self::sync_booked( (int) $order_id );
        if ( empty( $removed ) || ! self::push_enabled() ) {
            return;
        }
        // A record added to a paid order in wp-admin never passes the "paid" hooks:
        // reflect the sale on Discogs from here (queue_once keeps it to one push).
        $fresh = wc_get_order( (int) $order_id );
        if ( ! $fresh ) {
            return;
        }
        foreach ( $fresh->get_items( 'line_item' ) as $item ) {
            $product_id = (int) $item->get_product_id();
            if ( ! in_array( $product_id, $removed, true ) ) {
                continue; // $removed holds only products with a new removal booked just now
            }
            $listing = self::syncable_listing( wc_get_product( $product_id ) );
            if ( $listing ) {
                self::queue_once( self::removal_hook( $product_id ), array( $listing, $product_id ) );
                // Marked per line: the payment then pushes only the other records, and a
                // cancellation knows this one was taken off Discogs. A later quantity raise on
                // the same line books a new removal and is pushed again from here.
                if ( '1' !== (string) $item->get_meta( '_recordtoko_pushed', true ) ) {
                    $item->update_meta_data( '_recordtoko_pushed', '1' );
                    $item->save();
                }
            }
        }
    }

    /**
     * A line is about to be deleted from an order (wp-admin remove, quantity
     * 0, REST). WooCommerce already put its stock back and lowered
     * _reduced_stock; book that while the line still exists.
     */
    public static function on_item_deleted( $item_id ): void {
        $item = WC_Order_Factory::get_order_item( (int) $item_id );
        if ( $item instanceof WC_Order_Item_Product ) {
            self::book_line( $item );
        }
    }

    /** @var array<int,int> product id → stock before WooCommerce's direct write in this request */
    private static $stock_before = array();

    /** @var array<int,string> unlinked product id → its _stock right before WooCommerce's direct write (0.7.5) */
    private static $archived_stock_before = array();

    /**
     * Fires just before WooCommerce writes a stock value straight to the
     * database (wc_update_product_stock): remember the stock as it was, so a
     * bulk edit can be booked as the hand edit it is. Returns the query
     * untouched.
     */
    public static function remember_stock_before_write( $sql, $product_id ) {
        $product_id = (int) $product_id;
        $linked     = '' !== (string) get_post_meta( $product_id, '_recordtoko_listing_id', true );
        if ( ! isset( self::$stock_before[ $product_id ] ) && $linked ) {
            $stock = get_post_meta( $product_id, '_stock', true );
            if ( '' !== (string) $stock ) {
                self::$stock_before[ $product_id ] = (int) $stock;
            }
        }
        // A record whose link was archived: on_direct_stock_write() only marks it when the
        // value really changes (a bulk edit with "— No change —" writes the same stock).
        if ( ! $linked && ! isset( self::$archived_stock_before[ $product_id ] ) ) {
            self::$archived_stock_before[ $product_id ] = (string) get_post_meta( $product_id, '_stock', true );
        }
        return $sql;
    }

    /**
     * Products → Bulk edit changed the stock: that is the seller's hand at
     * work (a record sold at a fair, a box of returns), even though
     * WooCommerce writes it the direct way. Book it like a hand edit on the
     * product screen, and queue the same Discogs pushes.
     */
    public static function on_bulk_edit_saved( $product ): void {
        if ( self::$suppress || ! $product instanceof WC_Product ) {
            return;
        }
        $product_id = (int) $product->get_id();
        if ( ! isset( self::$stock_before[ $product_id ] ) || '' === (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
            return;
        }
        $old = self::$stock_before[ $product_id ];
        unset( self::$stock_before[ $product_id ] );
        $new = (int) get_post_meta( $product_id, '_stock', true );
        if ( $old === $new ) {
            return;
        }
        self::set_pending( $product_id, self::pending( $product_id ) + ( $old - $new ) );
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', $new );
        self::queue_stock_push( $product_id, $new, $new < $old );
    }

    /**
     * WooCommerce reduced (woocommerce_reduce_order_stock) or restored
     * (woocommerce_restore_order_stock: cancelled, failed, back to pending,
     * admin "Restore stock") the stock for an order: book the difference.
     */
    public static function on_order_stock_changed( $order ): void {
        self::sync_booked( $order );
    }

    /**
     * A refund put copies back in stock (woocommerce_restock_refunded_item,
     * once per line item, after WooCommerce lowered that item's
     * _reduced_stock): take them back out of pending.
     */
    public static function on_refund_restocked( $product_id, $old_stock, $new_stock, $order ): void {
        self::sync_booked( $order );
    }

    /**
     * WooCommerce wrote a stock value straight to the database
     * (wc_update_product_stock: order reduce/restore, refund restock, bulk
     * edit, third-party stock tools). That is never a hand edit, so only
     * the baseline moves; order movements are booked by sync_booked(). The
     * hook fires after the write and before WooCommerce saves the product,
     * so a save that reports stock_quantity as updated finds a delta of 0.
     */
    public static function on_direct_stock_write( $product_id ): void {
        $product_id = (int) $product_id;
        if ( '' === (string) get_post_meta( $product_id, '_recordtoko_listing_id', true ) ) {
            $before = self::$archived_stock_before[ $product_id ] ?? null;
            unset( self::$archived_stock_before[ $product_id ] );
            // WooCommerce writes the value as a float ("0.000000"): compare amounts, not text.
            $amount = static function ( $v ) {
                return '' === (string) $v ? '' : (float) $v;
            };
            if ( null === $before || $amount( $before ) !== $amount( get_post_meta( $product_id, '_stock', true ) ) ) {
                self::mark_archived_touched( $product_id ); // no earlier value known: assume it changed
            }
            return;
        }
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', (int) get_post_meta( $product_id, '_stock', true ) );
    }

    /**
     * The stock of a record without a link changed (0.7.5): if its listing
     * was archived, the most recent archived entry is marked "touched". A
     * cancelled Discogs order on that listing then only gets a note instead
     * of the link coming back, since a sale or a hand edit in the shop since
     * the link was archived would otherwise go unseen. Plugin writes count
     * too: any change is a reason for a human to look.
     */
    private static function mark_archived_touched( int $product_id ): void {
        $raw = (string) get_post_meta( $product_id, '_recordtoko_listing_history', true );
        if ( '' === $raw ) {
            return;
        }
        $history = json_decode( $raw, true );
        if ( ! is_array( $history ) || array() === $history ) {
            return;
        }
        $history = array_values( $history );
        $last    = count( $history ) - 1;
        if ( ! is_array( $history[ $last ] ) || ! empty( $history[ $last ]['touched'] ) ) {
            return;
        }
        $history[ $last ]['touched'] = true;
        update_post_meta( $product_id, '_recordtoko_listing_history', wp_slash( wp_json_encode( $history ) ) );
    }

    /**
     * A paid shop order: reflect the sold records on Discogs. Per record the
     * copies decide the write: a single-copy listing goes offline
     * (push_pause), a multi-copy listing gets its quantity lowered
     * (push_qty). The handlers read pending at run time, so it does not
     * matter whether the stock-reduction hook ran before or after this one.
     */
    public static function on_order_paid( $order_id ): void {
        if ( ! self::push_enabled() ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order || self::legacy_synced( $order ) ) {
            return;
        }
        $queued = 0;
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( '1' === (string) $item->get_meta( '_recordtoko_pushed', true ) ) {
                continue; // pushed already (a record added in wp-admin before payment)
            }
            $product = $item->get_product();
            $listing = self::syncable_listing( $product );
            if ( $listing ) {
                $product_id = (int) $product->get_id();
                self::queue_once( self::removal_hook( $product_id ), array( $listing, $product_id ) );
                $item->update_meta_data( '_recordtoko_pushed', '1' );
                $item->save();
                $queued++;
            }
        }
        if ( $queued ) {
            $order->update_meta_data( '_recordtoko_discogs_synced', '1' );
            $order->save_meta_data();
        }
    }

    /**
     * A cancelled/refunded shop order: offer the pushed records again on
     * Discogs. push_resume() decides at run time whether a copy is really
     * back; this only queues it for the lines that were pushed.
     */
    public static function on_order_reversed( $order_id ): void {
        if ( ! self::push_enabled() ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $flagged = '1' === (string) $order->get_meta( '_recordtoko_discogs_synced' );
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            // A marked line was pushed; in an order flagged as a whole (also by 0.5.x) every
            // linked line was.
            if ( ! $flagged && '1' !== (string) $item->get_meta( '_recordtoko_pushed', true ) ) {
                continue;
            }
            $listing = self::syncable_listing( $item->get_product() );
            if ( $listing ) {
                self::queue_once( 'recordtoko_push_resume', array( $listing, $item->get_product()->get_id() ) );
            }
            $item->delete_meta_data( '_recordtoko_pushed' );
            $item->save();
        }
        $order->update_meta_data( '_recordtoko_discogs_synced', '' );
        $order->save_meta_data();
    }

    /** An order pushed as a whole by 0.5.x (order flag, no per-line markers). */
    private static function legacy_synced( $order ): bool {
        if ( '1' !== (string) $order->get_meta( '_recordtoko_discogs_synced' ) ) {
            return false;
        }
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( '' !== (string) $item->get_meta( '_recordtoko_pushed', true ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * A hand edit of the stock of a record that has no baseline yet (the
     * plugin never wrote its stock since 0.5.0 — typically a record imported
     * by 0.4 or earlier): keep the stock as it is in the database, just
     * before this save, as the baseline. on_product_updated() then books the
     * edit like any other. Without this the first hand edit only set the
     * baseline, so a record sold at home (stock set to 0 by hand while
     * Discogs still says For Sale) stayed unbooked and the next reconcile
     * put it back in stock.
     *
     * WC_Data keeps the values as read from the database in get_data() until
     * the save has gone through; the new ones are in get_changes(). Direct
     * stock writes (orders, bulk edits) bypass that change tracking, so they
     * never reach this point with a stock change.
     */
    public static function capture_baseline( $product ): void {
        if ( self::$suppress || ! $product instanceof WC_Product ) {
            return;
        }
        $product_id = (int) $product->get_id();
        if ( $product_id <= 0 || ! array_key_exists( 'stock_quantity', $product->get_changes() ) ) {
            return;
        }
        if ( '' === (string) get_post_meta( $product_id, '_recordtoko_listing_id', true )
            || '' !== (string) get_post_meta( $product_id, '_recordtoko_last_shop_stock', true ) ) {
            return;
        }
        $before = $product->get_data()['stock_quantity'] ?? null;
        if ( null === $before || '' === $before ) {
            return; // stock was not managed before: there is no earlier count to compare with
        }
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', (int) $before );
    }

    /**
     * Manual product edits: price changes (optional) and stock changes.
     *
     * Everything here is written straight to postmeta: this hook fires inside
     * $product->save(), so calling save() again would loop.
     */
    public static function on_product_updated( $product, $updated_props ): void {
        $stock_changed = in_array( 'stock_quantity', $updated_props, true );
        $linked        = '' !== (string) $product->get_meta( '_recordtoko_listing_id' );
        if ( $stock_changed && ! $linked ) {
            self::mark_archived_touched( (int) $product->get_id() );
        }
        if ( self::$suppress ) {
            // The plugin's own stock writes (import, poll, reconcile) are not
            // hand edits, but they do move the "last seen" baseline; without
            // this the next hand edit would be measured against a stale value.
            if ( $stock_changed && $linked ) {
                self::remember_stock( $product );
            }
            return;
        }
        $product_id    = (int) $product->get_id();
        $price_changed = in_array( 'regular_price', $updated_props, true ) || in_array( 'price', $updated_props, true );
        // A hand-edited price on one of our records locks that price, so the
        // next re-import will not overwrite it with the rule-driven price.
        if ( $price_changed && $linked && '1' !== (string) $product->get_meta( '_recordtoko_price_lock' ) ) {
            update_post_meta( $product_id, '_recordtoko_price_lock', '1' );
        }
        // A hand-edited stock: fewer copies in the shop are sales Discogs does
        // not know about yet (pending up), more copies undo such sales
        // (pending down, floored at 0 — the plugin never raises Discogs).
        // capture_baseline() makes sure a linked record has a baseline by
        // now; should one still be missing, only the baseline is set.
        if ( $stock_changed && $linked ) {
            $new = (int) $product->get_stock_quantity();
            $old = get_post_meta( $product_id, '_recordtoko_last_shop_stock', true );
            if ( '' !== (string) $old ) {
                self::set_pending( $product_id, self::pending( $product_id ) + ( (int) $old - $new ) );
            }
            update_post_meta( $product_id, '_recordtoko_last_shop_stock', $new );
        }
        if ( ! self::push_enabled() ) {
            return;
        }
        $listing = self::syncable_listing( $product );
        if ( ! $listing ) {
            return;
        }
        $s = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' === $s['price_push'] && $price_changed ) {
            // Debounced per product: the handler reads the price at run time.
            if ( function_exists( 'as_schedule_single_action' )
                && false === as_has_scheduled_action( 'recordtoko_push_price', array( $product_id ), RecordToko_Sync_Scheduler::GROUP ) ) {
                as_schedule_single_action( time() + 30, 'recordtoko_push_price', array( $product_id ), RecordToko_Sync_Scheduler::GROUP );
            }
        }
        if ( $stock_changed ) {
            $old_stock = $product->get_data()['stock_quantity'] ?? null; // WC_Data keeps the pre-save value until apply_changes()
            $new_stock = (int) $product->get_stock_quantity();
            self::queue_stock_push( $product_id, $new_stock, null === $old_stock || $new_stock < (int) $old_stock );
        }
    }

    /**
     * Queues the Discogs push for a hand-edited stock (product screen, quick
     * edit, REST, bulk edit). Removals lower the quantity or take a
     * single-copy listing offline; a single-copy listing back in stock goes
     * back on sale. A stock increase on a multi-copy listing leaves Discogs
     * untouched: the plugin never raises a Discogs quantity.
     */
    private static function queue_stock_push( int $product_id, int $new_stock, bool $removal ): void {
        if ( ! self::push_enabled() ) {
            return;
        }
        $listing = self::syncable_listing( wc_get_product( $product_id ) );
        if ( ! $listing ) {
            return;
        }
        if ( 1 === self::copies( $product_id ) ) {
            self::queue_once( $new_stock > 0 ? 'recordtoko_push_resume' : 'recordtoko_push_pause', array( $listing, $product_id ) );
        } elseif ( $removal ) {
            self::queue_once( 'recordtoko_push_qty', array( $listing, $product_id ) );
        }
    }

    /* ---- background handlers (run via Action Scheduler) ---- */

    /**
     * The writer reported 'gone': Discogs answered 404, so the seller deleted
     * the listing (typically after selling the record at home). That is a
     * normal event, not an error — the writer already logged 'listing-gone'.
     * Close the product on the shop side: archive the link, reset the
     * counters (a listing that no longer exists holds no copies and nothing
     * is open on it any more), and log the archive. After this nothing may
     * touch the product for that listing id: the link is gone.
     *
     * Deliberately NOT gated by practice mode: nothing is written to Discogs
     * here, and a link to a listing that does not exist is wrong in every
     * mode. Stock is left alone — the seller already set it (that is what
     * queued this push); the daily reconcile handles the case where the
     * stock is still positive.
     *
     * Only the link that still points at THIS listing is archived. The push
     * runs in the background with the listing id it was queued with; by the
     * time it runs the reconcile may already have archived that link, or the
     * record may have been relisted under a new id — archiving that new link
     * on the strength of an old 404 would be wrong.
     */
    private static function detach_gone( int $listing_id, int $product_id ): void {
        if ( (string) $listing_id !== (string) get_post_meta( $product_id, '_recordtoko_listing_id', true ) ) {
            return; // the link already moved on: nothing of this listing is left to archive
        }
        $c = recordtoko_container();
        $c['store']->updateSyncState( $product_id, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
        $c['logger']->log( 'RTK-' . $listing_id, 'listing-detached', sprintf(
            'listing %d was deleted on Discogs — link archived',
            $listing_id
        ) );
    }

    /**
     * Single-copy listing sold in the shop: take it offline (or delete it in
     * delete mode). When Discogs confirms, it now reflects that sale, so one
     * open copy is settled. Practice mode, skips and errors leave pending
     * alone: the reconcile and the "Unreflected shop sales" overview keep
     * showing it until the seller or a later push settles it.
     *
     * A deleted listing is gone for good, like a Sold one: the link is
     * archived (counters included) so the record is listable again when
     * stock returns, instead of pointing at a listing that no longer exists.
     * That holds both when this plugin deleted it (delete mode, 'ok') and
     * when the seller already had ('gone').
     */
    public static function push_pause( $listing_id, $product_id, $settle = null ): void {
        $c          = recordtoko_container();
        $s          = RecordToko_Sync_Scheduler::sync_settings();
        $listing_id = (int) $listing_id;
        $product_id = (int) $product_id;
        $product = wc_get_product( $product_id );
        if ( self::pending( $product_id ) <= 0 && $product && $product->managing_stock() && (int) $product->get_stock_quantity() > 0 ) {
            // Nothing sold in the shop is open and the copy is in stock (settled by an earlier
            // push, or restocked meanwhile): taking the listing offline would hide it. A sale
            // that was never booked (unmanaged stock) still goes offline.
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf( 'listing %d not taken offline: no shop sale is open for it', $listing_id ) );
            return;
        }
        self::$suppress = true;
        try {
            if ( '1' === $s['delete_mode'] ) {
                $r = $c['writer']->removeListing( $listing_id );
                if ( 'gone' === $r ) {
                    self::detach_gone( $listing_id, $product_id );
                } elseif ( 'ok' === $r ) {
                    $c['store']->updateSyncState( $product_id, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
                    $c['logger']->log( 'RTK-' . $listing_id, 'listing-detached', sprintf(
                        'listing %d deleted after a shop sale — link archived; the record can be listed again when stock returns',
                        $listing_id
                    ) );
                }
                return;
            }
            $r = $c['writer']->pauseListing( $listing_id, $product_id );
            if ( 'gone' === $r ) {
                self::detach_gone( $listing_id, $product_id );
                return;
            }
            // A single-copy listing offline reflects its one sale. A multi-copy listing
            // taken offline because every copy sold keeps its removals open: the Draft
            // still holds N, and a relist at N must not bring the sold copies back.
            $settle = null === $settle ? self::copies( $product_id ) <= 1 : (bool) $settle;
            if ( 'ok' === $r && $settle ) {
                self::set_pending( $product_id, self::pending( $product_id ) - 1 );
            }
        } finally {
            self::$suppress = false;
        }
    }

    /**
     * Single-copy listing back in stock: put it back on sale. Pending is not
     * touched here — the stock restore (order hook or hand edit) already
     * took the copy out of pending. A listing that no longer exists cannot
     * be relisted: the link is archived and the record can be listed anew.
     */
    public static function push_resume( $listing_id, $product_id ): void {
        $c          = recordtoko_container();
        $listing_id = (int) $listing_id;
        $product_id = (int) $product_id;
        // Relist only what is really back: a single-copy listing, nothing open, the copy in
        // stock. A multi-copy listing the plugin took offline because every copy sold still
        // holds all N on Discogs — relisting it would offer sold copies again.
        $product = wc_get_product( $product_id );
        $stock   = $product ? (int) $product->get_stock_quantity() : 0;
        $copies  = self::copies( $product_id );
        if ( 1 !== $copies || self::pending( $product_id ) > 0 || $stock <= 0 ) {
            if ( 0 === $copies && $stock > 0 ) {
                // Never read (a record listed from the shop that holds more copies than its
                // listing, or Discogs → shop sync off): what it holds is not known, so it is
                // not put back on sale. A shop sale of such a record usually left it For Sale.
                $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                    'listing %d left as it is: RecordToko has not read its quantity on Discogs yet, the shop has %d for sale now — if it is offline on Discogs, put it back by hand with the right quantity',
                    $listing_id, $stock
                ) );
            } elseif ( $copies > 1 && $stock > 0 ) {
                $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                    'listing %d not put back on sale automatically: it held %d copies on Discogs, the shop has %d for sale now — if it is offline on Discogs, put it back by hand with the right quantity',
                    $listing_id, $copies, $stock
                ) );
            } else {
                $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                    'listing %d not relisted: the copy is not back in the shop (stock %d, %d open)',
                    $listing_id, $stock, self::pending( $product_id )
                ) );
            }
            return;
        }
        self::$suppress = true;
        try {
            if ( 'gone' === $c['writer']->resumeListing( $listing_id, $product_id ) ) {
                self::detach_gone( $listing_id, $product_id );
            }
        } finally {
            self::$suppress = false;
        }
    }

    /**
     * Multi-copy listing lost copies in the shop: lower the Discogs quantity
     * to N - pending. On 'ok' the settled copies leave pending and the new
     * quantity becomes the last read N. 'unsupported' (Discogs kept its
     * quantity, sync-attention logged by the writer), 'practice', 'skip' and
     * 'error' change nothing: the reconcile and the overview pick it up and
     * the seller lowers it by hand.
     */
    /**
     * Lowers the Discogs quantity by the number of open shop-side removals,
     * measured against the quantity Discogs reports right now (so copies the
     * seller added on Discogs meanwhile are never lost).
     */
    public static function push_qty( $listing_id, $product_id, $attempt = 0 ): void {
        $product_id = (int) $product_id;
        $listing_id = (int) $listing_id;
        $booked     = self::pending( $product_id ); // what the shop itself booked: all this push reflects
        if ( $booked <= 0 ) {
            return; // nothing open
        }
        $c = recordtoko_container();
        self::$suppress = true;
        try {
            $read = self::first_read_now( $listing_id, $product_id );
            if ( 'gone' === $read ) {
                return; // the listing is gone: detached
            }
            if ( 'unread' === $read && (int) $attempt < 3 && function_exists( 'as_schedule_single_action' ) ) {
                // Never push blind: try again in a quarter of an hour (three times at most).
                as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, 'recordtoko_push_qty', array( $listing_id, $product_id, (int) $attempt + 1 ), RecordToko_Sync_Scheduler::GROUP );
                $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf( 'listing %d could not be read before the push — tried again in 15 minutes', $listing_id ) );
                return;
            }
            if ( self::pending( $product_id ) <= 0 ) {
                // The first read found nothing open on Discogs: a record listed from the
                // shop whose sale came from copies its listing never held (the reconcile
                // logged it). Discogs stays as it is.
                return;
            }
            if ( 1 === self::copies( $product_id ) ) {
                self::push_pause( $listing_id, $product_id );
                return;
            }
            // Push only the shop's own bookings: removals the first read inferred (old
            // orders, an empty shop) stay open for the seller to confirm, because Discogs
            // may already reflect them.
            $by = min( $booked, self::pending( $product_id ) );
            if ( $by <= 0 ) {
                return;
            }
            $unknown = 0 === self::copies( $product_id ); // the listing could not be read
            $r       = $c['writer']->lowerQuantityBy( $listing_id, $by, $product_id, true );
            if ( 'last-copies' === $r['outcome'] ) {
                // Every copy Discogs holds is sold in the shop: take the listing offline. The
                // quantity was just read, so it alone decides whether that settles one sale —
                // and it is what the listing holds, so the copies are known from here on.
                if ( $unknown && (int) $r['quantity'] > 0 ) {
                    update_post_meta( $product_id, '_recordtoko_last_qty', (int) $r['quantity'] );
                }
                self::push_pause( $listing_id, $product_id, (int) $r['quantity'] <= 1 );
                return;
            }
            if ( 'gone' === $r['outcome'] ) {
                // Return before the last_qty write below: detach removed that
                // meta, and re-creating it would leave a half link behind.
                self::detach_gone( (int) $listing_id, $product_id );
                return;
            }
            if ( 'ok' === $r['outcome'] ) {
                // Settle exactly what was pushed; a sale booked while the
                // Discogs call was in flight stays open for the next push.
                self::set_pending( $product_id, self::pending( $product_id ) - $by );
            }
            if ( (int) $r['quantity'] >= 0 && ! $unknown ) {
                // We just read the real Discogs quantity — keep the bookkeeping current.
                update_post_meta( $product_id, '_recordtoko_last_qty', (int) $r['quantity'] );
            }
        } finally {
            self::$suppress = false;
        }
    }

    /**
     * A listing the plugin never read (last_qty 0: imported before 0.5.0, or
     * listed from the shop and not reconciled yet) gets its first read right
     * now, before a shop sale is pushed for it: the push then works from the
     * real number of copies and from pending with the old shop sales in it,
     * and the daily first read does not happen later on top of the push.
     * A record listed from the shop that holds more copies than its listing
     * stays unread, and its sale is then not open on Discogs (0.7.1).
     *
     * Only when Discogs → shop sync is on: with it off, the shop stock is not
     * the plugin's to set, and the push works with the copies unknown. A
     * record listed from the shop is still read then (0.7.3, see
     * spare_copies_first()), without touching the shop.
     *
     * @return string 'ok' | 'gone' (deleted on Discogs: detached) | 'unread' (Discogs could not be read)
     */
    private static function first_read_now( int $listing_id, int $product_id ): string {
        if ( 0 !== self::copies( $product_id ) ) {
            return 'ok';
        }
        $pull = '1' === RecordToko_Sync_Scheduler::sync_settings()['enabled_pull'];
        if ( ! $pull && ! self::listed_from_shop( $product_id ) ) {
            return 'ok';
        }
        $c = recordtoko_container();
        try {
            $listing = $c['client']->getListing( $listing_id );
        } catch ( \RecordToko\NotFoundException $e ) {
            self::detach_gone( $listing_id, $product_id );
            return 'gone';
        } catch ( \RecordToko\RateLimitedException $e ) {
            throw $e;
        } catch ( \RuntimeException $e ) {
            return 'unread';
        }
        if ( ! $pull ) {
            self::spare_copies_first( $listing_id, $product_id, $listing );
            return 'ok';
        }
        if ( 'Sold' === ( $listing['status'] ?? '' ) && self::pending( $product_id ) > 0 ) {
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-conflict', sprintf(
                'sold in the shop and on Discogs (listing %d is Sold there too) — first paid wins; cancel one of the orders',
                $listing_id
            ) );
        }
        $c['reconciler']->readOne( $listing_id, $listing );
        return 'ok';
    }

    /** Listed from the shop (List on Discogs tab / bulk lister), not imported; its stock managed. */
    private static function listed_from_shop( int $product_id ): bool {
        $product = wc_get_product( $product_id );
        return $product && $product->get_manage_stock()
            && in_array( (string) get_post_meta( $product_id, '_recordtoko_listing_status', true ), array( 'draft', 'for_sale' ), true );
    }

    /**
     * With "Discogs → shop" off (0.7.3): a record listed from the shop whose
     * listing holds fewer copies than the shop. Its shop sales first take the
     * copies the listing never held (as the reconcile's first read counts
     * them, ReconcileRunner::openOnDiscogs()): only those that leave the shop
     * with fewer copies than the listing are open on Discogs. The rest move
     * from pending to _recordtoko_extra_sold, so the push lowers nothing for
     * them and the listing stays For Sale. The shop stock and last_qty are
     * left alone: with the pull off the stock is not the plugin's to set,
     * and the listing stays unread.
     */
    private static function spare_copies_first( int $listing_id, int $product_id, array $listing ): void {
        if ( 'For Sale' !== (string) ( $listing['status'] ?? '' ) || ! isset( $listing['quantity'] ) ) {
            return;
        }
        $product = wc_get_product( $product_id );
        $qty     = max( 0, (int) $listing['quantity'] );
        $stock   = $product ? max( 0, (int) $product->get_stock_quantity() ) : 0;
        $pending = self::pending( $product_id );
        $open    = min( $pending, max( 0, $qty - $stock ) );
        $spared  = $pending - $open;
        if ( $spared <= 0 ) {
            return;
        }
        self::set_pending( $product_id, $open );
        update_post_meta( $product_id, '_recordtoko_extra_sold', max( 0, (int) get_post_meta( $product_id, '_recordtoko_extra_sold', true ) ) + $spared );
        recordtoko_container()['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
            ( $spared === $pending ? 'listing %d left as it is: ' : 'listing %d: ' ) . 'listed from the shop with %d cop%s, Discogs holds %d (%s)',
            $listing_id, $stock, 1 === $stock ? 'y' : 'ies', $qty,
            $spared === $pending
                ? sprintf( '%d shop-side removal%s came from copies that were never on Discogs', $spared, 1 === $spared ? '' : 's' )
                : sprintf( '%d of the %d shop-side removals came from copies that were never on Discogs', $spared, $pending )
        ) );
    }

    public static function push_price( $product_id ): void {
        $product = wc_get_product( $product_id );
        $listing = self::syncable_listing( $product );
        if ( ! $listing ) {
            return;
        }
        $price = (float) $product->get_regular_price();
        if ( $price <= 0 || $price === (float) $product->get_meta( '_recordtoko_last_pushed_price' ) ) {
            return;
        }
        $c = recordtoko_container();
        self::$suppress = true;
        try {
            $r = $c['writer']->pushPrice( $listing, $price, (int) $product_id );
            if ( 'gone' === $r ) {
                self::detach_gone( $listing, (int) $product_id );
                return;
            }
            if ( 'ok' === $r ) {
                $product->update_meta_data( '_recordtoko_last_pushed_price', (string) $price );
                // The listing's price on Discogs is the pushed one now (its currency stays).
                $discogs = \RecordToko\DiscogsPrice::normalize( $price, null );
                if ( null !== $discogs ) {
                    $product->update_meta_data( RecordToko_WC_Product_Store::DISCOGS_PRICE_META, $discogs['price'] );
                }
                $product->save();
            }
        } finally {
            self::$suppress = false;
        }
    }
}
