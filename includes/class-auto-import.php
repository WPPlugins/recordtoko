<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WordPress side of the automatic import of new Discogs listings (setting
 * "auto_import"; the rules live in \RecordToko\NewListingImporter):
 *
 *  - the high-water mark: the highest Discogs listing id an import has
 *    covered. Raised whenever an import is confirmed on the Import tab.
 *    Installs from before 0.6.0 derive it once from the shop itself: every
 *    RTK-… SKU came from an import, trashed products included.
 *  - the skip list: listing ids never to add. Kept as an option for
 *    products the seller deletes from now on (trash or permanent, current
 *    link and archived ones), and completed at run time from what the shop
 *    already knows: archived links of every product (trash included), links
 *    of trashed products, and every listing created from the shop (a record
 *    listed from the shop whose product is gone was deleted on purpose).
 *  - the retry list: listings a manual import failed on. The import raised
 *    the high-water mark over them, so they are named explicitly.
 *  - the run itself, right after the daily reconcile, on the listings the
 *    reconcile found for sale on Discogs but not in the shop.
 */
class RecordToko_Auto_Import {
    const HIGH_WATER = 'recordtoko_import_high_water';
    const SKIP       = 'recordtoko_auto_import_skip';
    const RETRY      = 'recordtoko_auto_import_retry';
    /** Listing id → number of runs it failed on; those go to the back of the queue. */
    const FAILURES   = 'recordtoko_auto_import_failures';
    /** Listing ids whose product was removed from the shop with a shop sale still open on it. */
    const REMOVED_OPEN = 'recordtoko_removed_open';
    /** Mark as it was before the running manual import raised it, so a reset can undo that. */
    const HIGH_WATER_BEFORE = 'recordtoko_import_high_water_before';
    /** The skip list keeps the most recent deletions only; older ids are below the high-water mark anyway. */
    const SKIP_CAP = 20000;

    public static function init(): void {
        add_action( 'wp_trash_post', array( __CLASS__, 'on_product_removed' ) );
        add_action( 'before_delete_post', array( __CLASS__, 'on_product_removed' ) );
    }

    /** Highest listing id an import has covered; computed from the shop the first time. */
    public static function high_water(): int {
        $stored = get_option( self::HIGH_WATER, false );
        if ( false !== $stored ) {
            return max( 0, (int) $stored );
        }
        $derived = self::derive_high_water();
        update_option( self::HIGH_WATER, $derived, false );
        return $derived;
    }

    /** An import was confirmed: everything up to its highest listing id is now covered. */
    public static function raise_high_water( int $listing_id ): void {
        if ( $listing_id > self::high_water() ) {
            update_option( self::HIGH_WATER, $listing_id, false );
        }
    }

    /**
     * Highest listing id in an RTK-… SKU (any status, trash included) or in
     * an import's 'create' log line. List-tab records keep their own SKU, so
     * a listing made from the shop does not raise the mark.
     */
    private static function derive_high_water(): int {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- runs once per site; MAX over the plugin's own SKU prefix and log table, no user input.
        $from_skus = (int) $wpdb->get_var(
            "SELECT MAX(CAST(SUBSTRING(meta_value, 5) AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'RTK-%'"
        );
        $import_action = 'create'; // the log action an import writes for a new product
        $from_log      = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT MAX(CAST(SUBSTRING(sku, 5) AS UNSIGNED)) FROM {$wpdb->prefix}recordtoko_log WHERE action = %s AND sku LIKE %s",
                $import_action,
                'RTK-%'
            )
        );
        // phpcs:enable
        return max( 0, $from_skus, $from_log );
    }

    /** @return int[] the stored part of the skip list */
    public static function skip_list(): array {
        return array_map( 'intval', (array) get_option( self::SKIP, array() ) );
    }

    /**
     * The full skip list for a run: the stored deletions plus what the shop
     * knows already (see the class comment). Read once a day, so plain
     * queries on the plugin's own meta keys and log are fine.
     *
     * @return int[]
     */
    public static function skip_set(): array {
        global $wpdb;
        $ids = self::skip_list();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once a day; the plugin's own meta keys and log table.
        $histories = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_recordtoko_listing_history' ) );
        $trashed   = $wpdb->get_col( $wpdb->prepare(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = %s",
            '_recordtoko_listing_id',
            'product',
            'trash'
        ) );
        $listed    = 'create-listing'; // the log action for a listing created from the shop
        $created   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT sku FROM {$wpdb->prefix}recordtoko_log WHERE action = %s", $listed ) );
        // phpcs:enable
        foreach ( (array) $histories as $json ) {
            $history = json_decode( (string) $json, true );
            foreach ( is_array( $history ) ? $history : array() as $entry ) {
                $ids[] = (int) ( $entry['listing_id'] ?? 0 );
            }
        }
        foreach ( (array) $trashed as $id ) {
            $ids[] = (int) $id;
        }
        foreach ( (array) $created as $sku ) {
            $ids[] = (int) substr( (string) $sku, 4 );
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /** @return int[] */
    public static function retry_list(): array {
        return array_map( 'intval', (array) get_option( self::RETRY, array() ) );
    }

    /** A manual import failed on these listings: let the automatic import try them. */
    public static function add_retries( array $listing_ids ): void {
        $ids = array_values( array_unique( array_merge( self::retry_list(), array_map( 'intval', $listing_ids ) ) ) );
        update_option( self::RETRY, array_slice( $ids, -self::SKIP_CAP ), false );
    }

    /** Rows a manual import did process: off the retry list. */
    public static function remove_retries( array $listing_ids ): void {
        $drop = array_map( 'intval', $listing_ids );
        update_option( self::RETRY, array_values( array_diff( self::retry_list(), $drop ) ), false );
    }

    /** A product is trashed or deleted: never auto-import its listing again. */
    public static function on_product_removed( $post_id ): void {
        $post_id = (int) $post_id;
        if ( 'product' !== get_post_type( $post_id ) ) {
            return;
        }
        $ids     = array( (int) get_post_meta( $post_id, '_recordtoko_listing_id', true ) );
        $history = json_decode( (string) get_post_meta( $post_id, '_recordtoko_listing_history', true ), true );
        foreach ( is_array( $history ) ? $history : array() as $entry ) {
            $ids[] = (int) ( $entry['listing_id'] ?? 0 );
        }
        $ids = array_filter( $ids );
        // Remember the shop sales still open on its current link: if an import ever brings the
        // listing back (only after Discogs confirms it is for sale), those copies stay out.
        $current = (int) get_post_meta( $post_id, '_recordtoko_listing_id', true );
        if ( $current > 0 ) {
            $open             = (array) get_option( self::REMOVED_OPEN, array() );
            // Keep the highest count ever removed with: a later product for the same listing
            // may have left the shop with fewer sales open, the earlier ones are still sold.
            $open[ $current ] = max( (int) ( $open[ $current ] ?? 0 ), (int) get_post_meta( $post_id, '_recordtoko_pending', true ) );
            update_option( self::REMOVED_OPEN, array_slice( $open, -self::SKIP_CAP, null, true ), false );
        }
        $skip = self::skip_list();
        if ( empty( $ids ) || array() === array_diff( $ids, $skip ) ) {
            return;
        }
        $skip = array_values( array_unique( array_merge( $skip, $ids ) ) );
        update_option( self::SKIP, array_slice( $skip, -self::SKIP_CAP ), false );
    }

    /**
     * Runs after the daily reconcile, on the For Sale listings it found that
     * no product knows. Kept apart from the reconcile's own error handling:
     * a failure here must not read as a failed reconcile.
     */
    public static function run( array $c, bool $practice, string $seller = '' ): void {
        // A manual import in progress creates the same listings: wait while its batches run
        // (six hours at most, so a stuck import does not stop this for good).
        $started = (int) get_option( 'recordtoko_import_started', 0 );
        $running = (int) get_option( 'recordtoko_import_batches_done', 0 ) < (int) get_option( 'recordtoko_import_batches_expected', 0 );
        if ( (int) get_option( 'recordtoko_import_total', 0 ) > 0 && $running && $started > 0 && time() - $started < 6 * HOUR_IN_SECONDS ) {
            $c['logger']->log( '-', 'auto-import', 'a manual import is running — new listings are added on the next run' );
            return;
        }
        try {
            $high_water = self::high_water();
            $new        = $c['reconciler']->newListings();
            $failures   = array_map( 'intval', (array) get_option( self::FAILURES, array() ) );
            $sum        = $c['new_listings']->run( $new, $high_water, self::skip_set(), $practice, array(
                'retry'         => self::retry_list(),
                'failed_before' => array_keys( $failures ),
                'seller'        => $seller,
            ) );
            // A retry is settled once a product knows the listing; a listing the inventory
            // happened to miss today stays on the list.
            $keep = array();
            foreach ( self::retry_list() as $id ) {
                if ( null === $c['store']->findBySku( 'RTK-' . $id ) ) {
                    $keep[] = $id;
                }
            }
            update_option( self::RETRY, $keep, false );
            // Failure counts: up for today's failures, gone for listings no longer waiting.
            $unknown = array_flip( array_map( 'intval', array_column( $new, 'id' ) ) );
            foreach ( array_keys( $sum['failures'] ) as $id ) {
                $failures[ (int) $id ] = ( $failures[ (int) $id ] ?? 0 ) + 1;
            }
            update_option( self::FAILURES, array_intersect_key( $failures, $unknown ), false );
            $c['sync_state']->set( 'auto_import_last', (string) wp_json_encode( array(
                'time'       => gmdate( 'c' ),
                'added'      => (int) $sum['added'],
                'failed'     => (int) $sum['failed'],
                'waiting'    => (int) $sum['waiting'],
                'stopped'    => ! empty( $sum['stopped'] ),
                'stop_reason' => (string) ( $sum['stop_reason'] ?? '' ),
                'no_import'  => $high_water <= 0,
                'practice'   => $practice,
            ) ) );
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Automatic import of new listings failed: ' . $e->getMessage() );
        }
    }
}
