<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * One-time data work that runs when a site first loads a new version (from
 * recordtoko_maybe_upgrade_schema(), in an admin request by a shop manager
 * or administrator).
 */
class RecordToko_Upgrade {
    /** Set once the first-read repair has completed on this site (value: when). */
    const FIRST_READ_REPAIR = 'recordtoko_first_read_repair';
    /** Present while a repair runs (inserted with INSERT IGNORE: only one request gets it). */
    const REPAIR_LOCK = 'recordtoko_first_read_repair_lock';
    /** Postmeta on a product the repair could not settle: the pending it left. */
    const REVIEW = '_recordtoko_repair_review';
    /** Postmeta on every product the repair decided on: the log id of its first-read line. */
    const SEEN = '_recordtoko_repair_seen';
    /** Seconds one admin request may spend on the repair before it hands over to the next. */
    const TIME_BUDGET = 20;

    /** Log actions after the old first read that do not change the copies of a record. */
    const HARMLESS_ACTIONS = array( 'update', 'would-update', 'import-hold', 'skip', 'would-skip' );

    public static function run(): void {
        self::repair_first_read();
    }

    /**
     * Called on every admin request of a manager (cheap once done): resumes
     * a repair an earlier request could not finish (time-out, fatal).
     */
    public static function resume(): void {
        if ( false === get_option( self::FIRST_READ_REPAIR, false ) ) {
            self::repair_first_read();
        }
    }

    /**
     * 0.6.0: takes the phantom shop-side removals out of pending that the
     * first read of 0.5.0/0.5.1 recorded for records imported by 0.4 or
     * earlier (always 1 copy in the shop, whatever Discogs held). The rules
     * are \RecordToko\FirstReadRepair; this collects the input: the old
     * 'reconcile-init' log line, today's bookkeeping, whether anything
     * happened to the record since (log lines, booked shop orders), and —
     * only for a record the repair can settle — the shop orders never
     * booked, which are then marked so they count once.
     *
     * A record untouched since the first read is corrected and logged as
     * 'migration-fix'. Any other record keeps every removal and is logged as
     * 'migration-review' for a manual check. Only pending changes here; the
     * stock follows at the next reconcile (which respects practice mode),
     * queued right away when anything was corrected.
     *
     * Resumable: a record that already has a migration line after its first
     * read is skipped, one request stops after TIME_BUDGET seconds and the
     * next admin request carries on, and the done flag is set only when the
     * whole shop was seen. The lock is an INSERT IGNORE on the options table,
     * so two requests can never both work; a lock older than ten minutes is
     * a crashed run and is taken over.
     */
    public static function repair_first_read(): void {
        if ( false !== get_option( self::FIRST_READ_REPAIR, false ) || ! function_exists( 'wc_get_order' ) ) {
            return;
        }
        if ( false === get_option( 'recordtoko_legacy_lines_marked', false ) ) {
            return; // the one-time pass (order lines, unmanaged links) comes first; resumed later
        }
        if ( ! self::claim( self::REPAIR_LOCK ) ) {
            return;
        }

        global $wpdb;
        $started    = time();
        $c          = recordtoko_container();
        $store      = $c['store'];
        $settings   = RecordToko_Sync_Scheduler::sync_settings();
        $maintained = '1' !== $settings['practice_pull'];
        $fixed      = 0;
        $cleared    = 0;
        $finished   = true;

        // Every old first-read line in one go: the latest per record.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, one-time repair.
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, detail FROM {$wpdb->prefix}recordtoko_log WHERE action = %s ORDER BY id", 'reconcile-init' ), ARRAY_A );
        $inits = array();
        foreach ( (array) $rows as $row ) {
            $inits[ (string) $row['sku'] ] = $row;
        }

        $booked_ids = empty( $inits ) ? array() : self::products_with_booked_orders();
        foreach ( empty( $inits ) ? array() : $store->linkedProducts() as $product ) {
            if ( time() - $started > self::TIME_BUDGET ) {
                $finished = false; // the next admin request carries on
                break;
            }
            $id  = (int) $product['id'];
            $sku = 'RTK-' . (int) $product['listing_id'];
            if ( ! isset( $inits[ $sku ] ) ) {
                continue;
            }
            $init_id = (int) $inits[ $sku ]['id'];
            // Read fresh: another request may have booked a sale since this loop started.
            wp_cache_delete( $id, 'post_meta' );
            if ( (int) get_post_meta( $id, self::SEEN, true ) === $init_id ) {
                continue; // decided by an earlier, interrupted run
            }
            $pending  = max( 0, (int) get_post_meta( $id, '_recordtoko_pending', true ) );
            $last_qty = max( 0, (int) get_post_meta( $id, '_recordtoko_last_qty', true ) );
            $init     = \RecordToko\FirstReadRepair::parseInitDetail( (string) $inits[ $sku ]['detail'] );
            if ( $pending <= 0 || $last_qty <= 0 || null === $init ) {
                continue;
            }
            $actions = self::actions_since( $sku, $init_id );
            if ( in_array( 'migration-fix', $actions, true ) || in_array( 'migration-review', $actions, true ) ) {
                update_post_meta( $id, self::SEEN, $init_id );
                continue; // handled before the progress marker existed
            }
            $stock = (int) get_post_meta( $id, '_stock', true );
            $now   = array(
                'pending'     => $pending,
                'stock'       => $stock,
                'last_qty'    => $last_qty,
                'sales_since' => max( 0, (int) get_post_meta( $id, '_recordtoko_sales_since', true ) ),
            );
            $quiet     = array() === array_diff( $actions, self::HARMLESS_ACTIONS ) && ! isset( $booked_ids[ $id ] );
            $shop_copy = 'publish' === get_post_status( $id ) && 'yes' === (string) get_post_meta( $id, '_manage_stock', true );
            $was       = (string) get_post_meta( $id, '_recordtoko_was_unmanaged', true );
            if ( 'instock' === $was ) {
                // Linked with unmanaged stock under 0.5.x: its first read saw 0, but the record
                // was in stock (1 copy, as the one-time pass has set it now), not sold.
                $init['stock'] = 1;
            }
            // Old shop orders only count where the repair can settle the record; elsewhere
            // they stay unmarked, exactly as 0.5.x left them.
            $untouched = \RecordToko\FirstReadRepair::isUntouched( $now, $init, $quiet );
            $orders    = $untouched ? $store->unbookedShopSales( $id, null ) : 0;
            $result    = \RecordToko\FirstReadRepair::repair( $now, $init, $orders, $quiet, $maintained, $shop_copy );

            if ( $result['review'] ) {
                if ( $result['pending'] !== $pending ) {
                    $store->updateSyncState( $id, array( 'pending' => $result['pending'] ) );
                }
                update_post_meta( $id, self::REVIEW, $result['pending'] );
                update_post_meta( $id, self::SEEN, $init_id );
                $c['logger']->log( $sku, 'migration-review', sprintf(
                    'check by hand: the first read under 0.5.0/0.5.1 (Discogs %d, shop %d) recorded %d shop-side removals, which may include removals that never happened (versions up to 0.4 always put 1 copy in the shop). %s, so the plugin cannot tell phantom from real sales and kept %d open. Count the copies you have and set the shop stock by hand.',
                    $init['qty'], $init['stock'], $init['pending'],
                    self::review_reason( $init, $now, $shop_copy ),
                    $result['pending']
                ) );
                continue;
            }
            if ( $result['pending'] >= $pending ) {
                update_post_meta( $id, self::SEEN, $init_id );
                continue;
            }
            $store->updateSyncState( $id, array( 'pending' => $result['pending'] ) );
            update_post_meta( $id, self::SEEN, $init_id );
            if ( $orders > 0 ) {
                $store->markShopSalesBooked( $id, null );
            }
            $c['logger']->log( $sku, 'migration-fix', sprintf(
                'pending %d → %d: the first read under 0.5.0/0.5.1 counted %d shop-side removal%s that never happened (versions up to 0.4 always put 1 copy in the shop); the next reconcile sets the stock to %d%s. Sold copies elsewhere without lowering Discogs? Then set the stock by hand.',
                $pending, $result['pending'], $pending - $result['pending'], 1 === $pending - $result['pending'] ? '' : 's', max( 0, $last_qty - $result['pending'] ),
                $maintained ? '' : ' (practice mode for the shop is on: until you switch it off, the reconcile only logs this)'
            ) );
            $fixed++;
            $cleared += $pending - $result['pending'];
        }

        if ( $finished ) {
            update_option( self::FIRST_READ_REPAIR, gmdate( 'c' ), false );
        }
        self::release( self::REPAIR_LOCK );

        if ( $fixed <= 0 ) {
            return;
        }
        $state = $c['sync_state'];
        $state->set( 'shop_sold_open', (string) max( 0, (int) $state->get( 'shop_sold_open' ) - $cleared ) );
        if ( function_exists( 'as_enqueue_async_action' ) && '1' === $settings['enabled_pull'] && '' !== (string) get_option( 'recordtoko_token', '' ) ) {
            as_enqueue_async_action( RecordToko_Sync_Scheduler::RECONCILE_HOOK, array(), RecordToko_Sync_Scheduler::GROUP );
        }
    }

    /** Why the repair could not settle a record, for the migration-review line. */
    private static function review_reason( array $init, array $now, bool $shop_copy ): string {
        if ( $init['stock'] >= 2 ) {
            return sprintf( 'That first read saw %d copies in the shop, so the stock was managed by hand and those removals may be real', $init['stock'] );
        }
        if ( ! $shop_copy && 0 === $init['stock'] ) {
            return 'The product is not published or does not manage its stock, so its empty shop proves nothing either way';
        }
        if ( $now['last_qty'] === $init['qty'] && $now['stock'] === $init['stock'] && $now['pending'] === $init['pending'] ) {
            return 'Something happened to this record since then (see its log lines)';
        }
        return sprintf( 'The record changed since then (now Discogs %d, shop %d)', $now['last_qty'], $now['stock'] );
    }

    /**
     * Takes a one-request lock stored as an option; true when this request
     * may work. An INSERT IGNORE on the options table, because add_option()
     * upserts and would let two requests both believe they won. A lock older
     * than ten minutes belongs to a crashed request and is taken over.
     */
    public static function claim( string $name ): bool {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock needs INSERT IGNORE on the options table; add_option() upserts.
        $got = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
        if ( 1 !== $got ) {
            $since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
            if ( time() - $since < 10 * MINUTE_IN_SECONDS ) {
                return false;
            }
            // A crashed run: take over only if no other request did so meanwhile.
            $got = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $name, (string) $since ) );
        }
        // phpcs:enable
        wp_cache_delete( $name, 'options' );
        return 1 === $got;
    }

    public static function release( string $name ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock lives outside the options API on purpose (see claim()).
        $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
        wp_cache_delete( $name, 'options' );
    }

    /**
     * Products the repair left for a manual check that nobody has touched
     * since. As soon as a product's open removals change (the seller set the
     * stock by hand, lowered the quantity on Discogs, a sale was booked) or
     * its link is gone, it drops off the list for good.
     *
     * @return int[] product ids
     */
    public static function open_reviews(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own review flag; a handful of rows at most.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::REVIEW ), ARRAY_A );
        $open = array();
        foreach ( (array) $rows as $row ) {
            $id = (int) $row['post_id'];
            if ( (int) get_post_meta( $id, '_recordtoko_pending', true ) === (int) $row['meta_value']
                && '' !== (string) get_post_meta( $id, '_recordtoko_listing_id', true ) ) {
                $open[] = $id;
            } else {
                delete_post_meta( $id, self::REVIEW );
            }
        }
        return $open;
    }

    /** "I checked them": clears every review flag. */
    public static function dismiss_reviews(): void {
        delete_post_meta_by_key( self::REVIEW );
    }

    /** @return array<int,bool> ids of products with at least one order line booked by the listener */
    private static function products_with_booked_orders(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce order item meta (no API filters on it), one query for the whole repair.
        $ids = $wpdb->get_col(
            "SELECT DISTINCT pid.meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta pid
             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta bk ON bk.order_item_id = pid.order_item_id AND bk.meta_key = '_recordtoko_booked'
             WHERE pid.meta_key = '_product_id'"
        );
        return array_fill_keys( array_map( 'intval', (array) $ids ), true );
    }

    /** @return string[] the log actions for this record after the first-read line (log id $init_id) */
    private static function actions_since( string $sku, int $init_id ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, indexed on (sku, action); one-time repair.
        return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT action FROM {$wpdb->prefix}recordtoko_log WHERE sku = %s AND id > %d", $sku, $init_id ) ) );
    }

}
