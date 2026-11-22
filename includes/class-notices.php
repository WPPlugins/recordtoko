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
 *     from the Discogs inventory, which smells like an API hiccup rather
 *     than real deletions, so the run changed nothing. Cleared by the next
 *     run that completes without the brake.
 *  4. The 0.6.0 update could not repair every record the 0.5.0/0.5.1 first
 *     read got wrong (RecordToko_Upgrade::open_reviews()): those need a
 *     count by hand. Each one drops off once its open removals are settled.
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
    }

    public static function render(): void {
        if ( ! current_user_can( self::CAP ) ) {
            return;
        }
        if ( self::is_recordtoko_screen() ) {
            return;
        }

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

        if ( '1' === $state->get( 'reconcile_brake' ) ) {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'RecordToko: the daily reconciliation found unusually many records missing from your Discogs inventory and left those records untouched — check the Sync tab log.', 'recordtoko' ),
                esc_url( $sync_url ),
                esc_html__( 'Open the Sync tab', 'recordtoko' )
            );
        }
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
