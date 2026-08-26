<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Listens to WooCommerce events (paid orders, price/stock edits) and queues
 * the matching Discogs writes as background actions. All actual Discogs
 * traffic goes through \RecordToko\DiscogsWriter, which honours practice mode.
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
        add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'on_product_updated' ), 10, 2 );
        add_action( 'recordtoko_push_pause', array( __CLASS__, 'push_pause' ), 10, 2 );
        add_action( 'recordtoko_push_resume', array( __CLASS__, 'push_resume' ), 10, 2 );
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

    /** A paid shop order: take the sold records offline on Discogs. */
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
            $listing = self::syncable_listing( $item->get_product() );
            if ( $listing ) {
                self::queue_once( 'recordtoko_push_pause', array( $listing, $item->get_product()->get_id() ) );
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

    /** Manual product edits: price changes (optional) and stock changes. */
    public static function on_product_updated( $product, $updated_props ): void {
        if ( self::$suppress ) {
            return;
        }
        // A hand-edited price on one of our records locks that price, so the
        // next re-import will not overwrite it with the rule-driven price.
        // Written straight to postmeta: calling $product->save() here would loop.
        if ( ( in_array( 'regular_price', $updated_props, true ) || in_array( 'price', $updated_props, true ) )
            && '' !== (string) $product->get_meta( '_recordtoko_listing_id' )
            && '1' !== (string) $product->get_meta( '_recordtoko_price_lock' ) ) {
            update_post_meta( $product->get_id(), '_recordtoko_price_lock', '1' );
        }
        if ( ! self::push_enabled() ) {
            return;
        }
        $listing = self::syncable_listing( $product );
        if ( ! $listing ) {
            return;
        }
        $s = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' === $s['price_push'] && ( in_array( 'regular_price', $updated_props, true ) || in_array( 'price', $updated_props, true ) ) ) {
            // Debounced per product: the handler reads the price at run time.
            if ( function_exists( 'as_schedule_single_action' )
                && false === as_has_scheduled_action( 'recordtoko_push_price', array( $product->get_id() ), RecordToko_Sync_Scheduler::GROUP ) ) {
                as_schedule_single_action( time() + 30, 'recordtoko_push_price', array( $product->get_id() ), RecordToko_Sync_Scheduler::GROUP );
            }
        }
        if ( in_array( 'stock_quantity', $updated_props, true ) ) {
            $qty = (int) $product->get_stock_quantity();
            self::queue_once( $qty > 0 ? 'recordtoko_push_resume' : 'recordtoko_push_pause', array( $listing, $product->get_id() ) );
        }
    }

    /* ---- background handlers (run via Action Scheduler) ---- */

    public static function push_pause( $listing_id, $product_id ): void {
        $c = recordtoko_container();
        $s = RecordToko_Sync_Scheduler::sync_settings();
        self::$suppress = true;
        try {
            if ( '1' === $s['delete_mode'] ) {
                $c['writer']->removeListing( (int) $listing_id );
            } else {
                $c['writer']->pauseListing( (int) $listing_id, (int) $product_id );
            }
        } finally {
            self::$suppress = false;
        }
    }

    public static function push_resume( $listing_id, $product_id ): void {
        $c = recordtoko_container();
        self::$suppress = true;
        try {
            $c['writer']->resumeListing( (int) $listing_id, (int) $product_id );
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
            if ( 'ok' === $c['writer']->pushPrice( $listing, $price, (int) $product_id ) ) {
                $product->update_meta_data( '_recordtoko_last_pushed_price', (string) $price );
                $product->save();
            }
        } finally {
            self::$suppress = false;
        }
    }
}
