<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Site-wide admin notices for the two situations a shop owner must not
 * miss, shown on every wp-admin page to anyone who can manage WooCommerce:
 *
 *  1. Shop-stock practice mode is on while Discogs → shop sync is enabled:
 *     records sold on Discogs stay for sale in the shop.
 *  2. Shop sales are not reflected on Discogs yet (sync_state
 *     'shop_sold_open' > 0): the seller has to lower the quantity or take
 *     the listing offline by hand.
 *  3. The daily reconciliation hit its safety brake (sync_state
 *     'reconcile_brake' = '1'): unusually many linked listings were missing
 *     from the Discogs inventory and a sample checked one by one did not
 *     confirm they were deleted (an API hiccup rather than real deletions),
 *     so the run changed nothing. Cleared by the next run that completes
 *     without the brake; confirmed deletions are processed in portions
 *     without it (0.7.6).
 *  4. The 0.6.0 update could not repair every record the 0.5.0/0.5.1 first
 *     read got wrong (RecordToko_Upgrade::open_reviews()): those need a
 *     count by hand. Each one drops off once its open removals are settled.
 *  5. Discogs refused the token on a sync call (HTTP 401/403, 0.7.6): nothing
 *     is synced until it is replaced. Not dismissible: it goes by itself once
 *     a sync call gets through, the token changes or the sync is switched off.
 *     On the RecordToko screen the page prints it inline instead, after the
 *     Settings tab has handled a new token.
 *  6. The token belongs to another Discogs account than the one the shop's
 *     records are linked to (0.7.6): syncing and every call that touches
 *     either account wait until the seller confirms the change (the link in
 *     the notice) or puts the old token back. Inline on the RecordToko
 *     screen, like 5.
 *  7. Discogs listings linked to more than one product (sync_state
 *     'shared_links' > 0, 0.7.6): only one of them follows Discogs.
 *
 * Nothing here is cached on purpose: all checks are a couple of cheap
 * option reads, and a stale notice would be worse than none. On the
 * RecordToko screen itself the Sync tab already shows both, so the
 * notices are skipped there to avoid saying it twice.
 */
class RecordToko_Notices {

    const CAP = 'manage_woocommerce';

    public static function init(): void {
        add_action( 'admin_notices', array( __CLASS__, 'render' ) );
        add_action( 'admin_post_recordtoko_dismiss_review', array( __CLASS__, 'dismiss_review' ) );
        add_action( 'admin_post_recordtoko_confirm_account', array( __CLASS__, 'handle_confirm_account' ) );
    }

    public static function render(): void {
        if ( ! current_user_can( self::CAP ) ) {
            return;
        }
        if ( self::is_recordtoko_screen() ) {
            return;
        }

        self::render_account_notice();
        self::render_token_notice();

        $sync_url = add_query_arg(
            array(
                'page' => RecordToko_Admin::MENU_SLUG,
                'tab'  => 'sync',
            ),
            admin_url( 'admin.php' )
        );

        $settings = RecordToko_Sync_Scheduler::sync_settings();
        $token    = (string) get_option( 'recordtoko_token', '' );
        if (
            '1' === ( $settings['practice_pull'] ?? '1' )
            && '1' === ( $settings['enabled_pull'] ?? '0' )
            && '' !== $token
        ) {
            printf(
                '<div class="notice notice-warning"><p><strong>%s</strong> <a href="%s">%s</a></p></div>',
                esc_html__( 'RecordToko: Discogs sales are NOT being applied to your shop stock — records sold on Discogs stay for sale here. Shop-stock practice mode is on.', 'recordtoko' ),
                esc_url( $sync_url ),
                esc_html__( 'Review the Sync settings', 'recordtoko' )
            );
        }

        $state = new RecordToko_Sync_State_Store();
        $open  = (int) $state->get( 'shop_sold_open' );
        if ( $open > 0 ) {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html(
                    sprintf(
                        /* translators: %d: number of shop sales not yet reflected on Discogs */
                        _n(
                            'RecordToko: %d shop sale is not reflected on Discogs yet — lower the quantity or take the listing offline there.',
                            'RecordToko: %d shop sales are not reflected on Discogs yet — lower the quantity or take the listing offline there.',
                            $open,
                            'recordtoko'
                        ),
                        $open
                    )
                ),
                esc_url( $sync_url ),
                esc_html__( 'Open the Sync tab', 'recordtoko' )
            );
        }

        self::render_review_notice( $sync_url );

        self::render_shared_links_notice( $sync_url );

        if ( '1' === $state->get( 'reconcile_brake' ) ) {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'RecordToko: the daily reconciliation found unusually many records missing from your Discogs inventory and left those records untouched — check the Sync tab log.', 'recordtoko' ),
                esc_url( $sync_url ),
                esc_html__( 'Open the Sync tab', 'recordtoko' )
            );
        }
    }

    /** Notice 5; inline on the RecordToko screen (RecordToko_Admin::render_page()). */
    public static function render_token_notice( bool $inline = false ): void {
        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            return;
        }
        $settings = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' !== ( $settings['enabled_pull'] ?? '0' ) && '1' !== ( $settings['enabled_push'] ?? '0' ) ) {
            return;
        }
        $status = RecordToko_Sync_Scheduler::token_refused();
        if ( 0 === $status ) {
            return;
        }
        $text = recordtoko_token_in_config()
            /* translators: %d: HTTP status code Discogs answered with, e.g. 401 */
            ? __( 'RecordToko: Discogs refuses your access token (HTTP %d), so nothing is synced: records sold on Discogs stay for sale in your shop and shop sales do not reach Discogs. Replace the token in wp-config.php.', 'recordtoko' )
            /* translators: %d: HTTP status code Discogs answered with, e.g. 401 */
            : __( 'RecordToko: Discogs refuses your access token (HTTP %d), so nothing is synced: records sold on Discogs stay for sale in your shop and shop sales do not reach Discogs. Paste a new token on the Settings tab.', 'recordtoko' );
        $settings_url = add_query_arg(
            array(
                'page' => RecordToko_Admin::MENU_SLUG,
                'tab'  => 'settings',
            ),
            admin_url( 'admin.php' )
        );
        printf(
            '<div class="notice notice-error%s"><p><strong>%s</strong> <a href="%s">%s</a></p></div>',
            $inline ? ' inline' : '',
            esc_html( sprintf( $text, $status ) ),
            esc_url( $settings_url ),
            esc_html__( 'Open the Settings tab', 'recordtoko' )
        );
    }

    /** Notice 6; inline on the RecordToko screen (RecordToko_Admin::render_page()). */
    public static function render_account_notice( bool $inline = false ): void {
        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            return;
        }
        $change = RecordToko_Sync_Scheduler::account_change();
        if ( array() === $change ) {
            return;
        }
        list( $new, $old ) = $change;
        $confirm_url = wp_nonce_url(
            add_query_arg(
                array(
                    'action'  => 'recordtoko_confirm_account',
                    'account' => rawurlencode( $new ),
                ),
                admin_url( 'admin-post.php' )
            ),
            'recordtoko_confirm_account'
        );
        $settings_url = add_query_arg(
            array(
                'page' => RecordToko_Admin::MENU_SLUG,
                'tab'  => 'settings',
            ),
            admin_url( 'admin.php' )
        );
        printf(
            '<div class="notice notice-error%s"><p><strong>%s</strong></p><p><a href="%s" class="button">%s</a> <a href="%s">%s</a></p></div>',
            $inline ? ' inline' : '',
            esc_html(
                sprintf(
                    /* translators: 1: Discogs username the token belongs to, 2: Discogs username the shop's records are linked to */
                    __( 'RecordToko: your Discogs token belongs to Discogs user %1$s, but your records are linked to listings of %2$s. Nothing is synced and nothing is sent to Discogs until you decide. If this shop now sells from %1$s, confirm it and import that inventory on the Import tab; otherwise put the token of %2$s back.', 'recordtoko' ),
                    $new,
                    $old
                )
            ),
            esc_url( $confirm_url ),
            /* translators: %s: Discogs username the token belongs to */
            esc_html( sprintf( __( '%s is my account now', 'recordtoko' ), $new ) ),
            esc_url( $settings_url ),
            esc_html__( 'Open the Settings tab', 'recordtoko' )
        );
    }

    /** "… is my account now" (notice 6): admin-post handler. */
    public static function handle_confirm_account(): void {
        wp_safe_redirect( self::confirm_account() );
        exit;
    }

    /**
     * Confirms the account change named in the link, when it is still the one
     * waiting; returns where to go next (the Sync tab).
     */
    public static function confirm_account(): string {
        check_admin_referer( 'recordtoko_confirm_account' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        $account = isset( $_GET['account'] ) ? sanitize_text_field( wp_unslash( $_GET['account'] ) ) : '';
        RecordToko_Sync_Scheduler::confirm_account( $account );
        return add_query_arg(
            array(
                'page' => RecordToko_Admin::MENU_SLUG,
                'tab'  => 'sync',
            ),
            admin_url( 'admin.php' )
        );
    }

    /** Notice 4; also used inline on the Sync tab. */
    public static function render_review_notice( string $sync_url = '' ): void {
        $review = count( RecordToko_Upgrade::open_reviews() );
        if ( 0 === $review ) {
            return;
        }
        $text = sprintf(
            /* translators: %d: number of records that need a manual stock check after the update */
            _n(
                'RecordToko: after the update, %d record could not be repaired automatically. Count its copies and set the shop stock by hand; the Sync tab log shows the details under "migration-review".',
                'RecordToko: after the update, %d records could not be repaired automatically. Count their copies and set the shop stock by hand; the Sync tab log shows the details under "migration-review".',
                $review,
                'recordtoko'
            ),
            $review
        );
        $dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=recordtoko_dismiss_review' ), 'recordtoko_dismiss_review' );
        printf(
            '<div class="notice notice-warning%s"><p>%s %s<a href="%s">%s</a></p></div>',
            '' === $sync_url ? ' inline' : '',
            esc_html( $text ),
            '' === $sync_url ? '' : sprintf( '<a href="%s">%s</a> · ', esc_url( $sync_url ), esc_html__( 'Open the Sync tab', 'recordtoko' ) ),
            esc_url( $dismiss ),
            esc_html__( 'I checked them — hide this', 'recordtoko' )
        );
    }

    /**
     * Listings linked to more than one product (sync_state 'shared_links',
     * 0.7.6, see ReconcileRunner::sharedLinks()). Only one of them follows
     * Discogs, so the same record can sell twice; the seller keeps one.
     * Cleared by the next reconcile that finds none. Also used inline on
     * the Sync tab ($sync_url '').
     */
    public static function render_shared_links_notice( string $sync_url = '' ): void {
        $shared = (int) ( new RecordToko_Sync_State_Store() )->get( 'shared_links' );
        if ( $shared <= 0 ) {
            return;
        }
        $text = sprintf(
            /* translators: %d: number of Discogs listings that are linked to more than one product */
            _n(
                'RecordToko: %d Discogs listing is linked to more than one product. Only one of them follows Discogs, so the same record can sell twice. Keep one product per listing and delete the extra one; the Sync tab log names them.',
                'RecordToko: %d Discogs listings are linked to more than one product. Only one of them follows Discogs, so the same record can sell twice. Keep one product per listing and delete the extra one; the Sync tab log names them.',
                $shared,
                'recordtoko'
            ),
            $shared
        );
        printf(
            '<div class="notice notice-warning%s"><p>%s%s</p></div>',
            '' === $sync_url ? ' inline' : '',
            esc_html( $text ),
            '' === $sync_url ? '' : sprintf( ' <a href="%s">%s</a>', esc_url( $sync_url ), esc_html__( 'Open the Sync tab', 'recordtoko' ) )
        );
    }

    /**
     * The limits a big shop runs into (0.7.6), inline on the Sync tab only:
     * a shop cannot make them go away, so they are not repeated on every
     * wp-admin page. From the sync state the reconcile and the restore
     * point leave: 'inventory_capped' (listings Discogs has when the
     * inventory read stopped at 10,000), 'snapshot_capped' (linked records
     * when a restore point holds only the first 5,000) and
     * 'snapshot_failed' (the last restore point was not saved).
     */
    public static function render_limits_notice(): void {
        $state = new RecordToko_Sync_State_Store();
        $lines = array();

        $inventory = (int) $state->get( 'inventory_capped' );
        if ( $inventory > 0 ) {
            $lines[] = sprintf(
                /* translators: 1: number of listings in the Discogs inventory, 2: how many the reconciliation reads (10,000) */
                __( 'Your Discogs inventory has %1$s listings, sold ones included. The daily reconciliation reads %2$s of them: a linked record whose listing is not among them is checked on its own, and when there are many, the run stops at its safety brake.', 'recordtoko' ),
                number_format_i18n( $inventory ),
                number_format_i18n( 10000 )
            );
        }

        $linked = (int) $state->get( 'snapshot_capped' );
        if ( $linked > 0 ) {
            $lines[] = sprintf(
                /* translators: 1: number of records linked to a Discogs listing, 2: how many a restore point holds (5,000) */
                __( 'You have %1$s linked records. A restore point holds the %2$s with the lowest product ids; a restore leaves the others as they are.', 'recordtoko' ),
                number_format_i18n( $linked ),
                number_format_i18n( RecordToko_Restore_Points::PRODUCT_CAP )
            );
        }

        if ( '1' === $state->get( 'snapshot_failed' ) ) {
            $lines[] = __( 'The last restore point could not be saved: the database did not take it. The earlier restore points are kept; the log below has the details.', 'recordtoko' );
        }

        if ( empty( $lines ) ) {
            return;
        }
        echo '<div class="notice notice-warning inline">';
        foreach ( $lines as $line ) {
            printf( '<p>%s</p>', esc_html( $line ) );
        }
        echo '</div>';
    }

    /**
     * Prices entered exclusive of tax while the VAT mode is Normal (0.7.6,
     * shown inline on the Settings and List tabs). RecordToko copies amounts
     * between Discogs and the shop as they are; WooCommerce then adds the tax
     * on top of a Discogs price that may already include it, and a shop
     * price sent to Discogs leaves it out. In the margin and exempt modes the
     * records carry no tax, so nothing is added.
     */
    public static function render_tax_entry_notice(): void {
        if ( ! function_exists( 'wc_tax_enabled' ) || ! function_exists( 'wc_prices_include_tax' ) ) {
            return;
        }
        if ( ! wc_tax_enabled() || wc_prices_include_tax() || 'normal' !== (string) ( RecordToko_VAT::settings()['mode'] ?? 'normal' ) ) {
            return;
        }
        printf(
            '<div class="notice notice-info inline"><p>%s</p></div>',
            esc_html__( 'Your WooCommerce prices are entered exclusive of tax, so WooCommerce adds tax on top of them. RecordToko copies Discogs prices as they are. If your Discogs prices include VAT, imported records cost more in the shop than on Discogs, and prices sent to Discogs leave the VAT out. Then set WooCommerce to prices inclusive of tax (WooCommerce > Settings > Tax), or adjust the price rule.', 'recordtoko' )
        );
    }

    /** "I checked them": forget the review list. */
    public static function dismiss_review(): void {
        check_admin_referer( 'recordtoko_dismiss_review' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        RecordToko_Upgrade::dismiss_reviews();
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }

    /** True on the plugin's own admin screen, where the Sync tab shows the same information. */
    private static function is_recordtoko_screen(): bool {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return false;
        }
        $screen = get_current_screen();
        if ( ! $screen || ! is_string( $screen->id ) ) {
            return false;
        }
        return false !== strpos( $screen->id, 'recordtoko' );
    }
}
