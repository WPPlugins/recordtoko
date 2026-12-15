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
 *    Listings whose external_id names a shop product that does not know
 *    them are added to it as they are found (0.7.6, claimed_by_products()).
 *  - the retry list: listings a manual import failed on. The import raised
 *    the high-water mark over them, so they are named explicitly.
 *  - the run itself, right after the daily reconcile, on the listings the
 *    reconcile found for sale on Discogs but not in the shop.
 *  - the quick check (0.6.2), with every order poll: the newest For Sale
 *    listings only, a few per check, so new records are in the shop within
 *    minutes. The daily run stays as the safety net.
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
    /** Failed runs after which the quick check leaves a listing to the daily run (once a day, like before 0.6.2). */
    const QUICK_TRIES = 3;
    /** One run at a time (quick check or daily run); see lock(). */
    const LOCK = 'recordtoko_auto_import_lock';
    /** Seconds after which a lock counts as left behind by a run that died. */
    const LOCK_TTL = 1800;
    /** Records removed from the shop while Discogs may still offer them, for the next admin page (0.7.6). */
    const REMOVED_NOTICE = 'recordtoko_removed_for_sale';
    /** Names that notice lists; the rest is counted. */
    const NOTICE_NAMES = 5;

    /** @var string this request's lock, '' when it holds none */
    private static $lock_token = '';

    public static function init(): void {
        add_action( 'wp_trash_post', array( __CLASS__, 'on_product_removed' ) );
        add_action( 'before_delete_post', array( __CLASS__, 'on_product_removed' ) );
        add_action( 'admin_notices', array( __CLASS__, 'render_removed_notice' ) );
        add_action( 'untrashed_post', array( __CLASS__, 'on_product_restored' ) );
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

    /**
     * The stored part of the skip list, read from the database itself: Action
     * Scheduler runs several actions in one request, and get_option() would
     * keep serving the copy an earlier poll read — missing a record the
     * seller deleted from the shop in the meantime.
     *
     * @return int[]
     */
    public static function skip_list(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberately bypasses the per-request options cache (see above).
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SKIP ) );
        return null === $raw ? array() : array_map( 'intval', (array) maybe_unserialize( $raw ) );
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
            self::note_still_offered( $post_id, $current );
        }
        $skip = self::skip_list();
        if ( empty( $ids ) || array() === array_diff( $ids, $skip ) ) {
            return;
        }
        $skip = array_values( array_unique( array_merge( $skip, $ids ) ) );
        update_option( self::SKIP, array_slice( $skip, -self::SKIP_CAP ), false );
    }

    /**
     * A linked record leaves the shop (bin or delete) while its Discogs
     * listing may still offer it (0.7.6, gap2.4-2). Removing a product is no
     * sale and Discogs is left as it is, as before; but the activity log on
     * the Sync tab names the listing and the next admin page says it once, so
     * a record that is gone is not sold there by surprise. Left out: a
     * product deleted from the bin (named when it went in), a record kept off
     * Discogs, a listing that is still a Draft, and a record the shop already
     * sold out (its listing went offline then).
     */
    private static function note_still_offered( int $post_id, int $listing_id ): void {
        if ( 'trash' === get_post_status( $post_id )
            || '0' === (string) get_post_meta( $post_id, '_recordtoko_sync_to_discogs', true )
            || 'draft' === (string) get_post_meta( $post_id, '_recordtoko_listing_status', true ) ) {
            return;
        }
        $product = wc_get_product( $post_id );
        if ( ! $product ) {
            return;
        }
        // Shop sales not yet reflected on Discogs are copies Discogs still offers.
        $open = max( 0, (int) get_post_meta( $post_id, '_recordtoko_pending', true ) );
        if ( $product->managing_stock() ) {
            $copies = max( 0, (int) $product->get_stock_quantity() ) + $open;
        } else {
            $copies = 'outofstock' === $product->get_stock_status() ? $open : max( 1, $open );
        }
        if ( $copies < 1 ) {
            return;
        }
        $name = (string) $product->get_name();
        recordtoko_container()['logger']->log( 'RTK-' . $listing_id, 'sync-attention', sprintf(
            '"%s" (product %d) was removed from the shop while Discogs listing %d may still offer %d %s — removing a product is no sale and does not change Discogs: if the record is gone, take the listing offline on Discogs',
            $name,
            $post_id,
            $listing_id,
            $copies,
            1 === $copies ? 'copy' : 'copies'
        ) );
        $notice = (array) get_option( self::REMOVED_NOTICE, array() );
        $names  = array_values( (array) ( $notice['names'] ?? array() ) );
        if ( count( $names ) < self::NOTICE_NAMES ) {
            $names[] = $name;
        }
        update_option( self::REMOVED_NOTICE, array( 'count' => (int) ( $notice['count'] ?? 0 ) + 1, 'names' => $names ), false );
    }

    /** The notice note_still_offered() leaves for the next admin page; shown once. */
    public static function render_removed_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        $notice = (array) get_option( self::REMOVED_NOTICE, array() );
        $count  = (int) ( $notice['count'] ?? 0 );
        if ( $count < 1 ) {
            return;
        }
        delete_option( self::REMOVED_NOTICE );
        $names = array_map( 'strval', array_values( (array) ( $notice['names'] ?? array() ) ) );
        $list  = implode( ', ', $names );
        if ( $count > count( $names ) ) {
            /* translators: 1: names of removed records, 2: number of further removed records */
            $list = sprintf( __( '%1$s and %2$d more', 'recordtoko' ), $list, $count - count( $names ) );
        }
        $text = sprintf(
            /* translators: 1: number of records removed from the shop, 2: their names */
            _n(
                'RecordToko: %1$d record removed from the shop may still be for sale on Discogs: %2$s. Removing a product is no sale and does not change Discogs. If the record is gone, take its listing offline there. The Sync tab log names the listing.',
                'RecordToko: %1$d records removed from the shop may still be for sale on Discogs: %2$s. Removing a product is no sale and does not change Discogs. If a record is gone, take its listing offline there. The Sync tab log names the listings.',
                $count,
                'recordtoko'
            ),
            $count,
            $list
        );
        printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $text ) );
    }

    /**
     * A product is restored from the trash (0.7.6): takes back what the trash
     * wrote for its current link. The record carries the link and its open
     * shop sales again, so the listing is no longer kept out of the import,
     * and the open sales are not remembered for an import that would subtract
     * them long after they were settled. Archived links stay on the skip list
     * (skip_set() adds them anyway).
     */
    public static function on_product_restored( $post_id ): void {
        $post_id = (int) $post_id;
        if ( 'product' !== get_post_type( $post_id ) ) {
            return;
        }
        $current = (int) get_post_meta( $post_id, '_recordtoko_listing_id', true );
        if ( $current <= 0 ) {
            return;
        }
        $open = (array) get_option( self::REMOVED_OPEN, array() );
        if ( array_key_exists( $current, $open ) ) {
            unset( $open[ $current ] );
            update_option( self::REMOVED_OPEN, $open, false );
        }
        $skip = self::skip_list();
        if ( in_array( $current, $skip, true ) ) {
            update_option( self::SKIP, array_values( array_diff( $skip, array( $current ) ) ), false );
        }
    }

    /**
     * Runs after the daily reconcile, on the For Sale listings it found that
     * no product knows. Kept apart from the reconcile's own error handling:
     * a failure here must not read as a failed reconcile.
     */
    public static function run( array $c, bool $practice, string $seller = '' ): void {
        // A manual import in progress creates the same listings: wait while its batches run
        // (six hours at most, so a stuck import does not stop this for good).
        if ( self::manual_import_running() ) {
            $c['logger']->log( '-', 'auto-import', 'a manual import is running — new listings are added on the next run' );
            return;
        }
        if ( ! self::lock() ) {
            $c['logger']->log( '-', 'auto-import', 'a quick check is adding new listings right now — the rest follows on the next check' );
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
                'claimed'       => array( __CLASS__, 'claimed_by_products' ),
                'held'          => self::held_releases( $c ),
                'orders_read_at' => (int) $c['sync_state']->get( 'orders_read_at' ),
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
            // Failure counts: up for today's failures, gone for listings no longer waiting
            // (the reconcile read the whole inventory, so $new is everything still waiting).
            $unknown = array_flip( array_map( 'intval', array_column( $new, 'id' ) ) );
            foreach ( array_keys( $sum['failures'] ) as $id ) {
                $failures[ (int) $id ] = ( $failures[ (int) $id ] ?? 0 ) + 1;
            }
            update_option( self::FAILURES, array_intersect_key( $failures, $unknown ), false );
            // The Sync tab shows the last run that found new listings: a daily run with nothing
            // to add keeps that line, unless it still says "waiting for a first import".
            $prev = json_decode( (string) $c['sync_state']->get( 'auto_import_last' ), true );
            if ( (int) $sum['candidates'] > 0 || $high_water <= 0 || ! is_array( $prev ) || ! empty( $prev['no_import'] ) ) {
                self::remember( $c, $sum, $high_water, $practice, false );
            }
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Automatic import of new listings failed: ' . $e->getMessage() );
        } finally {
            self::unlock();
        }
    }

    /**
     * The quick check (0.6.2), with every order poll: the newest For Sale
     * listings on Discogs (\RecordToko\NewListingScout), at most QUICK_CAP
     * added per check, so a record put up for sale is in the shop within a
     * few minutes and a big batch within the hour. Silent when there is
     * nothing new: it runs every few minutes, the activity log only hears of
     * it when it adds something or fails. Skips while a manual import runs,
     * while another run holds the lock, and after a reconcile that hit its
     * safety brake (the inventory looked wrong; the next clean reconcile
     * lifts that). A listing that keeps failing goes back to the daily run
     * after QUICK_TRIES tries. Not in practice mode for the shop: nothing is created
     * there, so every check would report the same listings again — the
     * daily run reports them once a day.
     *
     * Says what came of it (0.7.7, for "Fetch now"; the order poll does not
     * read it).
     *
     * @param callable|null $stop only with "Fetch now": asked before each record but the first:
     *                            true = no time left, the rest waits for the next check. A press
     *                            tries every listing, and one that fails with it does not count
     *                            towards QUICK_TRIES: three presses in a minute that Discogs does
     *                            not answer would leave the record out until the daily run, or
     *                            for good where that adds none.
     * @return array{result:string,added?:int,failed?:int,waiting?:int,too_new?:int,settling?:int}
     *         result 'done' with the counts of NewListingImporter::run(); a code of
     *         quick_blocked(); 'busy' (another run is adding records); or how Discogs
     *         failed (DiscogsFailure::code())
     */
    public static function run_quick( array $c, bool $practice, string $username, ?callable $stop = null ): array {
        $blocked = self::quick_blocked( $c, $practice );
        if ( '' !== $blocked ) {
            return array( 'result' => $blocked );
        }
        if ( '' === $username ) {
            return array( 'result' => 'error' ); // Discogs did not say whose token it is
        }
        if ( ! self::lock() ) {
            return array( 'result' => 'busy' );
        }
        $high_water = self::high_water();
        $pressed    = null !== $stop;
        try {
            // A listing that failed in QUICK_TRIES runs is left to the daily run, so a
            // stuck one is tried once a day instead of every poll; the scout treats it as known,
            // which also keeps it from forcing a second inventory page on every check.
            $failures = array_map( 'intval', (array) get_option( self::FAILURES, array() ) );
            $stuck    = array();
            foreach ( $failures as $id => $runs ) {
                if ( ! $pressed && $runs >= self::QUICK_TRIES ) {
                    $stuck[] = (int) $id;
                }
            }
            $known = static function ( array $ids ) use ( $stuck ): array {
                $ids = array_map( 'intval', $ids );
                return array_values( array_unique( array_merge( self::known_listing_ids( $ids ), array_intersect( $ids, $stuck ) ) ) );
            };
            $scout = new \RecordToko\NewListingScout( $c['client'], $known );
            $new   = $scout->newListings( $username, $high_water, $username );
            if ( empty( $new ) ) {
                return self::outcome( array() );
            }
            $sum = $c['new_listings']->run( $new, $high_water, self::skip_set(), false, array(
                'failed_before' => array_keys( $failures ),
                'seller'        => $username,
                'stop'          => $stop,
                'cap'           => \RecordToko\NewListingImporter::QUICK_CAP,
                'quick'         => true,
                'claimed'       => array( __CLASS__, 'claimed_by_products' ),
                'held'          => self::held_releases( $c ),
                'orders_read_at' => (int) $c['sync_state']->get( 'orders_read_at' ),
            ) );
            if ( 0 === (int) $sum['candidates'] ) {
                return self::outcome( $sum ); // all on the full skip list, or left for later: nothing to report
            }
            // Only counts up: the check saw the newest listings only, so a listing missing
            // from $new is not proof it stopped waiting. The daily run prunes the list. One that
            // fails with a press goes last from now on (failed_before), no more than that.
            foreach ( array_keys( $sum['failures'] ) as $id ) {
                $before                = $failures[ (int) $id ] ?? 0;
                $failures[ (int) $id ] = $pressed ? max( 1, $before ) : $before + 1;
            }
            update_option( self::FAILURES, $failures, false );
            self::remember( $c, $sum, $high_water, false, true );
            return self::outcome( $sum );
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Quick check for new Discogs listings failed: ' . $e->getMessage() );
            return array( 'result' => \RecordToko\DiscogsFailure::code( $e ) );
        } finally {
            self::unlock();
        }
    }

    /**
     * What keeps the quick check from adding any new listing now (0.7.7):
     * 'practice' (practice mode for the shop), 'no_import' (no first import
     * yet), 'import_running' (a manual import), 'brake' (the last
     * reconciliation hit its safety brake); '' when nothing does. No request.
     */
    public static function quick_blocked( array $c, bool $practice ): string {
        if ( $practice ) {
            return 'practice';
        }
        if ( self::high_water() <= 0 ) {
            return 'no_import';
        }
        if ( self::manual_import_running() ) {
            return 'import_running';
        }
        return '1' === (string) $c['sync_state']->get( 'reconcile_brake' ) ? 'brake' : '';
    }

    /** The outcome of a quick check, out of the importer's sum; stopped by Discogs with nothing added is no success. */
    private static function outcome( array $sum ): array {
        $out = array( 'result' => 0 === (int) ( $sum['added'] ?? 0 ) && 'rate_limited' === ( $sum['stop_reason'] ?? '' ) ? 'rate' : 'done' );
        foreach ( array( 'added', 'failed', 'waiting', 'too_new', 'settling' ) as $key ) {
            $out[ $key ] = (int) ( $sum[ $key ] ?? 0 );
        }
        return $out;
    }

    /**
     * Releases of Discogs sales still waiting for the listing with their
     * copies left (0.7.7, ListingSplitFollower): a new listing of one of
     * them may be that remainder, so it waits for a later run.
     *
     * @return int[]
     */
    private static function held_releases( array $c ): array {
        return isset( $c['splits'] ) ? array_map( 'intval', (array) $c['splits']->heldReleases() ) : array();
    }

    /**
     * Of these new listings, the ones a shop product claims (0.7.6, gap2.2-4):
     * a listing made from the shop carries the product id as its external_id.
     * When that product does not know the listing (a database restored to a
     * point before the listing was made, say), adding the listing would offer
     * the one copy twice. A product of another release does not claim it: the
     * seller's own numbering on Discogs can match a product id by chance. That
     * chance match is only ruled out when the product has a release id: a
     * product without one (merchandise, a record whose release was chosen
     * after the backup) claims any listing whose reference equals its id.
     * Held listings go on the stored skip list, so they are named only once;
     * NewListingImporter names them in the log. The manual import on the
     * Import tab does not look at that list, so the seller can still add a
     * listing held by chance there.
     *
     * @param array<int,array> $listings raw inventory listings
     * @return array<int,string> listing id → the claiming product, for the log
     */
    public static function claimed_by_products( array $listings ): array {
        $held = array();
        foreach ( $listings as $listing ) {
            $id  = (int) ( $listing['id'] ?? 0 );
            $ref = $listing['external_id'] ?? '';
            if ( $id <= 0 || ! is_scalar( $ref ) || ! preg_match( '/^\d{1,19}$/', trim( (string) $ref ) ) ) {
                continue;
            }
            $product_id = (int) trim( (string) $ref );
            if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) ) {
                continue;
            }
            $release = (int) get_post_meta( $product_id, '_recordtoko_release_id', true );
            if ( $release > 0 && $release !== (int) ( $listing['release']['id'] ?? 0 ) ) {
                continue;
            }
            $product     = wc_get_product( $product_id );
            $held[ $id ] = $product
                ? sprintf( '"%s" (product %d)', (string) $product->get_name(), $product_id )
                : sprintf( 'product %d', $product_id );
        }
        if ( array() !== $held ) {
            $skip = array_values( array_unique( array_merge( self::skip_list(), array_keys( $held ) ) ) );
            update_option( self::SKIP, array_slice( $skip, -self::SKIP_CAP ), false );
        }
        return $held;
    }

    /**
     * Of these listing ids, the ones the shop already knows: a product with
     * the RTK-… SKU or a link to the listing (any status, trash included),
     * or a listing on the stored skip list. Two queries for a whole page of
     * listings, cheap enough for every poll.
     *
     * @param int[] $listing_ids
     * @return int[]
     */
    public static function known_listing_ids( array $listing_ids ): array {
        global $wpdb;
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $listing_ids ) ) ) );
        if ( empty( $ids ) ) {
            return array();
        }
        $skus  = array_map( static function ( int $id ): string { return 'RTK-' . $id; }, $ids );
        $marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one IN list of %s placeholders built from the count of ids; values are passed to prepare().
        $by_sku  = $wpdb->get_col( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value IN ($marks)",
            $skus
        ) );
        $by_link = $wpdb->get_col( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_recordtoko_listing_id' AND meta_value IN ($marks)",
            array_map( 'strval', $ids )
        ) );
        // phpcs:enable
        $known = array_intersect( $ids, self::skip_list() );
        foreach ( (array) $by_sku as $sku ) {
            $known[] = (int) substr( (string) $sku, 4 );
        }
        foreach ( (array) $by_link as $id ) {
            $known[] = (int) $id;
        }
        return array_values( array_unique( array_intersect( array_map( 'intval', $known ), $ids ) ) );
    }

    /** A manual import's batches are still running (six hours at most, so a stuck import does not block this for good). */
    private static function manual_import_running(): bool {
        $started = (int) get_option( 'recordtoko_import_started', 0 );
        $running = (int) get_option( 'recordtoko_import_batches_done', 0 ) < (int) get_option( 'recordtoko_import_batches_expected', 0 );
        return (int) get_option( 'recordtoko_import_total', 0 ) > 0 && $running && $started > 0 && time() - $started < 6 * HOUR_IN_SECONDS;
    }

    /** The Sync tab's line on the last run that had something to do. */
    private static function remember( array $c, array $sum, int $high_water, bool $practice, bool $quick ): void {
        $c['sync_state']->set( 'auto_import_last', (string) wp_json_encode( array(
            'time'        => gmdate( 'c' ),
            'added'       => (int) $sum['added'],
            'failed'      => (int) $sum['failed'],
            'waiting'     => (int) $sum['waiting'],
            'stopped'     => ! empty( $sum['stopped'] ),
            'stop_reason' => (string) ( $sum['stop_reason'] ?? '' ),
            'no_import'   => $high_water <= 0,
            'practice'    => $practice,
            'quick'       => $quick,
        ) ) );
    }

    /**
     * One run at a time — the quick check and the daily run could otherwise
     * create the same record twice when Action Scheduler runs them side by
     * side. An INSERT IGNORE on the options table is atomic; a lock older
     * than LOCK_TTL belongs to a run that died and is taken over.
     */
    private static function lock(): bool {
        global $wpdb;
        $token = time() . '|' . bin2hex( random_bytes( 6 ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock row must bypass the options cache.
        $got = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::LOCK,
            $token
        ) );
        if ( ! $got ) {
            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
            if ( time() - (int) $held < self::LOCK_TTL ) {
                return false;
            }
            $got = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $token,
                self::LOCK,
                $held
            ) );
        }
        // phpcs:enable
        if ( 1 !== (int) $got ) {
            return false;
        }
        self::$lock_token = $token;
        return true;
    }

    /** Releases the lock — only our own, never one a later run took over. */
    private static function unlock(): void {
        global $wpdb;
        if ( '' === self::$lock_token ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see lock().
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$lock_token ) );
        self::$lock_token = '';
        wp_cache_delete( self::LOCK, 'options' );
    }
}
