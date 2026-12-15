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
 *    other plugins such as a till): on_direct_stock_write() moves the
 *    baseline and notes how far the stock moved. Orders and the bulk edit
 *    book their part through their own door (sync_booked(),
 *    on_bulk_edit_saved()), which takes it off that note; at the end of the
 *    request settle_direct_writes() books what is left like a hand edit
 *    (0.7.6: a till such as PayPal Zettle sets the stock without an order).
 *    The hook fires before WooCommerce saves the product, which is what
 *    keeps the direct-write door and the hand-edit door apart: current
 *    WooCommerce bypasses the change tracker for direct writes (no
 *    stock_quantity in the updated props), and should a version ever report
 *    it, the baseline already equals the new stock and the delta is 0.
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
        add_action( 'woocommerce_product_type_changed', array( __CLASS__, 'on_product_type_changed' ), 10, 3 );
        add_action( 'init', array( __CLASS__, 'mark_legacy_lines' ) );
        // The booking markers are bookkeeping, not something to edit on the order screen.
        add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_booking_meta' ) );
        // WooCommerce's "Duplicate" must not copy a Discogs link or its bookkeeping.
        add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'exclude_from_duplicate' ), 10, 2 );
        add_filter( 'woocommerce_update_product_stock_query', array( __CLASS__, 'remember_stock_before_write' ), 10, 2 );
        add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'on_bulk_edit_saved' ) );
        // Direct stock writes no order or bulk edit booked (a till, 0.7.6): booked once the
        // request is done — early, so the push is queued before Action Scheduler's own
        // shutdown dispatch, and again at the very end for writes made during shutdown —
        // and after every Action Scheduler action, so a long queue run does not wait.
        add_action( 'shutdown', array( __CLASS__, 'settle_direct_writes' ), 1 );
        add_action( 'shutdown', array( __CLASS__, 'settle_direct_writes' ), PHP_INT_MAX );
        add_action( 'action_scheduler_after_execute', array( __CLASS__, 'settle_direct_writes' ) );
        add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'capture_baseline' ) );
        add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'on_product_updated' ), 10, 2 );
        add_action( 'recordtoko_push_pause', array( __CLASS__, 'push_pause' ), 10, 4 );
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

    /** Open shop sales as the database holds them now, not as this request first read them. */
    private static function fresh_pending( int $product_id ): int {
        wp_cache_delete( $product_id, 'post_meta' );
        return self::pending( $product_id );
    }

    /**
     * A push that took a while (Discogs calls) settles the copies it
     * reflected: against pending as it is now, so a sale booked in another
     * request meanwhile stays open (0.7.6).
     *
     * @return int pending before the settle
     */
    private static function settle( int $product_id, int $copies ): int {
        $now = self::fresh_pending( $product_id );
        self::set_pending( $product_id, $now - $copies );
        return $now;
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
     *    still the product's link, or a listing Discogs split that the link
     *    followed on from (0.7.7); a line booked for an archived link gives
     *    nothing back to the new one. What pending cannot give back comes off
     *    _recordtoko_extra_sold (sales from a shop-listed record's extra
     *    copies, 0.7.1). On a line RecordToko took off Discogs this also
     *    queues the resume a cancelled order gets (0.7.6): a partial refund
     *    with restock, a removed line or a failed/pending order brings the
     *    copy back without that order status.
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
        // The product whose stock WooCommerce writes for this line: the line's own, or the
        // parent's for a variation that uses its parent's stock (0.7.6).
        $stock_id   = method_exists( $product, 'get_stock_managed_by_id' ) ? (int) $product->get_stock_managed_by_id() : (int) $product->get_id();
        $has_booked = '' !== (string) $item->get_meta( '_recordtoko_booked', true );
        if ( ! $has_booked && '' !== (string) $item->get_meta( '_recordtoko_legacy', true ) ) {
            // An order moved this record's stock: what a direct write did to it in this
            // request is the order's, as it always was (see settle_direct_writes()).
            unset( self::$unbooked[ $stock_id ] );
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
        // The stock write was this order's, not a till sale or return (settle_direct_writes()).
        self::explain_direct_write( $stock_id, $delta );
        if ( $delta > 0 ) {
            if ( $listing > 0 ) {
                self::set_pending( $product_id, self::pending( $product_id ) + $delta );
                self::remember_stock( $product );
                $removed = $product_id;
            } else {
                self::flag_variation_sale( $product );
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
            // Booked for a listing Discogs split since: its copies are on the remainder the
            // record follows now (0.7.7).
            $owner = self::split_successor( $product_id, $owner, $listing );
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
            if ( '1' === (string) $item->get_meta( '_recordtoko_pushed', true ) ) {
                // Copies of a line RecordToko took off Discogs came back without the whole
                // order being cancelled or refunded (a partial refund with restock, a line
                // removed, an order back to failed or pending; 0.7.6): the same resume as
                // on_order_reversed(), which decides at run time whether the copy is back.
                if ( $listing > 0 && $owner === $listing && self::push_enabled() && self::syncable_listing( $product ) ) {
                    self::queue_once( 'recordtoko_push_resume', array( $listing, $product_id ) );
                }
                if ( 0 === $reduced ) {
                    // Nothing of the line is out of the shop any more: a new payment of the
                    // order takes it off Discogs again ('0' keeps the order from looking like
                    // one pushed as a whole by 0.5.x, see legacy_synced()).
                    $item->update_meta_data( '_recordtoko_pushed', '0' );
                }
            }
        }
        $item->update_meta_data( '_recordtoko_booked', $reduced );
        $item->save();
        return $removed;
    }

    /**
     * The listing the copies of $owner are on now: when the record followed
     * $owner to a remainder Discogs made (link history entry with split_to,
     * 0.7.7), along that chain to $current; else $owner as it is.
     */
    private static function split_successor( int $product_id, int $owner, int $current ): int {
        if ( $owner <= 0 || $owner === $current ) {
            return $owner;
        }
        $history = json_decode( (string) get_post_meta( $product_id, '_recordtoko_listing_history', true ), true );
        $next    = array();
        foreach ( is_array( $history ) ? $history : array() as $entry ) {
            if ( is_array( $entry ) && (int) ( $entry['split_to'] ?? 0 ) > 0 ) {
                $next[ (int) ( $entry['listing_id'] ?? 0 ) ] = (int) $entry['split_to'];
            }
        }
        $seen = array();
        $at   = $owner;
        while ( isset( $next[ $at ] ) && ! isset( $seen[ $at ] ) ) {
            $seen[ $at ] = true;
            $at          = $next[ $at ];
        }
        return $at === $current ? $current : $owner;
    }

    /**
     * RecordToko follows one simple product per listing. A variation of a
     * linked record left the shop: the link on the parent never sees it, so
     * the listing stays for sale on Discogs. Say so (0.7.6). That holds for a
     * variation that uses the parent's stock as well: its order wrote the
     * parent's stock, and that write is the order's (book_line() explains
     * it), not a till sale to push — which would also take the listing
     * offline for an order on hold, before it is paid.
     */
    private static function flag_variation_sale( $product ): void {
        $parent_id = (int) $product->get_parent_id();
        if ( $parent_id <= 0 || ! in_array( $product->get_manage_stock(), array( true, 'parent' ), true ) ) {
            return;
        }
        $listing = (int) get_post_meta( $parent_id, '_recordtoko_listing_id', true );
        if ( $listing <= 0 ) {
            return;
        }
        recordtoko_container()['logger']->log( 'RTK-' . $listing, 'sync-attention', sprintf(
            'a variation of record %1$d left the shop through an order, but RecordToko follows simple products only: listing %2$d was not changed on Discogs — take it offline there by hand if no copy is left, and make the record a simple product again or remove the link',
            $parent_id, $listing
        ) );
    }

    /**
     * A linked record changed to another product type (woocommerce_product_type_changed):
     * a variable, grouped or external product is not followed, so say so (0.7.6).
     */
    public static function on_product_type_changed( $product, $old_type, $new_type ): void {
        if ( 'simple' === (string) $new_type || ! $product instanceof WC_Product ) {
            return;
        }
        $listing = (int) $product->get_meta( '_recordtoko_listing_id' );
        if ( $listing <= 0 ) {
            return;
        }
        recordtoko_container()['logger']->log( 'RTK-' . $listing, 'sync-attention', sprintf(
            'record %1$d is linked to listing %2$d but is now a %3$s product — RecordToko follows the stock of a simple product only; make it a simple product again, or remove the link and take the listing offline by hand',
            (int) $product->get_id(), $listing, sanitize_key( (string) $new_type )
        ) );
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

    /**
     * The booking markers, and the VAT snapshot of the line (0.7.6): changed
     * on the order screen, it would move the line in or out of past margin
     * reports.
     *
     * @param string[] $keys
     */
    public static function hide_booking_meta( $keys ): array {
        return array_merge( (array) $keys, array(
            '_recordtoko_booked',
            '_recordtoko_booked_listing',
            '_recordtoko_legacy',
            '_recordtoko_pushed',
            RecordToko_Vat::ITEM_VAT,
            RecordToko_Vat::ITEM_COST,
            RecordToko_Vat::ITEM_SKU,
        ) );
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
            '_recordtoko_absorbed',
            '_recordtoko_last_shop_stock',
            '_recordtoko_last_pushed_price',
            '_recordtoko_push_open',
            '_recordtoko_push_unanswered',
            RecordToko_WC_Product_Store::DISCOGS_PRICE_META,
            RecordToko_WC_Product_Store::DISCOGS_CURRENCY_META,
            RecordToko_WC_Product_Store::PRICE_FOLLOW_FROM_META,
            RecordToko_WC_Product_Store::NOTES_META,
            RecordToko_WC_Product_Store::OFFLINE_META,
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

    /** @var array<int,int> linked product id → its stock right before the direct write under way (0.7.6) */
    private static $write_from = array();

    /**
     * @var array<int,int> linked product id → copies that left the shop through direct
     * writes in this request and that no order or bulk edit booked yet; negative when
     * copies came back (0.7.6). See settle_direct_writes().
     */
    private static $unbooked = array();

    /**
     * Fires just before WooCommerce writes a stock value straight to the
     * database (wc_update_product_stock): remember the stock as it was, so a
     * bulk edit can be booked as the hand edit it is. Returns the query
     * untouched.
     */
    public static function remember_stock_before_write( $sql, $product_id ) {
        $product_id = (int) $product_id;
        $linked     = '' !== (string) get_post_meta( $product_id, '_recordtoko_listing_id', true );
        if ( $linked && ! self::$suppress ) {
            // The stock right before THIS write, fresh from the database (0.7.6).
            wp_cache_delete( $product_id, 'post_meta' );
            $now = get_post_meta( $product_id, '_stock', true );
            if ( '' !== (string) $now ) {
                self::$write_from[ $product_id ] = (int) round( (float) $now );
            }
        }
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
        self::explain_direct_write( $product_id, $old - $new );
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
     * Nothing is pushed from here: the payment hooks do that (on_order_paid()).
     */
    public static function on_order_stock_changed( $order ): void {
        $removed = self::sync_booked( $order );
        $order   = $order instanceof WC_Abstract_Order ? $order : wc_get_order( $order );
        if ( empty( $removed ) || ! $order || ! $order->has_status( 'on-hold' ) || ! self::push_enabled() ) {
            return;
        }
        // An order on hold (bank transfer, cheque, a payment on its way) takes the copy out
        // of the shop, but the sale reaches Discogs only once the order is paid: an unpaid
        // order must not take a listing offline, let alone delete it. Say so (0.7.6).
        foreach ( $removed as $product_id ) {
            $listing = self::syncable_listing( wc_get_product( $product_id ) );
            if ( $listing ) {
                recordtoko_container()['logger']->log( 'RTK-' . $listing, 'sync-attention', sprintf(
                    'order %1$s is on hold (awaiting payment): the copy left the shop, but listing %2$d stays for sale on Discogs until the order is marked paid — take it offline there by hand if it must not sell twice meanwhile',
                    $order->get_order_number(), $listing
                ) );
            }
        }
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
     * edit, other plugins such as a till). The baseline moves, and how far
     * the stock moved is noted: order movements and the bulk edit book their
     * part themselves and take it off the note (explain_direct_write()),
     * settle_direct_writes() books the rest at the end of the request. The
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
        $now = (int) get_post_meta( $product_id, '_stock', true );
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', $now );
        if ( isset( self::$write_from[ $product_id ] ) ) {
            self::$unbooked[ $product_id ] = ( self::$unbooked[ $product_id ] ?? 0 ) + ( self::$write_from[ $product_id ] - $now );
            unset( self::$write_from[ $product_id ] );
        }
    }

    /**
     * An order line or a bulk edit just booked $removed copies of a record
     * (negative: copies back). If a direct write in this request moved its
     * stock, that part of the move is booked now and must not be booked
     * again at the end of the request.
     */
    private static function explain_direct_write( int $product_id, int $removed ): void {
        if ( isset( self::$unbooked[ $product_id ] ) ) {
            self::$unbooked[ $product_id ] -= $removed;
        }
    }

    /**
     * End of the request (or of one Action Scheduler action): books the
     * direct stock writes on linked records that no order and no bulk edit
     * explained (0.7.6). Such a write comes from another plugin — a till
     * that keeps the shop's stock in step without making an order (PayPal
     * Zettle), or one that edits or refunds its own orders by writing the
     * stock (FooSales, Jovvie). It is a sale or a return all the same, so it
     * is booked the way a bulk edit is: pending, and the same Discogs push.
     * Without this the sale never reached Discogs, and the nightly reconcile
     * even put the sold copy back in the shop.
     *
     * Runs once at the end, not per write, because WooCommerce books an
     * order line only after it has written the stock. A record whose link
     * was archived in the meantime is left alone.
     *
     * An order line of the record that WooCommerce took stock out for (or
     * put back) and that nothing booked yet is booked first, as the order's
     * own save would (0.7.6): the request may have ended between WooCommerce
     * saving the line and its order stock hook (a fatal error or time-out in
     * a low-stock mail or another plugin's hook). Booked here as a till sale,
     * the same copy was booked again when the order was saved later.
     */
    public static function settle_direct_writes(): void {
        foreach ( self::$unbooked as $product_id => $removed ) {
            if ( 0 === $removed || '' === (string) get_post_meta( $product_id, '_recordtoko_listing_id', true ) ) {
                continue;
            }
            foreach ( self::orders_to_book( (int) $product_id ) as $order_id ) {
                self::on_order_saved( $order_id ); // books the lines, takes them off the note, pushes
            }
        }
        $unbooked       = self::$unbooked;
        self::$unbooked = array();
        foreach ( $unbooked as $product_id => $removed ) {
            $listing = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
            if ( 0 === $removed || $listing <= 0 ) {
                continue;
            }
            $now = (int) get_post_meta( $product_id, '_stock', true );
            self::set_pending( $product_id, self::pending( $product_id ) + $removed );
            $copies = abs( $removed );
            recordtoko_container()['logger']->log( 'RTK-' . $listing, 'shop-stock-change', sprintf(
                $removed > 0
                    ? '%1$d %2$s left the shop without an order (stock written by another plugin, such as a till; now %3$d) — booked like a hand edit'
                    : '%1$d %2$s came back in the shop without an order (stock written by another plugin, such as a till; now %3$d) — booked like a hand edit',
                $copies, 1 === $copies ? 'copy' : 'copies', $now
            ) );
            self::queue_stock_push( $product_id, $now, $removed > 0 );
        }
    }

    /**
     * Orders with a line of this product whose stock movement nothing booked
     * yet: _reduced_stock and _recordtoko_booked differ. Lines from before
     * the listener that it never booked (_recordtoko_legacy) are the first
     * read's, as everywhere. WooCommerce's own order item tables, the same
     * with or without HPOS; asked only for a direct write no order explained.
     *
     * @return int[]
     */
    private static function orders_to_book( int $product_id ): array {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's order item tables (no API filters on item meta); one product, only after an unexplained direct stock write.
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi
             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key = '_product_id' AND pid.meta_value = %s
             LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta rs ON rs.order_item_id = oi.order_item_id AND rs.meta_key = '_reduced_stock'
             LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta bk ON bk.order_item_id = oi.order_item_id AND bk.meta_key = '_recordtoko_booked'
             LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta lg ON lg.order_item_id = oi.order_item_id AND lg.meta_key = '_recordtoko_legacy'
             WHERE oi.order_item_type = 'line_item'
               AND ( rs.meta_id IS NOT NULL OR bk.meta_id IS NOT NULL )
               AND CAST( COALESCE( rs.meta_value, '0' ) AS SIGNED ) <> CAST( COALESCE( bk.meta_value, '0' ) AS SIGNED )
               AND ( bk.meta_id IS NOT NULL OR lg.meta_id IS NULL )
             ORDER BY oi.order_id DESC LIMIT 10",
            (string) $product_id
        ) );
        // phpcs:enable
        return array_map( 'intval', (array) $ids );
    }

    /**
     * The stock of a record without a link changed (0.7.5): if its listing
     * was archived, the most recent archived entry is marked "touched". A
     * cancelled Discogs order on that listing then only gets a note instead
     * of the link coming back, since a sale or a hand edit in the shop since
     * the link was archived would otherwise go unseen. Plugin writes count
     * too: any change is a reason for a human to look. The scan app marks it
     * as well for a record that left with a customer at the fair while its
     * stock was 0 already (RTFS_Sales, 0.7.7).
     */
    public static function mark_archived_touched( int $product_id ): void {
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
        if ( $stock_changed && $linked && ! $product->get_manage_stock() ) {
            // Stock management switched off (product screen, quick or bulk edit, a CSV import
            // with an empty Stock cell, REST): WooCommerce empties the quantity, which says
            // nothing about copies sold (0.7.6). Nothing is booked or sent to Discogs; the
            // baseline stays for when stock management is switched back on.
            $stock_changed = false;
            recordtoko_container()['logger']->log( 'RTK-' . (int) $product->get_meta( '_recordtoko_listing_id' ), 'sync-attention', sprintf(
                'stock management was switched off for record %d in WooCommerce — RecordToko cannot follow its copies, so nothing was booked or sent to Discogs; turn stock management back on and set the stock',
                $product_id
            ) );
        }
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

    /**
     * A listing linked to its record again while shop sales of it are still
     * open (0.7.5 relink: sold in both channels, then the Discogs order was
     * cancelled and the listing is For Sale again): queue the same removal
     * push a shop sale gets (0.7.6). Before, nothing was queued and the
     * listing stayed for sale on Discogs although the shop copy was gone.
     */
    public static function queue_open_removal( int $product_id ): void {
        if ( self::pending( $product_id ) <= 0 || ! self::push_enabled() ) {
            return;
        }
        $listing = self::syncable_listing( wc_get_product( $product_id ) );
        if ( $listing ) {
            self::queue_once( self::removal_hook( $product_id ), array( $listing, $product_id ) );
        }
    }

    /* ---- background handlers (run via Action Scheduler) ---- */

    /**
     * A push queued for a listing the record no longer follows (0.7.7):
     * Discogs moved the copies left of a sold listing to a new one and the
     * record followed it (ListingSplitFollower), or the record was listed
     * anew. The old listing is not touched — lowering a Sold listing fails,
     * and its quantity must not land in the record's bookkeeping — and the
     * shop sales still open go to the listing the record follows now. A
     * record without a link (archived) is left to the push as before.
     */
    private static function moved_on( int $listing_id, int $product_id ): bool {
        wp_cache_delete( $product_id, 'post_meta' );
        $now = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
        if ( $now <= 0 || $now === $listing_id ) {
            return false;
        }
        self::queue_open_removal( $product_id );
        return true;
    }

    /**
     * A queued push runs later than the shop event that queued it (async, a
     * 15-minute retry, a backed-up queue). "Follow shop sales on Discogs"
     * is read again when it runs (0.7.6): switched off meanwhile, nothing is
     * sent, and what was open stays open for "Unreflected shop sales".
     */
    private static function push_switched_off( int $listing_id ): bool {
        if ( self::push_enabled() ) {
            return false;
        }
        recordtoko_container()['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
            'listing %d left as it is: "Follow shop sales on Discogs" is off (or no Discogs token) — nothing sent',
            $listing_id
        ) );
        return true;
    }

    /** How many more times a removal push Discogs did not answer is sent (0.7.6). */
    const REMOVAL_RETRIES = 3;

    /** @var int retries scheduled in this request, so a handler that hands over to another schedules one */
    private static $retries = 0;

    /**
     * A removal push (a shop sale) that Discogs did not answer — a server
     * error or time-out after the client's own retries, or a hard rate limit
     * — is sent again later (0.7.6): after 15 minutes, 1 hour and 4 hours,
     * so a Discogs outage of a few hours does not leave a sold record for
     * sale there. The handler decides afresh when it runs (the sale may be
     * cancelled by then, the setting switched off). After the last try the
     * sale stays open, as before: the Sync log says to settle it by hand and
     * the site-wide notice shows it now, not after the next reconcile.
     *
     * A push Discogs refused the token for ($refused: HTTP 401/403) is not
     * tried again: that cannot succeed until the seller replaces the token,
     * which the token notice asks for (note_token()). It stays open at once.
     *
     * @param array $args the handler's arguments for the next try, the try number last
     */
    private static function retry_removal( string $hook, array $args, int $attempt, int $listing_id, int $product_id, int $refused = 0 ): void {
        $c = recordtoko_container();
        self::$retries++;
        if ( $refused <= 0 && $attempt < self::REMOVAL_RETRIES && function_exists( 'as_schedule_single_action' ) ) {
            $minutes = 15 * ( 4 ** $attempt );
            as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, $hook, $args, RecordToko_Sync_Scheduler::GROUP );
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                'listing %d: Discogs did not answer — the shop sale is sent again in %s (try %d of %d)',
                $listing_id, $minutes < 60 ? $minutes . ' minutes' : ( $minutes / 60 ) . ( 60 === $minutes ? ' hour' : ' hours' ), $attempt + 1, self::REMOVAL_RETRIES
            ) );
            return;
        }
        $open = self::fresh_pending( $product_id );
        if ( $refused > 0 ) {
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-error', sprintf(
                'listing %d: Discogs refuses your access token (HTTP %d), so the shop sale is not sent again — replace the token, then take the listing offline or lower its quantity on Discogs by hand',
                $listing_id, $refused
            ) );
        } else {
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-error', sprintf(
                'listing %d: the shop sale could not be sent to Discogs (%d tries, no answer) — take the listing offline or lower its quantity on Discogs by hand',
                $listing_id, $attempt + 1
            ) );
        }
        if ( $open > 0 && isset( $c['sync_state'] ) ) {
            // The notice reads this count; the nightly reconcile sets it again from Discogs.
            $state = $c['sync_state'];
            $state->set( 'shop_sold_open', (string) max( (int) $state->get( 'shop_sold_open' ), $open ) );
        }
    }

    /**
     * What a push's answer says about the token (0.7.6). The order check and
     * the reconcile note a refused token for the token notice, but they do
     * not run when only "Follow shop sales on Discogs" is on: then a push is
     * the only call to Discogs. So a push the writer reports refused (HTTP
     * 401/403) notes it the same way, and any other answer from Discogs ends
     * a refusal noted before. Practice mode and errors say nothing about it.
     *
     * @param string $outcome the writer's outcome
     * @return int the HTTP status Discogs refused the token with; 0 when it did not
     */
    private static function note_token( array $c, string $outcome ): int {
        if ( 'practice' === $outcome || ! isset( $c['sync_state'] ) ) {
            return 0;
        }
        $tokens = new \RecordToko\TokenState( $c['sync_state'] );
        if ( 'error' !== $outcome ) {
            $tokens->reached();
            return 0;
        }
        $status = method_exists( $c['writer'], 'refusedStatus' ) ? (int) $c['writer']->refusedStatus() : 0;
        if ( $status > 0 ) {
            $tokens->refused( $status, \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) ) );
        }
        return $status;
    }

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
     * showing it until the seller or a later push settles it. An error (no
     * answer from Discogs) is tried again a few times (retry_removal(),
     * 0.7.6); $attempt counts those tries.
     *
     * A deleted listing is gone for good, like a Sold one: the link is
     * archived (counters included) so the record is listable again when
     * stock returns, instead of pointing at a listing that no longer exists.
     * That holds both when this plugin deleted it (delete mode, 'ok') and
     * when the seller already had ('gone').
     */
    public static function push_pause( $listing_id, $product_id, $settle = null, $attempt = 0 ): void {
        $listing_id = (int) $listing_id;
        $product_id = (int) $product_id;
        $attempt    = max( 0, (int) $attempt );
        self::take_offline( $listing_id, $product_id, $settle, $attempt, 'recordtoko_push_pause', array( $listing_id, $product_id, null === $settle ? null : (bool) $settle, $attempt + 1 ) );
    }

    /**
     * push_pause() with the try that follows an 'error' given by the caller
     * (0.7.6): its own retry, or — for push_qty()'s hand-over of the last
     * copies — a push_qty() retry, so whether to lower the quantity or take
     * the listing offline is decided afresh (an order may be cancelled by
     * then), with the tries counted on.
     *
     * @param array $retry the arguments of $retry_hook for the next try, the try number last
     */
    private static function take_offline( int $listing_id, int $product_id, $settle, int $attempt, string $retry_hook, array $retry ): void {
        if ( self::moved_on( $listing_id, $product_id ) ) {
            return;
        }
        $c = recordtoko_container();
        $s = RecordToko_Sync_Scheduler::sync_settings();
        if ( self::push_switched_off( $listing_id ) ) {
            return;
        }
        // Fresh from the database: an earlier action in this Action Scheduler batch may have
        // read the record before another request booked a sale (0.7.6).
        wp_cache_delete( $product_id, 'post_meta' );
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
                $r       = $c['writer']->removeListing( $listing_id );
                $refused = self::note_token( $c, $r );
                if ( 'gone' === $r ) {
                    self::detach_gone( $listing_id, $product_id );
                } elseif ( 'ok' === $r ) {
                    $c['store']->updateSyncState( $product_id, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
                    $c['logger']->log( 'RTK-' . $listing_id, 'listing-detached', sprintf(
                        'listing %d deleted after a shop sale — link archived; the record can be listed again when stock returns',
                        $listing_id
                    ) );
                } elseif ( 'error' === $r ) {
                    self::retry_removal( $retry_hook, $retry, $attempt, $listing_id, $product_id, $refused );
                }
                return;
            }
            $r       = $c['writer']->pauseListing( $listing_id, $product_id );
            $refused = self::note_token( $c, $r );
            if ( 'gone' === $r ) {
                self::detach_gone( $listing_id, $product_id );
                return;
            }
            if ( 'error' === $r ) {
                self::retry_removal( $retry_hook, $retry, $attempt, $listing_id, $product_id, $refused );
                return;
            }
            if ( ( 'ok' === $r || 'practice' === $r ) && 'draft' === (string) get_post_meta( $product_id, '_recordtoko_listing_status', true ) ) {
                // The List tab's Draft was found for sale: the seller published it on Discogs
                // directly. It is no longer under review, so push_resume() may put it back.
                update_post_meta( $product_id, '_recordtoko_listing_status', 'for_sale' );
            }
            // A single-copy listing offline reflects its one sale. A multi-copy listing
            // taken offline because every copy sold keeps its removals open: the Draft
            // still holds N, and a relist at N must not bring the sold copies back.
            $settle = null === $settle ? self::copies( $product_id ) <= 1 : (bool) $settle;
            if ( 'ok' === $r && $settle ) {
                self::settle( $product_id, 1 );
            }
        } catch ( \RecordToko\RateLimitedException $e ) {
            self::retry_removal( $retry_hook, $retry, $attempt, $listing_id, $product_id );
            throw $e; // still ends this action: do not keep hammering Discogs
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
        if ( self::moved_on( $listing_id, $product_id ) ) {
            return;
        }
        if ( self::push_switched_off( $listing_id ) ) {
            return;
        }
        wp_cache_delete( $product_id, 'post_meta' ); // fresh: see push_pause()
        if ( 'draft' === (string) get_post_meta( $product_id, '_recordtoko_listing_status', true ) ) {
            // A Draft the List tab created for review was never for sale on Discogs: publishing
            // it stays the seller's own step ("Publish selected drafts"), also after a cancelled
            // order or a stock raise (0.7.6).
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                'listing %d left as a Draft: it was created from the shop and is not published yet — publish it from the List on Discogs tab',
                $listing_id
            ) );
            return;
        }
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
            $r = $c['writer']->resumeListing( $listing_id, $product_id );
            self::note_token( $c, $r );
            if ( 'gone' === $r ) {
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
     * 'error' leave pending open: the reconcile and the overview pick it up
     * and the seller lowers it by hand; the next push recognises that fix
     * (settle_hand_fix(), 0.7.6). An 'error' (no answer from Discogs) is
     * also tried again a few times (retry_removal(), 0.7.6); $attempt counts
     * those tries and the reads tried again before a push. An edit sent
     * without an answer may have gone through: before anything else the next
     * push checks that, so one sale never lowers Discogs twice
     * (settle_unanswered(), 0.7.6).
     */
    /**
     * Lowers the Discogs quantity by the number of open shop-side removals,
     * measured against the quantity Discogs reports right now (so copies the
     * seller added on Discogs meanwhile are never lost). A sale booked while
     * the push runs gets a push of its own afterwards (0.7.6).
     */
    public static function push_qty( $listing_id, $product_id, $attempt = 0 ): void {
        $product_id = (int) $product_id;
        $listing_id = (int) $listing_id;
        if ( self::moved_on( $listing_id, $product_id ) ) {
            return;
        }
        $booked     = self::fresh_pending( $product_id ); // what the shop itself booked: all this push reflects
        if ( $booked <= 0 ) {
            return; // nothing open
        }
        if ( self::push_switched_off( $listing_id ) ) {
            return;
        }
        $known   = 0 !== self::copies( $product_id ); // read before; a first read below books for itself
        $c       = recordtoko_container();
        $attempt = max( 0, (int) $attempt );
        $retried = self::$retries;
        $lowered = false; // this push asked the writer to lower Discogs (0.7.6)
        self::$suppress = true;
        try {
            // An edit an earlier try sent without an answer may have gone through (0.7.6).
            $sent = self::settle_unanswered( $listing_id, $product_id );
            if ( 'gone' === $sent ) {
                return; // deleted on Discogs: detached
            }
            if ( 'unread' === $sent ) {
                // Never a second edit while it is not known whether the first went through.
                self::retry_removal( 'recordtoko_push_qty', array( $listing_id, $product_id, $attempt + 1 ), $attempt, $listing_id, $product_id );
                return;
            }
            if ( 'settled' === $sent && self::fresh_pending( $product_id ) <= 0 ) {
                return; // that edit reflected every open sale
            }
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
            // A listing read before: what the seller already lowered by hand, as asked, is
            // not lowered a second time (0.7.6).
            $fresh = $known && '1' === RecordToko_Sync_Scheduler::sync_settings()['enabled_pull'] ? self::settle_hand_fix( $listing_id, $product_id ) : '';
            if ( 'gone' === $fresh ) {
                return; // deleted on Discogs: detached
            }
            // Push only the shop's own bookings: removals the first read inferred (old
            // orders, an empty shop) stay open for the seller to confirm, because Discogs
            // may already reflect them. A listing read before has no such removals: every
            // open sale is the shop's own, also one booked while the listing was read just
            // now, so that one is pushed in this run too (0.7.6).
            $open = self::fresh_pending( $product_id );
            $by   = $known ? $open : min( $booked, $open );
            if ( $by <= 0 ) {
                if ( '' !== $fresh ) {
                    self::remember_left_open( $listing_id, $product_id, $open );
                }
                return;
            }
            $unknown = 0 === self::copies( $product_id ); // the listing could not be read
            $lowered = true;
            $r       = $c['writer']->lowerQuantityBy( $listing_id, $by, $product_id, true );
            $refused = self::note_token( $c, (string) $r['outcome'] );
            if ( 'last-copies' === $r['outcome'] ) {
                // Every copy Discogs holds is sold in the shop: take the listing offline. The
                // quantity was just read, so it alone decides whether that settles one sale —
                // and it is what the listing holds, so the copies are known from here on.
                if ( $unknown && (int) $r['quantity'] > 0 ) {
                    update_post_meta( $product_id, '_recordtoko_last_qty', (int) $r['quantity'] );
                }
                // Not answered, it is tried again as this push: lowering or taking offline is
                // decided afresh then, as an order may be cancelled meanwhile (0.7.6).
                self::take_offline( $listing_id, $product_id, (int) $r['quantity'] <= 1, $attempt, 'recordtoko_push_qty', array( $listing_id, $product_id, $attempt + 1 ) );
                return;
            }
            if ( 'gone' === $r['outcome'] ) {
                // Return before the last_qty write below: detach removed that
                // meta, and re-creating it would leave a half link behind.
                self::detach_gone( (int) $listing_id, $product_id );
                return;
            }
            if ( 'error' === $r['outcome'] ) {
                if ( (int) $r['quantity'] >= 0 && $refused <= 0 ) {
                    // Discogs was read, so the edit may have been sent and applied without an
                    // answer: the next push of this record checks that first. An edit Discogs
                    // refused the token for was not applied.
                    self::remember_unanswered( $listing_id, $product_id, (int) $r['quantity'], $by );
                }
                self::retry_removal( 'recordtoko_push_qty', array( $listing_id, $product_id, $attempt + 1 ), $attempt, $listing_id, $product_id, $refused );
            }
            $more = false;
            if ( 'ok' === $r['outcome'] ) {
                // Settle exactly what was pushed; a sale booked while the
                // Discogs call was in flight stays open for the next push.
                $more = self::settle( $product_id, $by ) > $open;
            }
            if ( (int) $r['quantity'] >= 0 && ! $unknown ) {
                // We just read the real Discogs quantity — keep the bookkeeping current.
                update_post_meta( $product_id, '_recordtoko_last_qty', (int) $r['quantity'] );
            }
            if ( '' !== $fresh ) {
                // What Discogs does not reflect after this push is for the seller to lower by
                // hand; the next push recognises that fix (settle_hand_fix()).
                self::remember_left_open( $listing_id, $product_id, 'ok' === $r['outcome'] ? max( 0, $open - $by ) : self::fresh_pending( $product_id ) );
            }
            if ( $more && function_exists( 'as_enqueue_async_action' ) ) {
                // The sale booked meanwhile found this push running, and Action Scheduler
                // counts a running action as queued: queue_once() queued nothing for it.
                as_enqueue_async_action( 'recordtoko_push_qty', array( $listing_id, $product_id ), RecordToko_Sync_Scheduler::GROUP );
            }
        } catch ( \RecordToko\RateLimitedException $e ) {
            // Only this push's own edit: the writer still remembers one an earlier push in
            // the same batch sent when this push ends before it lowers anything.
            $edit = $lowered && method_exists( $c['writer'], 'sentQuantityEdit' ) ? $c['writer']->sentQuantityEdit() : array();
            if ( ! empty( $edit ) && (int) $listing_id === (int) $edit['listing'] ) {
                self::remember_unanswered( $listing_id, $product_id, (int) $edit['before'], (int) $edit['before'] - (int) $edit['target'] );
                if ( ! $unknown ) {
                    // As the 'error' outcome does: the stored copies follow the quantity just
                    // read, or the retry takes the marker for stale and lowers Discogs again.
                    update_post_meta( $product_id, '_recordtoko_last_qty', (int) $edit['before'] );
                }
            }
            if ( self::$retries === $retried ) {
                // Not handed over to push_pause(), which schedules its own retry.
                self::retry_removal( 'recordtoko_push_qty', array( $listing_id, $product_id, $attempt + 1 ), $attempt, $listing_id, $product_id );
            }
            throw $e;
        } finally {
            self::$suppress = false;
        }
    }

    /**
     * A listing read before, about to have its quantity lowered (0.7.6): read
     * it first. A push that could not lower the quantity (practice mode,
     * Discogs ignoring the edit, an error) leaves the sales open and the
     * seller is asked to lower it by hand. When Discogs now holds exactly
     * those copies fewer than RecordToko last read, beyond the Discogs sales
     * the order check counted since, that is the fix: those sales are
     * settled instead of lowered a second time. Any other drop may be a
     * Discogs sale the order check has not seen yet, so nothing is settled
     * for it and the push lowers every open sale, as before (too few copies
     * on offer rather than a sold copy offered twice).
     *
     * The quantity read is the last read from here on, and the Discogs sales
     * counted since the previous one start afresh: they are in it. Kept as
     * they were, the reconcile would count them a second time against a
     * later hand fix.
     *
     * @return string 'read' | 'gone' (deleted on Discogs: detached) | ''
     *         (not For Sale or not read: the push works as before)
     */
    private static function settle_hand_fix( int $listing_id, int $product_id ): string {
        $c = recordtoko_container();
        try {
            $listing = $c['client']->getListing( $listing_id );
        } catch ( \RecordToko\NotFoundException $e ) {
            self::detach_gone( $listing_id, $product_id );
            return 'gone';
        } catch ( \RecordToko\RateLimitedException $e ) {
            throw $e;
        } catch ( \RuntimeException $e ) {
            return ''; // the writer reads it again and reports what it finds
        }
        if ( 'For Sale' !== (string) ( $listing['status'] ?? '' ) || ! isset( $listing['quantity'] ) ) {
            return '';
        }
        $qty = max( 0, (int) $listing['quantity'] );
        wp_cache_delete( $product_id, 'post_meta' ); // the order check may have counted a Discogs sale meanwhile
        $drop = self::copies( $product_id ) - $qty - max( 0, (int) get_post_meta( $product_id, '_recordtoko_sales_since', true ) );
        if ( $drop > 0 && $drop === self::left_open( $listing_id, $product_id ) ) {
            self::settle( $product_id, $drop );
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf(
                'listing %d: lowered to %d on Discogs by hand, as RecordToko asked — %d shop %s settled, not lowered again',
                $listing_id, $qty, $drop, 1 === $drop ? 'sale' : 'sales'
            ) );
        }
        update_post_meta( $product_id, '_recordtoko_last_qty', $qty );
        update_post_meta( $product_id, '_recordtoko_sales_since', 0 );
        update_post_meta( $product_id, '_recordtoko_took_since', 0 ); // a part of sales_since
        return 'read';
    }

    /**
     * Shop sales a push left open on this listing, as the seller was asked to
     * lower them by hand: "listing:copies:open" in _recordtoko_push_open
     * (0.7.6). Only while the link and the last read copies are the same: a
     * reconcile that read the listing since settled what it found itself.
     */
    private static function left_open( int $listing_id, int $product_id ): int {
        $parts = explode( ':', (string) get_post_meta( $product_id, '_recordtoko_push_open', true ) );
        if ( 3 !== count( $parts ) || (int) $parts[0] !== $listing_id || (int) $parts[1] !== self::copies( $product_id ) ) {
            return 0;
        }
        return max( 0, (int) $parts[2] );
    }

    private static function remember_left_open( int $listing_id, int $product_id, int $open ): void {
        update_post_meta( $product_id, '_recordtoko_push_open', $listing_id . ':' . self::copies( $product_id ) . ':' . max( 0, $open ) );
    }

    /**
     * A quantity edit Discogs gave no answer to (0.7.6): "listing:before:by:
     * counted" in _recordtoko_push_unanswered — what the listing held right
     * before, the copies the edit took off, and the Discogs sales the order
     * check had counted then. It may have gone through all the same, so the
     * next push of this record checks first (settle_unanswered()): the
     * retry, or the push of a sale booked meanwhile, whichever runs first.
     */
    private static function remember_unanswered( int $listing_id, int $product_id, int $before, int $by ): void {
        wp_cache_delete( $product_id, 'post_meta' );
        $counted = max( 0, (int) get_post_meta( $product_id, '_recordtoko_sales_since', true ) );
        update_post_meta( $product_id, '_recordtoko_push_unanswered', $listing_id . ':' . $before . ':' . $by . ':' . $counted );
    }

    /**
     * An earlier push of this record sent a quantity edit and got no answer
     * (remember_unanswered()). Lowering the quantity again would take a
     * second copy off Discogs for one shop sale if that edit went through,
     * so the listing is read first. Holding exactly what the edit asked for
     * — beyond the Discogs sales the order check counted since — it went
     * through: those shop sales are settled, not lowered again. Holding
     * anything else, it did not, and the push lowers as usual. Not readable:
     * nothing is sent until it is.
     *
     * A read since that edit (the reconcile) moved the copies on and did its
     * own bookkeeping with the edit in it: then there is nothing to check.
     *
     * @return string 'settled' | 'read' (not applied: lower as usual) |
     *         'unread' (Discogs could not be read: send nothing now) |
     *         'gone' (deleted on Discogs: detached) | '' (nothing to check)
     */
    private static function settle_unanswered( int $listing_id, int $product_id ): string {
        wp_cache_delete( $product_id, 'post_meta' );
        $parts = explode( ':', (string) get_post_meta( $product_id, '_recordtoko_push_unanswered', true ) );
        if ( 4 !== count( $parts ) || (int) $parts[0] !== $listing_id ) {
            return '';
        }
        $before = (int) $parts[1];
        $by     = (int) $parts[2];
        $copies = self::copies( $product_id ); // the quantity read before that edit, or 0 when not known
        if ( $by <= 0 || ( 0 !== $copies && $copies !== $before ) ) {
            delete_post_meta( $product_id, '_recordtoko_push_unanswered' );
            return '';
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
        if ( 'For Sale' !== (string) ( $listing['status'] ?? '' ) ) {
            return ''; // not for sale: the writer leaves its quantity alone, and the check waits
        }
        $qty = max( 0, (int) ( $listing['quantity'] ?? 1 ) ); // Discogs leaves the field out for one copy
        wp_cache_delete( $product_id, 'post_meta' ); // the order check may have counted a Discogs sale meanwhile
        $sold = max( 0, (int) get_post_meta( $product_id, '_recordtoko_sales_since', true ) - (int) $parts[3] );
        delete_post_meta( $product_id, '_recordtoko_push_unanswered' );
        if ( $qty + $sold !== $before - $by ) {
            return 'read';
        }
        self::settle( $product_id, $by );
        if ( 0 !== $copies ) {
            // The quantity read is the last read from here on, as in settle_hand_fix().
            update_post_meta( $product_id, '_recordtoko_last_qty', $qty );
            update_post_meta( $product_id, '_recordtoko_sales_since', 0 );
            update_post_meta( $product_id, '_recordtoko_took_since', 0 );
        }
        $c['logger']->log( 'RTK-' . $listing_id, 'quantity-push', sprintf(
            'listing %d holds %d on Discogs: the quantity change that got no answer went through after all — %d shop %s settled, not lowered again',
            $listing_id, $qty, $by, 1 === $by ? 'sale' : 'sales'
        ) );
        return 'settled';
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
        if ( ! $listing || self::push_switched_off( $listing ) ) {
            return;
        }
        if ( '1' !== ( RecordToko_Sync_Scheduler::sync_settings()['price_push'] ?? '0' ) ) {
            return; // "Also push shop price changes to Discogs" was switched off after the edit
        }
        $price = (float) $product->get_regular_price();
        if ( $price <= 0 || $price === (float) $product->get_meta( '_recordtoko_last_pushed_price' ) ) {
            return;
        }
        $c = recordtoko_container();
        self::$suppress = true;
        try {
            $r = $c['writer']->pushPrice( $listing, $price, (int) $product_id );
            self::note_token( $c, $r );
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
