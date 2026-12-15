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
        'quantity-push',
        'shop-stock-change',
        'reconcile-init',
        'listing-detached',
        'listing-relinked',
        'listing-followed',
        'listing-gone',
        'reconcile-publish',
        'listing-review-over',
        'import-hold',
        'sync-attention',
        'snapshot',
        'restore',
        'auto-import',
        'migration-fix',
        'migration-review',
        'notes-update',
        'notes-attention',
        'site-address',
        'price-update',
        'fair-scan-sale',
        'fair-scan-check',
    );

    /** Maximum number of products shown in the "Unreflected shop sales" table. */
    const UNREFLECTED_CAP = 50;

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
        $notices = array_merge( $notices, RecordToko_Restore_Points::handle_actions() );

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
        if ( isset( $_POST['recordtoko_link_back_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_link_back() );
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

        $before   = RecordToko_Sync_Scheduler::sync_settings();
        $settings = array(
            'practice'      => isset( $_POST['recordtoko_practice'] ) ? '1' : '0',
            'practice_pull' => isset( $_POST['recordtoko_practice_pull'] ) ? '1' : '0',
            'enabled_pull'  => isset( $_POST['recordtoko_enabled_pull'] ) ? '1' : '0',
            'enabled_push'  => isset( $_POST['recordtoko_enabled_push'] ) ? '1' : '0',
            'price_push'    => isset( $_POST['recordtoko_price_push'] ) ? '1' : '0',
            'price_follow'  => isset( $_POST['recordtoko_price_follow'] ) ? '1' : '0',
            'delete_mode'   => isset( $_POST['recordtoko_delete_mode'] ) ? '1' : '0',
            'offline_sold_out' => isset( $_POST['recordtoko_offline_sold_out'] ) ? '1' : '0',
            'auto_import'   => isset( $_POST['recordtoko_auto_import'] ) ? '1' : '0',
            'interval'      => $interval,
        );
        update_option( 'recordtoko_sync_settings', $settings, false );

        RecordToko_Sync_Scheduler::ensure_scheduled();
        RecordToko_Sync_Scheduler::settings_saved( $before, $settings );

        return array(
            array(
                'type'    => 'success',
                'message' => __( 'Sync settings saved.', 'recordtoko' ),
            ),
        );
    }

    /**
     * "Link back" (0.7.6): the seller links a sold listing that is back for
     * sale on Discogs to the record it belongs to, where the reconcile could
     * not tell (see ReconcileRunner::linkBack(), which checks the rest and
     * asks Discogs). The listener is muted: linking pushes nothing.
     *
     * @return array<int,array{type:string,message:string}>
     */
    private static function handle_link_back(): array {
        check_admin_referer( 'recordtoko_link_back', 'recordtoko_link_back_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        $product_id = isset( $_POST['recordtoko_product'] ) ? absint( wp_unslash( $_POST['recordtoko_product'] ) ) : 0;
        $listing_id = isset( $_POST['recordtoko_listing'] ) ? absint( wp_unslash( $_POST['recordtoko_listing'] ) ) : 0;
        if ( $product_id <= 0 || $listing_id <= 0 ) {
            return array( array( 'type' => 'error', 'message' => __( 'Nothing linked: the record or the listing is missing from the request.', 'recordtoko' ) ) );
        }
        RecordToko_Order_Listener::$suppress = true;
        try {
            $result = recordtoko_container()['reconciler']->linkBack( $product_id, $listing_id );
        } catch ( \Throwable $e ) {
            /* translators: %s: error message */
            return array( array( 'type' => 'error', 'message' => sprintf( __( 'Nothing linked: %s', 'recordtoko' ), $e->getMessage() ) ) );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
        switch ( (string) ( $result['outcome'] ?? '' ) ) {
            case 'linked':
                /* translators: 1: Discogs listing number, 2: copies for sale on Discogs, 3: shop stock */
                $message = sprintf( __( 'Listing %1$d is linked to the record again — Discogs %2$d, shop stock %3$d.', 'recordtoko' ), $listing_id, (int) $result['qty'], (int) $result['stock'] );
                $open    = (int) ( $result['pending'] ?? 0 );
                if ( $open > 0 ) {
                    /* translators: %d: number of copies */
                    $message .= ' ' . sprintf( _n( '%d copy is still for sale on Discogs that the shop no longer holds: see Unreflected shop sales.', '%d copies are still for sale on Discogs that the shop no longer holds: see Unreflected shop sales.', $open, 'recordtoko' ), $open );
                }
                return array( array( 'type' => 'success', 'message' => $message ) );
            case 'linked-now':
                $message = __( 'Nothing linked: the record or the listing is linked already.', 'recordtoko' );
                break;
            case 'unmanaged':
                $message = __( 'Nothing linked: the record does not manage its stock in WooCommerce. Turn on stock management for it first.', 'recordtoko' );
                break;
            case 'not-for-sale':
                /* translators: %s: the listing's status on Discogs, e.g. Sold or Draft */
                $message = sprintf( __( 'Nothing linked: the listing is not for sale on Discogs now (%s).', 'recordtoko' ), (string) ( $result['status'] ?? '' ) );
                break;
            case 'gone':
                $message = __( 'Nothing linked: the listing no longer exists on Discogs.', 'recordtoko' );
                break;
            case 'unreadable':
                /* translators: %s: error message from Discogs */
                return array( array( 'type' => 'error', 'message' => sprintf( __( 'Nothing linked: Discogs could not be reached (%s). Try again later.', 'recordtoko' ), (string) ( $result['message'] ?? '' ) ) ) );
            default:
                $message = __( 'Nothing linked: this listing is no longer waiting to be linked back to this record. Reload the page.', 'recordtoko' );
        }
        return array( array( 'type' => 'warning', 'message' => $message ) );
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
        self::render_relink_block();
        self::render_unreflected_block();
        self::render_conflicts_block();
        self::render_activity_block();

        RecordToko_Restore_Points::render_section();
    }

    /**
     * One line per direction. Shop-stock practice mode is the dangerous
     * one (records sold on Discogs stay for sale here), so it gets the
     * prominent yellow treatment; Discogs practice mode is harmless and
     * shown in grey. Both off: a single green line. On a copy of the shop
     * Discogs writes are in practice mode whatever the setting says
     * (RecordToko_Site_Guard, whose notice says why).
     */
    private static function render_practice_banner( array $settings ): void {
        $practice_pull = '1' === ( $settings['practice_pull'] ?? '1' );
        $practice      = RecordToko_Site_Guard::practice( $settings );

        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            ?>
            <p style="font-weight: 600;"><?php esc_html_e( 'Not running: no Discogs access token (Settings tab).', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        if ( ! $practice_pull && ! $practice ) {
            ?>
            <p style="color: #008a20; font-weight: 600;"><?php esc_html_e( 'Live in both directions.', 'recordtoko' ); ?></p>
            <?php
            return;
        }

        if ( $practice_pull ) {
            ?>
            <div class="notice notice-warning" style="border-left-width: 6px; border-left-color: #dba617; background: #fcf9e8; padding: 12px 16px;">
                <p style="font-size: 14px; margin: 0;">
                    <strong><?php esc_html_e( 'Shop stock is in practice mode — Discogs sales are NOT applied to your stock.', 'recordtoko' ); ?></strong>
                </p>
            </div>
            <?php
        }

        if ( $practice ) {
            ?>
            <div class="notice" style="border-left-width: 6px; border-left-color: #8c8f94; background: #f6f7f7; padding: 8px 16px;">
                <p style="margin: 0; color: #50575e;"><?php esc_html_e( 'Discogs writes are in practice mode (nothing is sent to Discogs).', 'recordtoko' ); ?></p>
            </div>
            <?php
        }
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
    /** One line on how the last automatic import of new listings went. */
    private static function auto_import_status( $state ): string {
        $auto = json_decode( (string) $state->get( 'auto_import_last' ), true );
        if ( ! is_array( $auto ) || ! isset( $auto['time'] ) ) {
            return __( 'not run yet — new listings are checked with every order check', 'recordtoko' );
        }
        if ( ! empty( $auto['no_import'] ) ) {
            return __( 'waiting for a first import on the Import tab', 'recordtoko' );
        }
        if ( ! empty( $auto['practice'] ) ) {
            /* translators: %d: number of new Discogs listings that would have been added to the shop */
            return sprintf( __( '%d would be added (practice mode: nothing was added)', 'recordtoko' ), (int) $auto['added'] );
        }
        $line = sprintf(
            /* translators: 1: new listings added to the shop, 2: listings that failed (tried again next run), 3: listings waiting for the next run */
            __( '%1$d added, %2$d failed, %3$d waiting for the next run', 'recordtoko' ),
            (int) $auto['added'],
            (int) $auto['failed'],
            (int) $auto['waiting']
        );
        if ( ! empty( $auto['stopped'] ) ) {
            $line .= ' — ' . ( 'rate_limited' === ( $auto['stop_reason'] ?? '' )
                ? __( 'stopped early: Discogs asked for a pause', 'recordtoko' )
                : __( 'stopped early after repeated failures', 'recordtoko' ) );
        }
        if ( (int) $auto['failed'] > 0 ) {
            $line .= ' — ' . __( 'see "auto-import" in the activity log for the reasons', 'recordtoko' );
        }
        $when = strtotime( (string) $auto['time'] );
        if ( false !== $when ) {
            $line .= ' (' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) . ')';
        }
        return $line;
    }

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
        // Listings the last reconcile found deleted on Discogs (sold at home
        // and removed): only worth a row when there were any.
        $gone = (int) $state->get( 'reconcile_gone' );
        if ( $gone > 0 ) {
            $rows[] = array( __( 'Listings deleted on Discogs (last reconcile)', 'recordtoko' ), (string) $gone );
        }
        // Automatic import of new listings: only while the setting is on. It runs
        // with the order check and the reconcile, and both stop first while
        // Discogs → shop is off (gap2.3-5).
        $sync = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' === ( $sync['auto_import'] ?? '0' ) ) {
            $rows[] = array(
                __( 'New Discogs listings (last run that found any)', 'recordtoko' ),
                '1' === ( $sync['enabled_pull'] ?? '1' )
                    ? self::auto_import_status( $state )
                    : __( "not running: 'Follow Discogs sales in the shop' is off", 'recordtoko' ),
            );
        }
        ?>
        <h2><?php esc_html_e( 'Status', 'recordtoko' ); ?></h2>
        <?php RecordToko_Notices::render_review_notice(); ?>
        <?php RecordToko_Notices::render_shared_links_notice(); ?>
        <?php RecordToko_Notices::render_limits_notice(); ?>
        <?php if ( '1' === $state->get( 'reconcile_brake' ) ) : ?>
            <?php // The site-wide notice is suppressed on this screen, so the brake is repeated here. ?>
            <div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'The last reconciliation hit the safety brake: unusually many records were missing from your Discogs inventory and Discogs did not confirm they were deleted, so they were left untouched. The daily run checks again; once Discogs confirms the deletions, those records are processed a portion at a time. See the log below.', 'recordtoko' ); ?></strong></p></div>
        <?php endif; ?>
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
                    <th scope="row"><?php esc_html_e( 'Practice mode — Discogs', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_practice">
                            <input type="checkbox" id="recordtoko_practice" name="recordtoko_practice" value="1" <?php checked( '1', $settings['practice'] ?? '1' ); ?> />
                            <?php esc_html_e( 'Never write to Discogs: no listing changes, no quantity changes, no drafts. Everything that would happen is logged.', 'recordtoko' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Practice mode — shop stock', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_practice_pull">
                            <input type="checkbox" id="recordtoko_practice_pull" name="recordtoko_practice_pull" value="1" <?php checked( '1', $settings['practice_pull'] ?? '1' ); ?> />
                            <?php esc_html_e( 'Do not change shop stock from Discogs sales or the daily reconciliation; only log what would happen.', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( "Both are on after installation. Switch off 'shop stock' first — that is the safe direction (it only touches your own shop). Keep 'Discogs' on until you have reviewed the log.", 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Discogs → shop', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_enabled_pull">
                            <input type="checkbox" id="recordtoko_enabled_pull" name="recordtoko_enabled_pull" value="1" <?php checked( '1', $settings['enabled_pull'] ); ?> />
                            <?php esc_html_e( 'Follow Discogs sales in the shop', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'A sale on Discogs lowers the shop stock by one copy within minutes; a daily check repairs any drift and never restocks a record you sold or took off sale yourself.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Shop → Discogs', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_enabled_push">
                            <input type="checkbox" id="recordtoko_enabled_push" name="recordtoko_enabled_push" value="1" <?php checked( '1', $settings['enabled_push'] ); ?> />
                            <?php esc_html_e( 'Follow shop sales on Discogs', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'A paid shop order lowers the Discogs quantity by one copy where Discogs accepts it (otherwise you get a reminder); a single-copy listing is set to Draft — reversible.', 'recordtoko' ); ?></p>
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
                        <label for="recordtoko_price_follow">
                            <input type="checkbox" id="recordtoko_price_follow" name="recordtoko_price_follow" value="1" <?php checked( '1', $settings['price_follow'] ?? '0' ); ?> />
                            <?php esc_html_e( 'Let the shop price follow a changed Discogs price', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Off by default: then a shop price follows Discogs only when you import the record again. When on, the daily reconciliation applies your price rule to a Discogs price that changed since the last run. Prices you set by hand and records listed from the shop are left alone. Nothing is sent to Discogs.', 'recordtoko' ); ?></p>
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
                    <th scope="row"><?php esc_html_e( 'Offline on Discogs', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_offline_sold_out">
                            <input type="checkbox" id="recordtoko_offline_sold_out" name="recordtoko_offline_sold_out" value="1" <?php checked( '1', $settings['offline_sold_out'] ?? '0' ); ?> />
                            <?php esc_html_e( 'Treat Draft/Expired listings as sold out', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'When you set a listing to Draft on Discogs (or it expires), the record goes out of stock in the shop too. Off by default: Draft can be temporary. Note: deleted listings are always treated as sold out.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'New Discogs listings', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_auto_import">
                            <input type="checkbox" id="recordtoko_auto_import" name="recordtoko_auto_import" value="1" <?php checked( '1', $settings['auto_import'] ?? '0' ); ?> />
                            <?php esc_html_e( 'Add new Discogs listings to the shop automatically', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Records you put up for sale on Discogs after your last import are added to the shop at the next order check (see the check interval below), just like an import does it: price rules, photo, track list and the number of copies. Each check looks at your newest Discogs listings and adds up to 10, so with the 5-minute interval a big batch is in within the hour; the daily reconciliation catches anything the quick check missed. Records you delete from the shop are never added again. Needs one import on the Import tab first.', 'recordtoko' ); ?> <?php esc_html_e( "Works only while 'Follow Discogs sales in the shop' is on.", 'recordtoko' ); ?></p>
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

    /**
     * Sold listings that are back for sale on Discogs (a cancelled order?)
     * but that the reconcile did not link back on its own (0.7.6): one row
     * per record once linked to the listing, with a "Link back" button.
     * Nothing is shown when there are none.
     */
    private static function render_relink_block(): void {
        $store = recordtoko_container()['store'];
        if ( ! $store instanceof \RecordToko\RelinkFlagStore ) {
            return;
        }
        $flags = $store->relinkFlags();
        if ( empty( $flags ) ) {
            return;
        }
        ?>
        <h2><?php esc_html_e( 'Sold records back for sale on Discogs', 'recordtoko' ); ?></h2>
        <p class="description" style="max-width: 1000px;">
            <?php esc_html_e( 'Discogs put these sold listings up for sale again (a cancelled order?), but RecordToko could not tell on its own which record they belong to. Until they are linked, a sale on one side does not reach the other. Check the record and the listing; if they belong together, link them back. The shop stock is kept: copies on Discogs that the shop no longer holds show up under Unreflected shop sales.', 'recordtoko' ); ?>
        </p>
        <div style="overflow-x:auto;">
            <table class="widefat striped" style="max-width: 1000px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Discogs listing', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Record', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Shop stock', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Not linked because', 'recordtoko' ); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $flags as $listing_id => $flag ) : ?>
                        <?php foreach ( $flag['products'] as $product_id ) : ?>
                            <?php
                            $product = wc_get_product( (int) $product_id );
                            if ( ! $product ) {
                                continue;
                            }
                            $linked_to = (int) get_post_meta( (int) $product_id, '_recordtoko_listing_id', true );
                            $stock     = $product->get_stock_quantity();
                            $edit_url  = (string) get_edit_post_link( (int) $product_id );
                            ?>
                            <tr>
                                <td><a href="<?php echo esc_url( 'https://www.discogs.com/sell/item/' . (int) $listing_id ); ?>" target="_blank" rel="noopener noreferrer">#<?php echo (int) $listing_id; ?></a></td>
                                <td>
                                    <?php if ( '' !== $edit_url ) : ?>
                                        <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
                                    <?php else : ?>
                                        <?php echo esc_html( $product->get_name() ); ?>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo null === $stock ? '&mdash;' : (int) $stock; ?></td>
                                <td><?php echo esc_html( (string) $flag['why'] ); ?></td>
                                <td>
                                    <?php if ( $linked_to > 0 ) : ?>
                                        <?php
                                        /* translators: %d: Discogs listing number */
                                        echo esc_html( sprintf( __( 'Linked to listing %d', 'recordtoko' ), $linked_to ) );
                                        ?>
                                    <?php else : ?>
                                        <form method="post" style="margin:0;">
                                            <?php wp_nonce_field( 'recordtoko_link_back', 'recordtoko_link_back_nonce' ); ?>
                                            <input type="hidden" name="recordtoko_product" value="<?php echo (int) $product_id; ?>" />
                                            <input type="hidden" name="recordtoko_listing" value="<?php echo (int) $listing_id; ?>" />
                                            <?php submit_button( __( 'Link back', 'recordtoko' ), 'secondary small', 'submit', false ); ?>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * Products whose shop sales are not reflected on Discogs yet
     * (_recordtoko_pending > 0), with the advice per row. "Sold is sold":
     * the seller lowers the Discogs quantity by hand when the plugin could
     * not (or was not allowed to) do it.
     */
    /**
     * What the seller should do on Discogs for a record with open shop
     * sales. $offline is the listing's Discogs status while it is not for
     * sale, as the last reconcile read it ('' = for sale or not known,
     * 0.7.6): such a listing sells nothing, so a single copy needs nothing
     * more, and several copies only need the lower quantity before the
     * listing goes back on sale. The open sale stays booked either way, so
     * the copy stays sold if the listing does come back.
     */
    public static function unreflected_advice( int $last_qty, int $pending, string $offline ): string {
        $left = max( 0, $last_qty - $pending );
        if ( '' !== $offline ) {
            if ( $last_qty <= 1 || 0 === $left ) {
                return sprintf(
                    /* translators: %s: the listing status on Discogs, such as Draft or Expired */
                    __( 'already offline on Discogs (%s) — nothing to do; do not put it back on sale', 'recordtoko' ),
                    $offline
                );
            }
            return sprintf(
                /* translators: 1: the listing status on Discogs, such as Draft or Expired, 2: the Discogs quantity the seller should set */
                __( 'offline on Discogs (%1$s) — lower the quantity to %2$d before putting it back on sale', 'recordtoko' ),
                $offline,
                $left
            );
        }
        if ( $last_qty <= 1 ) {
            return __( 'take the listing offline on Discogs', 'recordtoko' );
        }
        return sprintf(
            /* translators: %d: the Discogs quantity the seller should set */
            __( 'lower the Discogs quantity to %d', 'recordtoko' ),
            $left
        );
    }

    private static function render_unreflected_block(): void {
        $state          = recordtoko_container()['sync_state'];
        $shop_sold_open = (int) $state->get( 'shop_sold_open' );
        $last_reconcile = self::format_state_date( $state->get( 'last_reconcile' ), __( 'not run yet', 'recordtoko' ) );

        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'any',
                'posts_per_page' => self::UNREFLECTED_CAP,
                'orderby'        => 'title',
                'order'          => 'ASC',
                'fields'         => 'ids',
                'no_found_rows'  => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only overview capped at 50 rows; filtering on the plugin's own meta is the point.
                'meta_query'     => array(
                    array(
                        'key'     => '_recordtoko_pending',
                        'value'   => 0,
                        'compare' => '>',
                        'type'    => 'NUMERIC',
                    ),
                ),
            )
        );
        ?>
        <h2><?php esc_html_e( 'Unreflected shop sales', 'recordtoko' ); ?></h2>
        <p class="description">
            <?php
            printf(
                /* translators: 1: number of open shop sales counted at the last reconcile, 2: date/time of the last reconcile */
                esc_html__( 'Open at last reconcile: %1$d — last reconcile: %2$s.', 'recordtoko' ),
                (int) $shop_sold_open,
                esc_html( $last_reconcile )
            );
            ?>
        </p>
        <?php
        if ( empty( $query->posts ) ) {
            ?>
            <p style="color: #008a20;"><?php esc_html_e( 'None — Discogs reflects every shop sale.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <div style="overflow-x:auto;">
            <table class="widefat striped" style="max-width: 1000px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Record', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Discogs listing', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Discogs quantity', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Shop stock', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Open', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Advice', 'recordtoko' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $query->posts as $product_id ) : ?>
                        <?php
                        $product_id = (int) $product_id;
                        $product    = wc_get_product( $product_id );
                        if ( ! $product ) {
                            continue;
                        }
                        $listing_id = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
                        $last_qty   = (int) get_post_meta( $product_id, '_recordtoko_last_qty', true );
                        $pending    = (int) get_post_meta( $product_id, '_recordtoko_pending', true );
                        $stock      = $product->get_stock_quantity();
                        $edit_url   = (string) get_edit_post_link( $product_id );
                        $advice     = self::unreflected_advice( $last_qty, $pending, (string) get_post_meta( $product_id, RecordToko_WC_Product_Store::OFFLINE_META, true ) );
                        ?>
                        <tr>
                            <td>
                                <?php if ( '' !== $edit_url ) : ?>
                                    <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
                                <?php else : ?>
                                    <?php echo esc_html( $product->get_name() ); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ( $listing_id > 0 ) : ?>
                                    <a href="<?php echo esc_url( 'https://www.discogs.com/sell/item/' . $listing_id ); ?>" target="_blank" rel="noopener noreferrer">#<?php echo (int) $listing_id; ?></a>
                                <?php else : ?>
                                    &mdash;
                                <?php endif; ?>
                            </td>
                            <td><?php echo (int) $last_qty; ?></td>
                            <td><?php echo null === $stock ? '&mdash;' : (int) $stock; ?></td>
                            <td><strong><?php echo (int) $pending; ?></strong></td>
                            <td><?php echo esc_html( $advice ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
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
                        <?php echo esc_html( RecordToko_Log_Text::translate( (string) $row['detail'] ) ); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /**
     * Last 25 sync-related log rows (including practice-mode variants). The
     * log is stored in English; lines that ask the shop owner to act are
     * shown translated (RecordToko_Log_Text).
     */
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
                    <td><?php echo esc_html( RecordToko_Log_Text::translate( (string) $row['detail'] ) ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
