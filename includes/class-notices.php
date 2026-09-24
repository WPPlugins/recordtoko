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

        if ( '1' === $state->get( 'reconcile_brake' ) ) {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'RecordToko: the daily reconciliation found unusually many records missing from your Discogs inventory and changed nothing — check the Sync tab log.', 'recordtoko' ),
                esc_url( $sync_url ),
                esc_html__( 'Open the Sync tab', 'recordtoko' )
            );
        }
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
