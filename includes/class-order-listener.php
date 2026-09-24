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
        add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'on_product_updated' ), 10, 2 );
        add_action( 'recordtoko_push_pause', array( __CLASS__, 'push_pause' ), 10, 2 );
        add_action( 'recordtoko_push_resume', array( __CLASS__, 'push_resume' ), 10, 2 );
        add_action( 'recordtoko_push_qty', array( __CLASS__, 'push_qty' ), 10, 2 );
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

    /** Copies on the Discogs listing as last read; never read (0) counts as one. */
    private static function copies( int $product_id ): int {
        $n = (int) get_post_meta( $product_id, '_recordtoko_last_qty', true );
        return $n > 0 ? $n : 1;
    }

    /** Records the shop stock as the plugin saw it, the baseline for hand-edit deltas. */
    private static function remember_stock( $product ): void {
        update_post_meta( $product->get_id(), '_recordtoko_last_shop_stock', (int) $product->get_stock_quantity() );
    }

    /**
     * Brings the booked copies of an order in line with what WooCommerce has
     * actually taken out of stock for it: the per-line-item _reduced_stock
     * meta, which WooCommerce sets on reduce, lowers on a refund restock and
     * removes on restore. The difference with what was booked before (item
     * meta _recordtoko_booked) goes into that record's pending, in either
     * direction. Idempotent: a hook that fires again without a stock change
     * (admin "Reduce stock" on an already reduced order, "Restore stock"
     * after a refund restock) books nothing. Pure bookkeeping, so it runs
     * regardless of the push setting and of practice mode.
     *
     * Products without a listing id are not ours and are skipped; the
     * per-record "do not list" switch is deliberately ignored here, because
     * a sold copy is sold whichever way the record syncs. Orders and items
     * are only touched through the CRUD objects (HPOS-safe).
     */
    private static function sync_booked( $order ): void {
        $order = $order instanceof WC_Abstract_Order ? $order : wc_get_order( $order );
        if ( ! $order ) {
            return;
        }
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $product = $item->get_product();
            if ( ! $product || '' === (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
                continue;
            }
            $reduced = max( 0, (int) $item->get_meta( '_reduced_stock', true ) );
            $booked  = max( 0, (int) $item->get_meta( '_recordtoko_booked', true ) );
            if ( $reduced === $booked ) {
                continue;
            }
            $product_id = (int) $product->get_id();
            self::set_pending( $product_id, self::pending( $product_id ) + ( $reduced - $booked ) );
            self::remember_stock( $product );
            $item->update_meta_data( '_recordtoko_booked', $reduced );
            $item->save();
        }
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
            return;
        }
        update_post_meta( $product_id, '_recordtoko_last_shop_stock', (int) get_post_meta( $product_id, '_stock', true ) );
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
        if ( ! $order || '1' === (string) $order->get_meta( '_recordtoko_discogs_synced' ) ) {
            return;
        }
        $queued = 0;
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $product = $item->get_product();
            $listing = self::syncable_listing( $product );
            if ( $listing ) {
                $product_id = (int) $product->get_id();
                $hook       = self::copies( $product_id ) > 1 ? 'recordtoko_push_qty' : 'recordtoko_push_pause';
                self::queue_once( $hook, array( $listing, $product_id ) );
                $queued++;
            }
        }
        if ( $queued ) {
            $order->update_meta_data( '_recordtoko_discogs_synced', '1' );
            $order->save();
        }
    }

    /** A cancelled/refunded shop order: offer the records again on Discogs. */
    public static function on_order_reversed( $order_id ): void {
        if ( ! self::push_enabled() ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order || '1' !== (string) $order->get_meta( '_recordtoko_discogs_synced' ) ) {
            return;
        }
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $listing = self::syncable_listing( $item->get_product() );
            if ( $listing ) {
                self::queue_once( 'recordtoko_push_resume', array( $listing, $item->get_product()->get_id() ) );
            }
        }
        $order->update_meta_data( '_recordtoko_discogs_synced', '' );
        $order->save();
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
        // Without a baseline (first edit ever) only the baseline is set.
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
            if ( self::copies( $product_id ) > 1 ) {
                // Multi-copy listing: the handler lowers the quantity to
                // N - pending; a stock increase leaves Discogs untouched.
                self::queue_once( 'recordtoko_push_qty', array( $listing, $product_id ) );
            } else {
                $qty = (int) $product->get_stock_quantity();
                self::queue_once( $qty > 0 ? 'recordtoko_push_resume' : 'recordtoko_push_pause', array( $listing, $product_id ) );
            }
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
    public static function push_pause( $listing_id, $product_id ): void {
        $c          = recordtoko_container();
        $s          = RecordToko_Sync_Scheduler::sync_settings();
        $listing_id = (int) $listing_id;
        $product_id = (int) $product_id;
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
            if ( 'ok' === $r && self::copies( $product_id ) <= 1 ) {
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
    public static function push_qty( $listing_id, $product_id ): void {
        $product_id = (int) $product_id;
        $by         = self::pending( $product_id );
        if ( $by <= 0 ) {
            return; // nothing open
        }
        $c = recordtoko_container();
        self::$suppress = true;
        try {
            $r = $c['writer']->lowerQuantityBy( (int) $listing_id, $by, $product_id );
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
            if ( (int) $r['quantity'] >= 0 ) {
                // We just read the real Discogs quantity — keep the bookkeeping current.
                update_post_meta( $product_id, '_recordtoko_last_qty', (int) $r['quantity'] );
            }
        } finally {
            self::$suppress = false;
        }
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
                $product->save();
            }
        } finally {
            self::$suppress = false;
        }
    }
}
