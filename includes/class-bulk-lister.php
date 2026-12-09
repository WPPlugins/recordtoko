<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Background queue that creates Draft listings for many records at once.
 * One Action Scheduler action per record keeps every create Draft-first,
 * individually logged and rate-limited by the DiscogsClient itself.
 */
class RecordToko_Bulk_Lister {
    const HOOK = 'recordtoko_bulk_create';

    public static function init(): void {
        add_action( self::HOOK, array( __CLASS__, 'handle' ) );
    }

    /**
     * Queues the given products; skips ones already listed or already queued.
     *
     * @param array<int,int> $product_ids
     * @return int how many were actually queued
     */
    public static function queue( array $product_ids ): int {
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return 0;
        }
        $queued = 0;
        foreach ( $product_ids as $id ) {
            $id = (int) $id;
            if ( $id <= 0 || '' !== (string) get_post_meta( $id, '_recordtoko_listing_id', true ) ) {
                continue;
            }
            if ( as_has_scheduled_action( self::HOOK, array( $id ), RecordToko_Sync_Scheduler::GROUP ) ) {
                continue;
            }
            as_enqueue_async_action( self::HOOK, array( $id ), RecordToko_Sync_Scheduler::GROUP );
            $queued++;
        }
        return $queued;
    }

    /** Number of creates still waiting in the queue. */
    public static function pending(): int {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return 0;
        }
        $ids = as_get_scheduled_actions(
            array( 'hook' => self::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500 ),
            'ids'
        );
        return count( (array) $ids );
    }

    /** Creates one Draft listing from a product's stored details. */
    public static function handle( $product_id ): void {
        $product = wc_get_product( (int) $product_id );
        if ( ! $product ) {
            return;
        }
        if ( '' !== (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
            return; // listed meanwhile (manual create or a second queue run)
        }
        if ( $product->managing_stock() ? (int) $product->get_stock_quantity() < 1 : 'instock' !== $product->get_stock_status() ) {
            return; // sold since it was queued: nothing to list
        }
        if ( '0' === (string) $product->get_meta( '_recordtoko_sync_to_discogs' ) ) {
            return; // per-record "do not offer on Discogs"
        }
        $c = recordtoko_container();
        if ( ! $product->is_type( 'simple' ) ) {
            // A sale of a variation never reaches the parent a link would sit on (0.7.6).
            $c['logger']->log(
                '' !== (string) $product->get_sku() ? (string) $product->get_sku() : 'product-' . $product->get_id(),
                'sync-skip',
                sprintf( 'Bulk list skipped "%s": only a simple product can be listed on Discogs (one simple product per listing)', $product->get_name() )
            );
            return;
        }
        $price = (string) $product->get_meta( '_recordtoko_target_price' );
        $row   = array(
            'release_id'       => (int) $product->get_meta( '_recordtoko_release_id' ),
            'condition'        => (string) $product->get_meta( '_recordtoko_media_condition' ),
            'sleeve_condition' => (string) $product->get_meta( '_recordtoko_sleeve_condition' ),
            'price'            => '' !== $price ? (float) $price : (float) $product->get_regular_price(),
        );
        $composed = $c['composer']->compose( $row );
        if ( ! empty( $composed['errors'] ) ) {
            $c['logger']->log(
                '' !== (string) $product->get_sku() ? (string) $product->get_sku() : 'product-' . $product->get_id(),
                'sync-skip',
                sprintf( 'Bulk list skipped "%s": %s', $product->get_name(), implode( ' ', $composed['errors'] ) )
            );
            return;
        }
        $result = $c['writer']->createListing( $composed['payload'], $product->get_id() );
        if ( 'ok' === $result['outcome'] ) {
            update_post_meta( $product->get_id(), '_recordtoko_listing_id', (string) $result['listing_id'] );
            update_post_meta( $product->get_id(), '_recordtoko_listing_status', 'draft' );
            RecordToko_Order_Listener::prepare_linked_product( (int) $product->get_id(), (float) $composed['payload']['price'] );
        }
    }
}
