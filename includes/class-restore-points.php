<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Daily restore points of RecordToko's own footprint in the shop: for every
 * product with a Discogs listing the stock, regular price, status, listing
 * id and pending counter are stored once a day (SNAPSHOT_HOOK, an hour
 * before the reconcile) in the option 'recordtoko_snapshots', keyed on the
 * UTC minute the snapshot was taken, at most MAX_SNAPSHOTS entries.
 *
 * Restoring puts stock, price and status back in the shop and nothing
 * else: no Discogs traffic, and the sync bookkeeping (listing link,
 * pending, last_qty, sales_since) is left alone because it describes the
 * relation with Discogs, not the shop stock.
 *
 * RecordToko_Sync_Tab routes here: handle_actions() runs before any output
 * and returns notices, render_section() prints the block at the bottom of
 * the Sync tab. The CSV download is hooked on admin_init (same reason as
 * the VAT tab: header() must go out before admin-header.php prints).
 */
class RecordToko_Restore_Points {

    const CAP           = 'manage_woocommerce';
    const OPTION        = 'recordtoko_snapshots';
    const MAX_SNAPSHOTS = 14;
    const PRODUCT_CAP   = 5000;
    const CHUNK         = 500;

    public static function init(): void {
        add_action( RecordToko_Sync_Scheduler::SNAPSHOT_HOOK, array( __CLASS__, 'take_snapshot' ) );
        add_action( 'admin_init', array( __CLASS__, 'maybe_stream_csv' ) );
    }

    /* ------------------------------------------------------------------ */
    /* Snapshot                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Stores a restore point of every product that carries a listing id and
     * prunes the option to the newest MAX_SNAPSHOTS entries. Returns the key
     * of the new snapshot, or null when WooCommerce is not available.
     */
    public static function take_snapshot(): ?string {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return null;
        }
        self::raise_limits();

        $records = array();
        $linked  = 0;
        $ids     = self::product_ids( $linked );
        foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
            _prime_post_caches( $chunk, true, true );
            foreach ( $chunk as $id ) {
                $product = wc_get_product( $id );
                if ( ! $product ) {
                    continue;
                }
                $records[ $id ] = array(
                    'stock'      => (int) $product->get_stock_quantity(),
                    'price'      => (string) $product->get_regular_price(),
                    'status'     => (string) $product->get_status(),
                    'listing_id' => (string) $product->get_meta( '_recordtoko_listing_id' ),
                    'pending'    => (int) $product->get_meta( '_recordtoko_pending' ),
                );
            }
        }

        $key = gmdate( 'Y-m-d H:i' );

        $snapshots         = self::snapshots();
        $snapshots[ $key ] = $records;
        ksort( $snapshots, SORT_STRING );
        while ( count( $snapshots ) > self::MAX_SNAPSHOTS ) {
            array_shift( $snapshots );
        }
        $saved = update_option( self::OPTION, $snapshots, false );
        if ( ! $saved ) {
            // false is also WordPress' answer for "unchanged" (the same restore point twice in a minute).
            $stored = get_option( self::OPTION, array() );
            $saved  = is_array( $stored ) && isset( $stored[ $key ] ) && $stored[ $key ] === $records;
        }

        $c     = recordtoko_container();
        $state = $c['sync_state'];
        if ( ! $saved ) {
            // All restore points live in one option; a big shop can pass the size the
            // database takes in one write (MySQL max_allowed_packet). Never say "saved" then.
            $state->set( 'snapshot_failed', '1' );
            $c['logger']->log( '-', 'sync-error', sprintf(
                'restore point could not be saved: the database did not take it (%d records; in a very large shop the restore points can pass the size the database accepts in one write) — the earlier restore points are kept',
                count( $records )
            ) );
            return null;
        }
        $state->set( 'snapshot_failed', '0' );

        // A restore point holds the PRODUCT_CAP linked records with the lowest product ids (0.7.6: said so).
        $capped = $linked > count( $ids );
        $state->set( 'snapshot_capped', $capped ? (string) $linked : '0' );
        $c['logger']->log( '-', 'snapshot', $capped
            ? sprintf(
                'restore point saved: %d of %d linked records — a restore point holds the %s linked records with the lowest product ids; a restore leaves the others as they are',
                count( $records ), $linked, number_format( self::PRODUCT_CAP )
            )
            : sprintf( 'restore point saved: %d records', count( $records ) ) );

        return $key;
    }

    /**
     * Ids of every product with a non-empty _recordtoko_listing_id, capped
     * at PRODUCT_CAP. 'any' deliberately leaves trashed products out.
     *
     * @param int $linked set to how many linked products there are in all
     * @return int[]
     */
    private static function product_ids( int &$linked = 0 ): array {
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'any',
                'posts_per_page' => self::PRODUCT_CAP,
                'orderby'        => 'ID',
                'order'          => 'ASC',
                'fields'         => 'ids',
                'no_found_rows'  => false, // found_posts: how many there are past the cap
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- background/admin-only job; selecting on the plugin's own meta is the point.
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'compare' => 'EXISTS',
                    ),
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'value'   => '',
                        'compare' => '!=',
                    ),
                ),
            )
        );

        $ids    = array_map( 'intval', $query->posts );
        $linked = max( count( $ids ), (int) $query->found_posts );
        return $ids;
    }

    /**
     * The stored snapshots, oldest first.
     *
     * @return array<string,array<int,array{stock:int,price:string,status:string,listing_id:string,pending:int}>>
     */
    private static function snapshots(): array {
        $stored = get_option( self::OPTION, array() );
        if ( ! is_array( $stored ) ) {
            return array();
        }
        $stored = array_filter( $stored, 'is_array' );
        ksort( $stored, SORT_STRING );
        return $stored;
    }

    /**
     * A snapshot walks (and a restore saves) up to PRODUCT_CAP products in
     * one request; give it the room WooCommerce's own exporters take.
     */
    private static function raise_limits(): void {
        if ( function_exists( 'wc_set_time_limit' ) ) {
            wc_set_time_limit( 0 );
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }
    }

    /* ------------------------------------------------------------------ */
    /* POST handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Handles the restore-point forms. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string}>
     */
    public static function handle_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- isset() checks below only route to the matching handler; each handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_snapshot_now_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_snapshot_now() );
        }
        if ( isset( $_POST['recordtoko_restore_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_restore() );
        }
        if ( isset( $_POST['recordtoko_snapshot_csv_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_csv_fallback() );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $notices;
    }

    private static function handle_snapshot_now(): array {
        check_admin_referer( 'recordtoko_snapshot_now', 'recordtoko_snapshot_now_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $key = self::take_snapshot();
        if ( null === $key && ! function_exists( 'wc_get_product' ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'WooCommerce is not available — no restore point was taken.', 'recordtoko' ) ) );
        }
        if ( null === $key ) {
            return array( array( 'type' => 'error', 'message' => __( 'The restore point could not be saved. The log below says why; the earlier restore points are kept.', 'recordtoko' ) ) );
        }

        $snapshots = self::snapshots();
        $count     = isset( $snapshots[ $key ] ) ? count( $snapshots[ $key ] ) : 0;

        return array(
            array(
                'type'    => 'success',
                'message' => sprintf(
                    /* translators: 1: number of records in the restore point, 2: date and time it was taken */
                    __( 'Restore point taken: %1$d records as of %2$s.', 'recordtoko' ),
                    (int) $count,
                    self::format_key( $key )
                ),
            ),
        );
    }

    /**
     * Puts stock, price and status of every product in the chosen snapshot
     * back. Products that no longer exist are skipped; the listing link and
     * the sync bookkeeping are never touched. A product the seller moved to
     * the trash since stays there: the order check and the reconcile skip
     * trashed products, so its listing may have sold on Discogs meanwhile,
     * and publishing it again would put it back on sale with its old stock.
     */
    private static function handle_restore(): array {
        $key = self::posted_key();
        check_admin_referer( 'recordtoko_restore_snapshot_' . $key, 'recordtoko_restore_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $snapshots = self::snapshots();
        if ( '' === $key || ! isset( $snapshots[ $key ] ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'That restore point no longer exists.', 'recordtoko' ) ) );
        }
        if ( ! function_exists( 'wc_get_product' ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'WooCommerce is not available — nothing was restored.', 'recordtoko' ) ) );
        }

        $records  = $snapshots[ $key ];
        $logger   = recordtoko_container()['logger'];
        $stati    = array_keys( get_post_stati() );
        $restored = 0;
        $same     = 0;
        $missing  = 0;
        $trashed  = 0;
        self::raise_limits();

        foreach ( array_chunk( array_keys( $records ), self::CHUNK ) as $chunk ) {
            _prime_post_caches( $chunk, true, true );
            foreach ( $chunk as $id ) {
                $product = wc_get_product( (int) $id );
                if ( ! $product ) {
                    $missing++;
                    continue;
                }
                if ( 'trash' === $product->get_status() ) {
                    $trashed++;
                    $sku = (string) $product->get_sku();
                    $logger->log( '' !== $sku ? $sku : '-', 'restore', sprintf( 'not restored from snapshot %s: the record is in the trash', $key ) );
                    continue;
                }
                $record  = $records[ $id ];
                $changes = array();

                // A record whose Discogs link changed since the snapshot (sold and archived,
                // or relisted) keeps its stock: its old copies are gone, and nothing would
                // ever correct a restored count for a link that no longer exists.
                $linked_now  = (string) $product->get_meta( '_recordtoko_listing_id' );
                $link_moved  = (string) ( $record['listing_id'] ?? '' ) !== $linked_now;
                $stock = (int) ( $record['stock'] ?? 0 );
                $now   = (int) $product->get_stock_quantity();
                if ( '' !== $linked_now && ! $link_moved && $stock > $now ) {
                    // A restore never raises a linked record: copies may have sold since (in the
                    // shop, at home, on Discogs), and the plugin may already have taken the listing
                    // offline for it. More copies come back through a hand edit (booked and pushed)
                    // or through the reconcile, when Discogs holds more.
                    $changes[] = sprintf( 'stock held at %d instead of %d (a restore never raises a linked record — raise it by hand if copies came back)', $now, $stock );
                    $stock     = $now;
                }
                if ( $link_moved && $now !== $stock ) {
                    $changes[] = sprintf( 'stock kept at %d (the Discogs link changed since this restore point)', $now );
                } elseif ( $product->get_manage_stock() && $now !== $stock ) {
                    $changes[] = sprintf( 'stock %d→%d', (int) $product->get_stock_quantity(), $stock );
                    $product->set_stock_quantity( $stock );
                    $product->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
                    // The plugin put this stock here, so the next reconcile
                    // must not read it as a manual change. Only on a real
                    // change: otherwise an open manual difference would be lost.
                    $product->update_meta_data( '_recordtoko_last_shop_stock', (string) $stock );
                }

                $price = (string) ( $record['price'] ?? '' );
                if ( self::price_differs( (string) $product->get_regular_price(), $price ) ) {
                    $changes[] = sprintf( 'price %s→%s', self::price_label( (string) $product->get_regular_price() ), self::price_label( $price ) );
                    $product->set_regular_price( $price );
                }

                $status = (string) ( $record['status'] ?? '' );
                if ( '' !== $status && in_array( $status, $stati, true ) && $product->get_status() !== $status ) {
                    $changes[] = sprintf( 'status %s→%s', (string) $product->get_status(), $status );
                    $product->set_status( $status );
                }

                if ( empty( $changes ) ) {
                    $same++;
                    continue;
                }

                RecordToko_Order_Listener::$suppress = true;
                try {
                    $product->save();
                } finally {
                    RecordToko_Order_Listener::$suppress = false;
                }
                $restored++;

                $sku = (string) $product->get_sku();
                $logger->log( '' !== $sku ? $sku : '-', 'restore', sprintf( 'restored from snapshot %s: %s', $key, implode( ', ', $changes ) ) );
            }
        }

        $logger->log( '-', 'restore', sprintf( 'restore from snapshot %s: %d restored, %d unchanged, %d missing, %d in the trash', $key, $restored, $same, $missing, $trashed ) );

        $message = sprintf(
            /* translators: 1: number of records changed, 2: date and time of the restore point, 3: number of records that already matched */
            __( 'Restored %1$d records from %2$s (%3$d unchanged).', 'recordtoko' ),
            $restored,
            self::format_key( $key ),
            $same
        );
        if ( $missing > 0 ) {
            $message .= ' ' . sprintf(
                /* translators: %d: number of records in the restore point that no longer exist in the shop */
                _n( '%d record no longer exists and was skipped.', '%d records no longer exist and were skipped.', $missing, 'recordtoko' ),
                $missing
            );
        }
        if ( $trashed > 0 ) {
            $message .= ' ' . sprintf(
                /* translators: %d: number of records in the restore point that are in the trash now */
                _n( '%d record is in the trash and was left there.', '%d records are in the trash and were left there.', $trashed, 'recordtoko' ),
                $trashed
            );
        }

        return array(
            array(
                'type'      => 'success',
                'message'   => $message,
                'prominent' => true,
            ),
        );
    }

    /**
     * Fallback branch for the CSV download: the real download is streamed
     * from admin_init by maybe_stream_csv() (which exits), so reaching this
     * method means it could not start.
     */
    private static function handle_csv_fallback(): array {
        $key = self::posted_key();
        check_admin_referer( 'recordtoko_snapshot_csv_' . $key, 'recordtoko_snapshot_csv_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $snapshots = self::snapshots();
        if ( '' === $key || ! isset( $snapshots[ $key ] ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'That restore point no longer exists.', 'recordtoko' ) ) );
        }

        return array( array( 'type' => 'error', 'message' => __( 'The CSV download could not start. Reload the page and try again.', 'recordtoko' ) ) );
    }

    /**
     * Streams one restore point as a CSV download and exits. Hooked on
     * admin_init so the headers go out before admin-header.php prints; on
     * any failure it returns and the tab router shows the error notice.
     */
    public static function maybe_stream_csv(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the isset() only routes to this handler; check_admin_referer() below verifies the nonce before anything else happens.
        if ( ! isset( $_POST['recordtoko_snapshot_csv_nonce'] ) ) {
            return;
        }
        $key = self::posted_key();
        check_admin_referer( 'recordtoko_snapshot_csv_' . $key, 'recordtoko_snapshot_csv_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $snapshots = self::snapshots();
        if ( '' === $key || ! isset( $snapshots[ $key ] ) || headers_sent() || ! function_exists( 'wc_get_product' ) ) {
            return;
        }
        $records = $snapshots[ $key ];

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="recordtoko-restore-point-' . str_replace( array( ' ', ':' ), array( '-', '' ), $key ) . '.csv"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a CSV download to php://output.
        $out = fopen( 'php://output', 'w' );
        fputcsv( $out, array( 'product_id', 'sku', 'name', 'stock', 'price', 'status', 'listing_id', 'pending' ), ',', '"', '' );

        foreach ( array_chunk( array_keys( $records ), self::CHUNK ) as $chunk ) {
            _prime_post_caches( $chunk, true, true );
            foreach ( $chunk as $id ) {
                $record  = $records[ $id ];
                $product = wc_get_product( (int) $id );
                fputcsv(
                    $out,
                    array(
                        (int) $id,
                        self::csv_guard( $product ? (string) $product->get_sku() : '' ),
                        self::csv_guard( $product ? (string) $product->get_name() : '' ),
                        (int) ( $record['stock'] ?? 0 ),
                        self::csv_guard( (string) ( $record['price'] ?? '' ) ),
                        self::csv_guard( (string) ( $record['status'] ?? '' ) ),
                        self::csv_guard( (string) ( $record['listing_id'] ?? '' ) ),
                        (int) ( $record['pending'] ?? 0 ),
                    ),
                    ',',
                    '"',
                    ''
                );
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $out );
        exit;
    }

    /** The posted snapshot key, or '' when absent or not shaped like one. */
    private static function posted_key(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller verifies the (key-bound) nonce via check_admin_referer() right after reading the key.
        $key = isset( $_POST['recordtoko_snapshot_key'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_snapshot_key'] ) ) : '';
        return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $key ) ? $key : '';
    }

    /**
     * Neutralises spreadsheet formula injection: a field starting with
     * '=', '+', '-' or '@' is prefixed with a single quote, unless it is a
     * plain number.
     */
    private static function csv_guard( string $value ): string {
        if ( '' === $value || is_numeric( $value ) ) {
            return $value;
        }
        if ( in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
            return "'" . $value;
        }
        return $value;
    }

    /** True when two stored regular prices differ (numerically when both are numbers). */
    private static function price_differs( string $current, string $wanted ): bool {
        if ( is_numeric( $current ) && is_numeric( $wanted ) ) {
            return abs( (float) $current - (float) $wanted ) >= 0.005;
        }
        return $current !== $wanted;
    }

    private static function price_label( string $price ): string {
        return '' === $price ? '(none)' : $price;
    }

    /** A snapshot key (UTC minute) as a date/time in the site timezone. */
    private static function format_key( string $key ): string {
        return get_date_from_gmt( $key . ':00', get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public static function render_section(): void {
        $snapshots = self::snapshots();
        krsort( $snapshots, SORT_STRING );
        ?>
        <hr />
        <h2><?php esc_html_e( 'Restore points', 'recordtoko' ); ?></h2>
        <p class="description"><?php esc_html_e( 'A daily snapshot of stock, price and status of every RecordToko record (kept 14 days). Restoring puts stock, price and status back — it never touches Discogs.', 'recordtoko' ); ?></p>
        <form method="post" class="recordtoko-inline-form">
            <?php wp_nonce_field( 'recordtoko_snapshot_now', 'recordtoko_snapshot_now_nonce' ); ?>
            <?php submit_button( __( 'Take snapshot now', 'recordtoko' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
        if ( empty( $snapshots ) ) {
            ?>
            <p><?php esc_html_e( 'No restore points yet — the first one is taken automatically tonight.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <table class="widefat striped" style="max-width: 640px; margin-top: 10px;">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Taken', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Records', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Actions', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $snapshots as $key => $records ) : ?>
                    <?php
                    $key     = (string) $key;
                    $count   = is_array( $records ) ? count( $records ) : 0;
                    $label   = self::format_key( $key );
                    $confirm = sprintf(
                        /* translators: 1: number of records in the restore point, 2: date and time it was taken */
                        __( 'Put stock, price and status of %1$d records back to the state of %2$s? Discogs is not touched.', 'recordtoko' ),
                        $count,
                        $label
                    );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $label ); ?></td>
                        <td><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
                        <td>
                            <form method="post" class="recordtoko-inline-form">
                                <?php wp_nonce_field( 'recordtoko_restore_snapshot_' . $key, 'recordtoko_restore_nonce' ); ?>
                                <input type="hidden" name="recordtoko_snapshot_key" value="<?php echo esc_attr( $key ); ?>" />
                                <button type="submit" class="button button-secondary" onclick="return confirm('<?php echo esc_js( $confirm ); ?>');"><?php esc_html_e( 'Restore', 'recordtoko' ); ?></button>
                            </form>
                            <form method="post" class="recordtoko-inline-form">
                                <?php wp_nonce_field( 'recordtoko_snapshot_csv_' . $key, 'recordtoko_snapshot_csv_nonce' ); ?>
                                <input type="hidden" name="recordtoko_snapshot_key" value="<?php echo esc_attr( $key ); ?>" />
                                <?php submit_button( __( 'Download CSV', 'recordtoko' ), 'secondary', 'submit', false ); ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
