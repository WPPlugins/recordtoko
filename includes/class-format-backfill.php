<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "Fill the format" on the Import tab (0.7.7). Since 0.7.7 the import gives
 * a record the shop's format attribute (LP, 12", 10", 7"); records imported
 * earlier have none. This gives them theirs, read from the title RecordToko
 * gave them, by the import's own rule (RecordToko_WC_Product_Store::
 * formatFromTitle()).
 *
 * Only when an admin presses the button: no cron, no upgrade routine, no
 * activation hook — the one hook is the admin's own request (capability
 * manage_woocommerce and a nonce, also on the form that works without
 * JavaScript). It goes in portions of PORTION records, ordered by product
 * id; the last id done is kept (CURSOR), so a run that is stopped or cut
 * off goes on where it was, and is forgotten once every record is checked.
 * Pressed again, it finds every format in place and changes nothing.
 *
 * Asks Discogs nothing, and queues nothing for it: only the format
 * attribute is saved, with the order listener muted.
 */
class RecordToko_Format_Backfill {

    const CAP = 'manage_woocommerce';

    /** The nonce action, and the admin-ajax action. */
    const ACTION = 'recordtoko_format_fill';

    /** Option: the id of the last product a run checked; absent when no run is under way. */
    const CURSOR = 'recordtoko_format_fill_cursor';

    /** Records per request. */
    const PORTION = 50;

    /** Records whose caches are loaded in one go while counting, and let go of before the next chunk. */
    const COUNT_CHUNK = 100;

    /** Transient: the Import tab's last count, for the number of records it was made for (shown_count()). */
    const COUNT_CACHE = 'recordtoko_format_fill_count';

    /** How long the Import tab shows a count again without counting anew, in seconds (ten minutes). */
    const COUNT_TTL = 600;

    public static function init(): void {
        add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle_ajax' ) );
    }

    private static function store(): RecordToko_WC_Product_Store {
        return new RecordToko_WC_Product_Store();
    }

    /**
     * The products RecordToko manages — linked to a Discogs listing, not in
     * the trash — by id, ascending. formatFromTitle() leaves out the ones
     * that are not a simple product.
     *
     * @return int[]
     */
    private static function managed_ids(): array {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- only when an admin opens the Import tab or presses the button; ids only, on the plugin's own link key, in id order for the cursor.
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> ''
                 WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' )
                 ORDER BY p.ID ASC",
                '_recordtoko_listing_id',
                'product'
            )
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_map( 'intval', (array) $ids );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private static function cursor(): int {
        return max( 0, (int) get_option( self::CURSOR, 0 ) );
    }

    /** How many of $ids are at or before $cursor. */
    private static function position( array $ids, int $cursor ): int {
        return count( array_filter( $ids, static function ( $id ) use ( $cursor ) { return $id <= $cursor; } ) );
    }

    /**
     * What a press would do, without changing anything: records that can
     * get a format, that have one, whose title does not say it, whose format
     * the shop has no term for; whether the shop has the format attribute at
     * all; and how far a run that was stopped got (position of total).
     *
     * @return array{fill:int,has:int,unknown:int,no_term:int,no_attribute:bool,position:int,total:int}
     */
    public static function count(): array {
        return self::count_of( self::managed_ids() );
    }

    /**
     * count() as the Import tab shows it. Counting reads every record, so
     * the numbers are kept COUNT_TTL seconds (COUNT_CACHE), and opening the
     * tab again does not read them all again. A portion forgets them
     * (run_portion()), and so does a change in how many records there are
     * (an import, a record deleted); how far a stopped run got is read
     * afresh every time. "No format attribute" is not kept: one record
     * tells that, and the tab sees the attribute as soon as it is added.
     *
     * @return array{fill:int,has:int,unknown:int,no_term:int,no_attribute:bool,position:int,total:int}
     */
    private static function shown_count(): array {
        $ids  = self::managed_ids();
        $kept = get_transient( self::COUNT_CACHE );
        if ( is_array( $kept ) && isset( $kept['fill'], $kept['has'], $kept['unknown'], $kept['no_term'], $kept['total'] ) && count( $ids ) === (int) $kept['total'] ) {
            return array(
                'fill'         => (int) $kept['fill'],
                'has'          => (int) $kept['has'],
                'unknown'      => (int) $kept['unknown'],
                'no_term'      => (int) $kept['no_term'],
                'no_attribute' => false,
                'position'     => self::position( $ids, self::cursor() ),
                'total'        => count( $ids ),
            );
        }
        return self::keep( self::count_of( $ids ) );
    }

    /** Keeps $count for the Import tab (shown_count()), unless the shop has no format attribute. */
    private static function keep( array $count ): array {
        if ( ! $count['no_attribute'] ) {
            set_transient( self::COUNT_CACHE, array_intersect_key( $count, array_flip( array( 'fill', 'has', 'unknown', 'no_term', 'total' ) ) ), self::COUNT_TTL );
        }
        return $count;
    }

    /**
     * @param int[] $ids managed_ids()
     * @return array{fill:int,has:int,unknown:int,no_term:int,no_attribute:bool,position:int,total:int}
     */
    private static function count_of( array $ids ): array {
        $count = array(
            'fill'         => 0,
            'has'          => 0,
            'unknown'      => 0,
            'no_term'      => 0,
            'no_attribute' => false,
            'position'     => self::position( $ids, self::cursor() ),
            'total'        => count( $ids ),
        );
        $keys  = array(
            RecordToko_WC_Product_Store::FORMAT_FILL    => 'fill',
            RecordToko_WC_Product_Store::FORMAT_HAS     => 'has',
            RecordToko_WC_Product_Store::FORMAT_UNKNOWN => 'unknown',
            RecordToko_WC_Product_Store::FORMAT_NO_TERM => 'no_term',
        );
        $store = self::store();
        foreach ( array_chunk( $ids, self::COUNT_CHUNK ) as $chunk ) {
            $loaded = self::not_cached( $chunk );
            _prime_post_caches( $chunk, true, true ); // the products, their terms and meta in a few queries
            try {
                foreach ( $chunk as $id ) {
                    $state = $store->formatFromTitle( $id, false );
                    if ( RecordToko_WC_Product_Store::FORMAT_NO_ATTRIBUTE === $state ) {
                        $count['no_attribute'] = true;
                        return $count; // the same for every record: nothing to fill
                    }
                    if ( isset( $keys[ $state ] ) ) {
                        $count[ $keys[ $state ] ]++;
                    }
                }
            } finally {
                self::forget( $loaded );
            }
        }
        return $count;
    }

    /**
     * What of $ids is not in WordPress's object cache yet — the post, its
     * meta, its terms per taxonomy — as group => ids: what a chunk of the
     * count loads. The count lets go of it again before the next chunk
     * (forget()), so a big shop does not hold every record at once, as
     * RecordToko_WC_Product_Store::linkedProducts() does with its meta;
     * what another step of the request had cached already stays.
     *
     * @param int[] $ids
     * @return array<string,int[]>
     */
    private static function not_cached( array $ids ): array {
        $groups = array( 'posts', 'post_meta' );
        foreach ( get_object_taxonomies( 'product' ) as $taxonomy ) {
            $groups[] = $taxonomy . '_relationships';
        }
        $out = array();
        foreach ( $groups as $group ) {
            $out[ $group ] = array_keys( array_filter( wp_cache_get_multiple( $ids, $group ), static function ( $value ) { return false === $value; } ) );
        }
        return $out;
    }

    /** @param array<string,int[]> $loaded what not_cached() found missing */
    private static function forget( array $loaded ): void {
        foreach ( array_filter( $loaded ) as $group => $ids ) {
            wp_cache_delete_multiple( $ids, $group );
        }
    }

    /**
     * One portion: the next $limit records after the cursor get their format
     * where they can. The cursor moves on to the last one; once no record is
     * left it is removed. A record whose save fails is counted and passed.
     * The Import tab's kept count is forgotten: the numbers change.
     *
     * @return array{checked:int,filled:int,failed:int,position:int,total:int,done:bool,no_attribute:bool}
     */
    public static function run_portion( int $limit = self::PORTION ): array {
        delete_transient( self::COUNT_CACHE );
        $ids     = self::managed_ids();
        $cursor  = self::cursor();
        $after   = array_values( array_filter( $ids, static function ( $id ) use ( $cursor ) { return $id > $cursor; } ) );
        $portion = array_slice( $after, 0, max( 1, $limit ) );
        $result  = array(
            'checked'      => 0,
            'filled'       => 0,
            'failed'       => 0,
            'position'     => 0,
            'total'        => count( $ids ),
            'done'         => count( $after ) <= max( 1, $limit ),
            'no_attribute' => false,
        );
        $store = self::store();
        foreach ( $portion as $id ) {
            try {
                $state = $store->formatFromTitle( $id, true );
            } catch ( \Throwable $e ) {
                $state = 'failed';
                $result['failed']++;
            }
            if ( RecordToko_WC_Product_Store::FORMAT_NO_ATTRIBUTE === $state ) {
                $result['no_attribute'] = true;
                $result['done']         = true; // the shop has no format attribute: nothing to fill anywhere
                break;
            }
            $result['checked']++;
            $cursor = $id;
            if ( RecordToko_WC_Product_Store::FORMAT_FILLED === $state ) {
                $result['filled']++;
            }
        }
        if ( $result['done'] ) {
            delete_option( self::CURSOR );
            $result['position'] = $result['no_attribute'] ? 0 : count( $ids );
        } else {
            update_option( self::CURSOR, $cursor, false );
            $result['position'] = self::position( $ids, $cursor );
        }
        return $result;
    }

    /** admin-ajax.php?action=recordtoko_format_fill: one portion, for the button's progress. */
    public static function handle_ajax(): void {
        check_ajax_referer( self::ACTION, 'nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'recordtoko' ) ), 403 );
        }
        $result = self::run_portion();
        if ( $result['done'] ) {
            $result['count']      = self::keep( self::count() ); // the numbers afresh, for the line above the button and the next visit
            $result['count_line'] = self::count_line( $result['count'] );
        }
        wp_send_json_success( $result );
    }

    /**
     * The button without JavaScript: the Import tab's form, one portion per press.
     *
     * @return array<int,array{type:string,message:string}>
     */
    public static function handle_post(): array {
        check_admin_referer( self::ACTION, 'recordtoko_format_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        $result = self::run_portion();
        if ( $result['no_attribute'] ) {
            return array( array( 'type' => 'warning', 'message' => __( 'Nothing filled: your shop has no format attribute.', 'recordtoko' ) ) );
        }
        /* translators: %d: number of records */
        $message = sprintf( _n( 'Format filled for %d record.', 'Format filled for %d records.', $result['filled'], 'recordtoko' ), $result['filled'] );
        if ( $result['failed'] > 0 ) {
            /* translators: %d: number of records */
            $message .= ' ' . sprintf( _n( '%d record could not be saved.', '%d records could not be saved.', $result['failed'], 'recordtoko' ), $result['failed'] );
        }
        if ( $result['done'] ) {
            $message .= ' ' . __( 'All records are checked.', 'recordtoko' );
        } else {
            /* translators: 1: records checked so far, 2: all records */
            $message .= ' ' . sprintf( __( '%1$d of %2$d records checked. Press the button again to go on.', 'recordtoko' ), $result['position'], $result['total'] );
        }
        return array( array( 'type' => 'success', 'message' => $message ) );
    }

    /**
     * "N records can get a format · M already have one · K: the title does
     * not say" (and how many the shop has no term for, when there are any).
     */
    private static function count_line( array $count ): string {
        $parts = array(
            /* translators: %d: number of records */
            sprintf( _n( '%d record can get a format', '%d records can get a format', $count['fill'], 'recordtoko' ), $count['fill'] ),
            /* translators: %d: number of records */
            sprintf( _n( '%d already has one', '%d already have one', $count['has'], 'recordtoko' ), $count['has'] ),
            /* translators: %d: number of records whose title does not name a format */
            sprintf( __( '%d: the title does not say', 'recordtoko' ), $count['unknown'] ),
        );
        if ( $count['no_term'] > 0 ) {
            /* translators: %d: number of records whose format (e.g. 10") has no term in the shop's format attribute */
            $parts[] = sprintf( __( '%d: your shop has no term for their format', 'recordtoko' ), $count['no_term'] );
        }
        return implode( ' · ', $parts );
    }

    /** The section on the Import tab: what the button would do, then the button. */
    public static function render_section(): void {
        $count = self::shown_count();
        ?>
        <h2 id="recordtoko-format"><?php esc_html_e( 'Record format', 'recordtoko' ); ?></h2>
        <p class="description" style="max-width: 640px;"><?php esc_html_e( 'An import gives each record your shop\'s format attribute: LP, 12", 10" or 7". Records imported before RecordToko 0.7.7 can get theirs here, read from the title RecordToko gave them. A format you set yourself is kept. Nothing is sent to Discogs, and price, stock and status stay as they are.', 'recordtoko' ); ?></p>
        <?php
        if ( $count['no_attribute'] ) {
            ?>
            <p><?php esc_html_e( 'Your shop has no product attribute "Format" (or "Formaat"). Add one under Products → Attributes with the terms lp, 7-inch, 10-inch and 12-inch (the slugs), then come back here.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <p id="recordtoko-format-count"><?php echo esc_html( self::count_line( $count ) ); ?></p>
        <?php if ( $count['fill'] <= 0 ) : ?>
            <p><?php esc_html_e( 'Nothing to fill.', 'recordtoko' ); ?></p>
            <?php
            return;
        endif;
        $stopped = $count['position'] > 0;
        if ( $stopped ) :
            ?>
            <p><?php echo esc_html( sprintf( /* translators: 1: records checked, 2: all records */ __( 'A run was stopped after %1$d of %2$d records.', 'recordtoko' ), $count['position'], $count['total'] ) ); ?></p>
        <?php endif; ?>
        <form method="post" id="recordtoko-format-form" class="recordtoko-inline-form" data-position="<?php echo (int) $count['position']; ?>" data-total="<?php echo (int) $count['total']; ?>">
            <?php wp_nonce_field( self::ACTION, 'recordtoko_format_nonce' ); ?>
            <button type="submit" class="button button-primary"><?php echo esc_html( $stopped ? __( 'Continue', 'recordtoko' ) : sprintf( /* translators: %d: number of records */ _n( 'Fill the format of %d record', 'Fill the format of %d records', $count['fill'], 'recordtoko' ), $count['fill'] ) ); ?></button>
        </form>
        <button type="button" id="recordtoko-format-stop" class="button" hidden><?php esc_html_e( 'Stop', 'recordtoko' ); ?></button>
        <div id="recordtoko-format-progress" hidden>
            <div class="recordtoko-progress-bar"><div id="recordtoko-format-bar" class="recordtoko-progress-bar-inner"></div></div>
            <p id="recordtoko-format-text" aria-live="polite"></p>
        </div>
        <?php
    }

    /** The button's script, on the Import tab only (RecordToko_Admin::enqueue_assets()). */
    public static function enqueue(): void {
        $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch, as RecordToko_Admin::render_page() reads it.
        if ( 'import' !== $tab ) {
            return;
        }
        wp_enqueue_script( 'recordtoko-format-fill', plugins_url( 'assets/format-backfill.js', RECORDTOKO_PLUGIN_FILE ), array(), RECORDTOKO_VERSION, true );
        wp_localize_script(
            'recordtoko-format-fill',
            'recordtokoFormatFill',
            array(
                'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
                'action'        => self::ACTION,
                'nonce'         => wp_create_nonce( self::ACTION ),
                /* translators: 1: records checked so far, 2: all records, 3: formats filled in this run */
                'progressTpl'   => __( '%1$d of %2$d records checked · formats filled: %3$d', 'recordtoko' ),
                'stoppingMsg'   => __( 'Stopping after this portion…', 'recordtoko' ),
                'stoppedMsg'    => __( 'Stopped. Press Continue to go on from here.', 'recordtoko' ),
                'continueLabel' => __( 'Continue', 'recordtoko' ),
                /* translators: %d: formats filled in this run */
                'doneTpl'       => __( 'Done. Formats filled: %d.', 'recordtoko' ),
                'noAttribute'   => __( 'Nothing filled: your shop has no format attribute.', 'recordtoko' ),
                'failedMsg'     => __( 'The server did not answer. Press Continue to try again.', 'recordtoko' ),
                'expiredMsg'    => __( 'Your session has expired. Reload the page and press the button again.', 'recordtoko' ),
            )
        );
    }
}
