<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Sync tab under WooCommerce → Discogs Sync: practice-mode banner, status
 * overview, sync settings, manual run-now buttons, conflicts and recent
 * activity from the recordtoko_log table.
 *
 * The tab router in RecordToko_Admin calls handle_actions() (POST
 * processing, returns notices) and render() (output). Every POST path is
 * guarded by its own nonce plus current_user_can( 'manage_woocommerce' ).
 */
class RecordToko_Sync_Tab {

    const CAP = 'manage_woocommerce';

    /** Whitelisted poll intervals in minutes. */
    const INTERVALS = array( 5, 10, 15, 30, 60 );

    /** Log actions shown in the recent-activity table. */
    const ACTIVITY_ACTIONS = array(
        'discogs-order',
        'discogs-sale',
        'discogs-order-cancelled',
        'sync-skip',
        'sync-error',
        'sync-conflict',
        'reconcile',
        'reconcile-fix',
        'reconcile-attention',
        'end-listing',
        'relist',
        'price-push',
        'delete-listing',
    );

    /* ------------------------------------------------------------------ */
    /* POST handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Handles all Sync-tab form submissions. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string}>
     */
    public static function handle_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- isset() checks below only route to the matching handler; each handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_sync_settings_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_settings_save() );
        }
        if ( isset( $_POST['recordtoko_run_poll_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_run_now( RecordToko_Sync_Scheduler::POLL_HOOK, 'recordtoko_run_poll', 'recordtoko_run_poll_nonce', __( 'Order check queued — refresh in a moment to see the log.', 'recordtoko' ) ) );
        }
        if ( isset( $_POST['recordtoko_run_reconcile_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_run_now( RecordToko_Sync_Scheduler::RECONCILE_HOOK, 'recordtoko_run_reconcile', 'recordtoko_run_reconcile_nonce', __( 'Full reconcile queued — refresh in a moment to see the log.', 'recordtoko' ) ) );
        }

        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return $notices;
    }

    /**
     * Saves the sync settings and (re)schedules the recurring jobs.
     *
     * @return array<int,array{type:string,message:string}>
     */
    private static function handle_settings_save(): array {
        check_admin_referer( 'recordtoko_save_sync_settings', 'recordtoko_sync_settings_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $interval = isset( $_POST['recordtoko_interval'] ) ? (int) $_POST['recordtoko_interval'] : 5;
        if ( ! in_array( $interval, self::INTERVALS, true ) ) {
            $interval = 5;
        }

        $settings = array(
            'practice'     => isset( $_POST['recordtoko_practice'] ) ? '1' : '0',
            'enabled_pull' => isset( $_POST['recordtoko_enabled_pull'] ) ? '1' : '0',
            'enabled_push' => isset( $_POST['recordtoko_enabled_push'] ) ? '1' : '0',
            'price_push'   => isset( $_POST['recordtoko_price_push'] ) ? '1' : '0',
            'delete_mode'  => isset( $_POST['recordtoko_delete_mode'] ) ? '1' : '0',
            'interval'     => $interval,
        );
        update_option( 'recordtoko_sync_settings', $settings, false );

        RecordToko_Sync_Scheduler::ensure_scheduled();

        return array(
            array(
                'type'    => 'success',
                'message' => __( 'Sync settings saved.', 'recordtoko' ),
            ),
        );
    }

    /**
     * Queues an async run of the given hook via Action Scheduler.
     *
     * @param string $hook         Action Scheduler hook to enqueue.
     * @param string $nonce_action Nonce action name.
     * @param string $nonce_field  Nonce field name.
     * @param string $success      Success notice text.
     * @return array<int,array{type:string,message:string}>
     */
    private static function handle_run_now( string $hook, string $nonce_action, string $nonce_field, string $success ): array {
        check_admin_referer( $nonce_action, $nonce_field );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return array(
                array(
                    'type'    => 'error',
                    'message' => __( "WooCommerce's background scheduler is unavailable.", 'recordtoko' ),
                ),
            );
        }

        as_enqueue_async_action( $hook, array(), RecordToko_Sync_Scheduler::GROUP );

        return array(
            array(
                'type'    => 'success',
                'message' => $success,
            ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public static function render(): void {
        $settings = RecordToko_Sync_Scheduler::sync_settings();

        self::render_practice_banner( $settings );
        self::render_requirement_checks();
        self::render_status_block();
        self::render_settings_form( $settings );
        self::render_run_now_forms();
        self::render_conflicts_block();
        self::render_activity_block();
    }

    /** Prominent yellow banner while practice mode is on; subtle green line when live. */
    private static function render_practice_banner( array $settings ): void {
        if ( '1' === $settings['practice'] ) {
            ?>
            <div class="notice notice-warning" style="border-left-width: 6px; border-left-color: #dba617; background: #fcf9e8; padding: 12px 16px;">
                <p style="font-size: 14px; margin: 0;">
                    <strong><?php esc_html_e( 'Practice mode is ON.', 'recordtoko' ); ?></strong>
                    <?php esc_html_e( 'RecordToko watches and logs everything but changes nothing — not on Discogs and not in your stock. Review the activity below, then switch practice mode off when you trust what you see.', 'recordtoko' ); ?>
                </p>
            </div>
            <?php
            return;
        }
        ?>
        <p style="color: #008a20; font-weight: 600;"><?php esc_html_e( 'Live sync is active.', 'recordtoko' ); ?></p>
        <?php
    }

    /** Warns when the token or Action Scheduler is missing. */
    private static function render_requirement_checks(): void {
        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            $settings_url = add_query_arg(
                array(
                    'page' => RecordToko_Admin::MENU_SLUG,
                    'tab'  => 'settings',
                ),
                admin_url( 'admin.php' )
            );
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'Sync needs a Discogs access token to talk to Discogs.', 'recordtoko' ),
                esc_url( $settings_url ),
                esc_html__( 'Add one on the Settings tab.', 'recordtoko' )
            );
        }
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__( "WooCommerce's background scheduler is unavailable.", 'recordtoko' )
            );
        }
    }

    /** Small status table: user, next runs, cursors. */
    private static function render_status_block(): void {
        $state    = recordtoko_container()['sync_state'];
        $username = (string) $state->get( 'username' );

        $next_poll      = false;
        $next_reconcile = false;
        if ( function_exists( 'as_next_scheduled_action' ) ) {
            $next_poll      = as_next_scheduled_action( RecordToko_Sync_Scheduler::POLL_HOOK, array(), RecordToko_Sync_Scheduler::GROUP );
            $next_reconcile = as_next_scheduled_action( RecordToko_Sync_Scheduler::RECONCILE_HOOK, array(), RecordToko_Sync_Scheduler::GROUP );
        }

        $rows = array(
            array( __( 'Discogs user', 'recordtoko' ), '' !== $username ? $username : '—' ),
            array( __( 'Next order check', 'recordtoko' ), self::format_next_run( $next_poll ) ),
            array( __( 'Next reconcile', 'recordtoko' ), self::format_next_run( $next_reconcile ) ),
            array( __( 'Last processed order', 'recordtoko' ), self::format_state_date( $state->get( 'orders_cursor' ), __( 'no orders processed yet', 'recordtoko' ) ) ),
            array( __( 'Last reconcile', 'recordtoko' ), self::format_state_date( $state->get( 'last_reconcile' ), '—' ) ),
        );
        ?>
        <h2><?php esc_html_e( 'Status', 'recordtoko' ); ?></h2>
        <table class="widefat striped" style="max-width: 640px;">
            <tbody>
                <?php foreach ( $rows as $row ) : ?>
                <tr>
                    <th scope="row" style="width: 40%;"><?php echo esc_html( $row[0] ); ?></th>
                    <td><?php echo esc_html( $row[1] ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Formats an as_next_scheduled_action() result for display.
     *
     * @param int|bool $next Timestamp, true (running now) or false (not scheduled).
     */
    private static function format_next_run( $next ): string {
        if ( true === $next ) {
            return __( 'running now', 'recordtoko' );
        }
        if ( ! is_numeric( $next ) || (int) $next <= 0 ) {
            return __( 'not scheduled', 'recordtoko' );
        }
        return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next );
    }

    /**
     * Formats a sync-state date string (ISO 8601 with offset) in the site
     * timezone; falls back to the raw value or the given fallback.
     *
     * @param string|null $value    Stored state value.
     * @param string      $fallback Text when the value is empty.
     */
    private static function format_state_date( ?string $value, string $fallback ): string {
        if ( null === $value || '' === $value ) {
            return $fallback;
        }
        $ts = strtotime( $value );
        if ( false === $ts ) {
            return $value;
        }
        return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
    }

    /** The sync settings form (form-table). */
    private static function render_settings_form( array $settings ): void {
        ?>
        <h2><?php esc_html_e( 'Sync settings', 'recordtoko' ); ?></h2>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_save_sync_settings', 'recordtoko_sync_settings_nonce' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Practice mode', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_practice">
                            <input type="checkbox" id="recordtoko_practice" name="recordtoko_practice" value="1" <?php checked( '1', $settings['practice'] ); ?> />
                            <?php esc_html_e( 'Watch and log only — change nothing', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'While practice mode is on, RecordToko logs what it would do but writes nothing — not on Discogs and not in your stock. Recommended for the first days after setup.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Discogs → shop', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_enabled_pull">
                            <input type="checkbox" id="recordtoko_enabled_pull" name="recordtoko_enabled_pull" value="1" <?php checked( '1', $settings['enabled_pull'] ); ?> />
                            <?php esc_html_e( 'Follow Discogs sales in the shop', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'A sale on Discogs sets the shop stock to 0 within minutes; a daily check repairs any drift.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Shop → Discogs', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_enabled_push">
                            <input type="checkbox" id="recordtoko_enabled_push" name="recordtoko_enabled_push" value="1" <?php checked( '1', $settings['enabled_push'] ); ?> />
                            <?php esc_html_e( 'Follow shop sales on Discogs', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'A paid shop order takes the record offline on Discogs (listing becomes Draft — reversible).', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Price changes', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_price_push">
                            <input type="checkbox" id="recordtoko_price_push" name="recordtoko_price_push" value="1" <?php checked( '1', $settings['price_push'] ); ?> />
                            <?php esc_html_e( 'Also push shop price changes to Discogs', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Off by default. Normally your price rules lead: Discogs is the source and the shop price is derived from it. Only enable this if you deliberately edit prices in the shop and want Discogs to follow.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Sold-out handling', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_delete_mode">
                            <input type="checkbox" id="recordtoko_delete_mode" name="recordtoko_delete_mode" value="1" <?php checked( '1', $settings['delete_mode'] ); ?> />
                            <?php esc_html_e( 'Delete the Discogs listing instead of setting it to Draft', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Warning: deleting a listing is permanent — cannot be undone. Leave this off to keep the reversible Draft behaviour.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_interval"><?php esc_html_e( 'Check interval', 'recordtoko' ); ?></label></th>
                    <td>
                        <select id="recordtoko_interval" name="recordtoko_interval">
                            <?php foreach ( self::INTERVALS as $minutes ) : ?>
                                <option value="<?php echo (int) $minutes; ?>" <?php selected( (int) $settings['interval'], $minutes ); ?>>
                                    <?php
                                    printf(
                                        /* translators: %d: number of minutes between order checks */
                                        esc_html__( '%d minutes', 'recordtoko' ),
                                        (int) $minutes
                                    );
                                    ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'How often RecordToko checks Discogs for new orders.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Save sync settings', 'recordtoko' ) ); ?>
        </form>
        <?php
    }

    /** The two manual run-now buttons, each in its own form with its own nonce. */
    private static function render_run_now_forms(): void {
        ?>
        <h2><?php esc_html_e( 'Run manually', 'recordtoko' ); ?></h2>
        <form method="post" class="recordtoko-inline-form">
            <?php wp_nonce_field( 'recordtoko_run_poll', 'recordtoko_run_poll_nonce' ); ?>
            <?php submit_button( __( 'Run order check now', 'recordtoko' ), 'secondary', 'submit', false ); ?>
        </form>
        <form method="post" class="recordtoko-inline-form">
            <?php wp_nonce_field( 'recordtoko_run_reconcile', 'recordtoko_run_reconcile_nonce' ); ?>
            <?php submit_button( __( 'Run full reconcile now', 'recordtoko' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
    }

    /** Last 10 sync-conflict log rows, or a reassuring green line. */
    private static function render_conflicts_block(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'recordtoko_log';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table built from $wpdb->prefix; live log data must not be cached; values go through $wpdb->prepare().
        $conflicts = $wpdb->get_results(
            $wpdb->prepare( "SELECT time, sku, detail FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 10", 'sync-conflict' ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        ?>
        <h2><?php esc_html_e( 'Conflicts', 'recordtoko' ); ?></h2>
        <?php
        if ( empty( $conflicts ) ) {
            ?>
            <p style="color: #008a20;"><?php esc_html_e( 'No conflicts — good.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <div style="border: 2px solid #d63638; border-radius: 4px; background: #fcf0f1; padding: 8px 16px; max-width: 800px;">
            <ul style="margin: 8px 0;">
                <?php foreach ( $conflicts as $row ) : ?>
                    <li>
                        <?php echo esc_html( (string) $row['time'] ); ?> —
                        <strong><?php echo esc_html( (string) $row['sku'] ); ?></strong>:
                        <?php echo esc_html( (string) $row['detail'] ); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /** Last 25 sync-related log rows (including practice-mode variants). */
    private static function render_activity_block(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'recordtoko_log';

        $placeholders = implode( ',', array_fill( 0, count( self::ACTIVITY_ACTIONS ), '%s' ) );
        $params       = self::ACTIVITY_ACTIONS;
        $params[]     = '%' . $wpdb->esc_like( ' (practice mode)' );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table built from $wpdb->prefix; the IN() list is a fixed-length series of %s placeholders; live log data must not be cached; all values go through $wpdb->prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT time, sku, action, detail FROM {$table} WHERE action IN ({$placeholders}) OR action LIKE %s ORDER BY id DESC LIMIT 25",
                $params
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        ?>
        <h2><?php esc_html_e( 'Recent sync activity', 'recordtoko' ); ?></h2>
        <?php
        if ( empty( $rows ) ) {
            ?>
            <p><?php esc_html_e( 'No sync activity yet.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Time', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'SKU', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Action', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Detail', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $rows as $row ) : ?>
                <tr>
                    <td><?php echo esc_html( (string) $row['time'] ); ?></td>
                    <td><?php echo esc_html( (string) $row['sku'] ); ?></td>
                    <td><?php echo esc_html( (string) $row['action'] ); ?></td>
                    <td><?php echo esc_html( (string) $row['detail'] ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
