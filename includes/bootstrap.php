<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-wp-transport.php';
require_once __DIR__ . '/class-wp-cache.php';
require_once __DIR__ . '/class-wc-product-store.php';
require_once __DIR__ . '/class-wp-change-logger.php';
require_once __DIR__ . '/class-log-text.php';
require_once __DIR__ . '/class-sync-state-store.php';
require_once __DIR__ . '/class-reconcile-cursor-store.php';
require_once __DIR__ . '/class-sync-scheduler.php';
require_once __DIR__ . '/class-site-guard.php';
require_once __DIR__ . '/class-order-listener.php';
require_once __DIR__ . '/class-auto-import.php';
require_once __DIR__ . '/class-fetch-now.php';
require_once __DIR__ . '/class-upgrade.php';
require_once __DIR__ . '/class-sync-tab.php';
require_once __DIR__ . '/class-listings-tab.php';
require_once __DIR__ . '/class-orders-tab.php';
require_once __DIR__ . '/class-bulk-lister.php';
require_once __DIR__ . '/class-notices.php';
require_once __DIR__ . '/class-restore-points.php';
require_once __DIR__ . '/class-vat.php';
require_once __DIR__ . '/class-vat-tab.php';
require_once __DIR__ . '/class-product-ui.php';
require_once __DIR__ . '/class-format-backfill.php';
require_once __DIR__ . '/class-admin.php';
require_once __DIR__ . '/class-video-tab.php';
require_once __DIR__ . '/class-fair-scan-module.php';
RecordToko_Admin::init();
RecordToko_Video_Tab::init();
RecordToko_Sync_Scheduler::init();
RecordToko_Site_Guard::init(); // a copy of the shop (staging, local) writes nothing to Discogs (0.7.6)
RecordToko_WP_Change_Logger::init(); // daily pruning of the change log (0.7.6)
RecordToko_WC_Product_Store::init(); // a product the seller published is no import draft any more (0.7.6)
RecordToko_Order_Listener::init();
RecordToko_Auto_Import::init();
RecordToko_Vat::init();
RecordToko_Vat_Tab::init(); // admin_init hook: streams the margin-report CSV before admin-header.php sends output.
RecordToko_Listings_Tab::init();
RecordToko_Orders_Tab::init();
RecordToko_Bulk_Lister::init();
RecordToko_Notices::init();
RecordToko_Restore_Points::init();
RecordToko_Product_Ui::init();
RecordToko_Format_Backfill::init(); // only the admin's own request: "Fill the format" on the Import tab (0.7.7)
RecordToko_Fair_Scan_Module::init();

register_activation_hook( RECORDTOKO_PLUGIN_FILE, 'recordtoko_activate' );
register_deactivation_hook( RECORDTOKO_PLUGIN_FILE, 'recordtoko_deactivate' );

/**
 * Stops the sync jobs and, once Fair/Shop Scan has been on, drops its routes
 * (/Q/…, the app) from the stored rewrite rules. Harmless when the separate Fair
 * Scan plugin serves them instead: it adds its rules again on the next request.
 */
function recordtoko_deactivate() {
    RecordToko_Sync_Scheduler::unschedule();
    wp_clear_scheduled_hook( RecordToko_Fair_Scan_Module::PRUNE_HOOK ); // planned again on the next request after activation
    if ( RecordToko_Fair_Scan_Module::enabled() || '1' === (string) get_option( RecordToko_Fair_Scan_Module::USED, '0' ) ) {
        RecordToko_Fair_Scan_Module::forget_routes();
    }
}

// Vangnet voor multisite (netwerkactivatie raakt alleen de actieve site),
// later toegevoegde sites en installaties zonder activatiehook (FTP): maak
// het schema alsnog aan zodra een admin-request het ontbreken constateert.
add_action( 'admin_init', 'recordtoko_maybe_upgrade_schema' );

/**
 * Creates/updates the log table once per site per plugin version.
 */
function recordtoko_maybe_upgrade_schema() {
    // admin_init also fires for anonymous admin-ajax.php requests: leave the
    // upgrade work to a signed-in shop manager or administrator.
    if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'activate_plugins' ) ) {
        return;
    }
    if ( get_option( 'recordtoko_db_version' ) === RECORDTOKO_VERSION ) {
        RecordToko_Upgrade::resume(); // a repair an earlier request could not finish
        return;
    }
    recordtoko_activate();
    update_option( 'recordtoko_db_version', RECORDTOKO_VERSION, false );
    RecordToko_Upgrade::run();
}

/**
 * Creates/updates the {$wpdb->prefix}recordtoko_log table on activation.
 */
function recordtoko_activate() {
    global $wpdb;
    $table_name      = $wpdb->prefix . 'recordtoko_log';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table_name} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        time DATETIME NOT NULL,
        sku VARCHAR(64) NOT NULL,
        action VARCHAR(32) NOT NULL,
        detail TEXT NOT NULL,
        PRIMARY KEY  (id),
        KEY sku_action (sku,action)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

/**
 * The notice the Discogs API Terms of Use require "prominently on Your
 * application", in their exact (English) wording, so it is never translated.
 */
const RECORDTOKO_DISCOGS_NOTICE = 'This application uses Discogs’ API but is not affiliated with, sponsored or endorsed by Discogs. ‘Discogs’ is a trademark of Zink Media, LLC.';

/**
 * The Discogs token can be set in wp-config.php instead of the database:
 *   define( 'RECORDTOKO_DISCOGS_TOKEN', 'your token' );
 * It then wins over the saved option everywhere (get_option short-circuits),
 * never appears in database backups or exports, and the Settings tab only
 * shows its last four characters.
 */
function recordtoko_token_in_config(): bool {
    return defined( 'RECORDTOKO_DISCOGS_TOKEN' ) && '' !== trim( (string) RECORDTOKO_DISCOGS_TOKEN );
}
add_filter( 'pre_option_recordtoko_token', 'recordtoko_token_from_config' );
function recordtoko_token_from_config( $pre ) {
    return recordtoko_token_in_config() ? trim( (string) RECORDTOKO_DISCOGS_TOKEN ) : $pre;
}

add_action( 'admin_init', 'recordtoko_token_not_autoloaded' );
/** Once: tokens saved before 0.7.0 were autoloaded on every page view; only read them when needed. */
function recordtoko_token_not_autoloaded() {
    if ( '1' === get_option( 'recordtoko_token_autoload_off' ) ) {
        return;
    }
    if ( function_exists( 'wp_set_option_autoload' ) && false !== get_option( 'recordtoko_token', false ) ) {
        wp_set_option_autoload( 'recordtoko_token', false );
    }
    update_option( 'recordtoko_token_autoload_off', '1', false );
}

add_filter( 'admin_footer_text', 'recordtoko_admin_footer_notice', 20 );
/** Shows the Discogs notice at the bottom of RecordToko's own screens (Discogs Sync, Fair/Shop Scan). */
function recordtoko_admin_footer_notice( $text ) {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $id     = $screen ? (string) $screen->id : '';
    if ( false === strpos( $id, RecordToko_Admin::MENU_SLUG ) && false === strpos( $id, 'rtfs-settings' ) ) {
        return $text;
    }
    return esc_html( RECORDTOKO_DISCOGS_NOTICE );
}

add_action( 'admin_init', 'recordtoko_privacy_policy_content' );
/**
 * Suggested text for the site's privacy policy (Settings → Privacy): what
 * visitors' browsers load from YouTube, what the QR sticker address does,
 * and the scan log that names the staff member who registered a sale.
 */
function recordtoko_privacy_policy_content() {
    if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
        return;
    }
    $paragraphs = array(
        __( 'This shop keeps its record stock in step with the seller\'s Discogs account. No customer data is sent to Discogs.', 'recordtoko' ),
        __( 'Product pages can show a "Listen" tab with videos from YouTube. When that tab is shown, your browser loads preview images from img.youtube.com; a video loads from youtube-nocookie.com (YouTube, Google) only after you click it.', 'recordtoko' ),
        __( 'The QR sticker on a record leads to an address on this shop that forwards you to the record on discogs.com or to this shop. That address sets no cookie and keeps no record of your scan.', 'recordtoko' ),
        __( 'For staff who sell records with the scan app: the shop keeps for 30 days which user account registered which sale, so that no sale is counted twice.', 'recordtoko' ),
        // Required by the Discogs API Terms of Use (may sit in your terms or policy pages); kept in its exact wording.
        RECORDTOKO_DISCOGS_NOTICE,
    );
    wp_add_privacy_policy_content( 'RecordToko', wp_kses_post( wpautop( implode( "\n\n", $paragraphs ) ) ) );
}

add_action( 'before_woocommerce_init', 'recordtoko_declare_hpos_compatibility' );

/**
 * Declares compatibility with WooCommerce's custom order tables (HPOS).
 * All order access goes through the WooCommerce CRUD layer (wc_get_order,
 * order meta via the order object), which is HPOS-safe.
 */
function recordtoko_declare_hpos_compatibility() {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RECORDTOKO_PLUGIN_FILE, true );
    }
}

/**
 * Builds (once per request) the object graph used by the rest of the plugin.
 *
 * Nothing is instantiated until this function is actually called, so a
 * request that never triggers a sync never pays for a DiscogsClient, a
 * ReleaseEnricher, etc. Options are read here, at call time, not at
 * bootstrap/file-load time — that is the "lazily-built" part.
 *
 * @return array<string,object>
 */
function recordtoko_container(): array {
    static $container = null;
    if ( null !== $container ) {
        return $container;
    }

    $token      = (string) get_option( 'recordtoko_token', '' );
    $price_rule = wp_parse_args(
        (array) get_option( 'recordtoko_price_rule', array() ),
        array(
            'type'         => 'percent',
            'amount'       => 0,
            'floor'        => null,
            'rounding'     => 'none',
            'exempt_below' => null,
        )
    );
    $user_agent = RecordToko_Sync_Scheduler::user_agent();

    $transport = new RecordToko_WP_Transport();
    $cache     = new RecordToko_WP_Cache();
    $client    = new \RecordToko\DiscogsClient( $transport, $token, $user_agent );
    $enricher  = new \RecordToko\ReleaseEnricher( $client, $cache );
    $mapper    = new \RecordToko\ProductMapper( new \RecordToko\PriceEngine( $price_rule ) );
    $store     = new RecordToko_WC_Product_Store();
    $logger    = new RecordToko_WP_Change_Logger();
    $runner    = new \RecordToko\ImportRunner( $enricher, $mapper, $store, $logger, $client );

    $sync             = RecordToko_Sync_Scheduler::sync_settings();
    $practice         = RecordToko_Site_Guard::practice( $sync ); // Discogs writes: the setting, and always on a copy of the shop
    $practice_pull    = '1' === $sync['practice_pull']; // shop stock writes
    $offline_sold_out = '1' === ( $sync['offline_sold_out'] ?? '0' ); // Draft/Expired on Discogs = sold out in the shop
    $sync_state       = new RecordToko_Sync_State_Store();
    // A token of another Discogs account than the shop's records are linked to:
    // no call touches either account until the seller decides (0.7.6).
    RecordToko_Sync_Scheduler::guard_client( $client, $sync_state );
    // The shop price follows a changed Discogs price by the price rule, when the seller opted in (0.7.6).
    $price_follow     = '1' === ( $sync['price_follow'] ?? '0' ) ? new \RecordToko\PriceEngine( $price_rule ) : null;
    // Constructor order: ( DiscogsClient, ProductStore, ChangeLogger, bool $practice, bool $offlineMeansSoldOut = false, ?PriceEngine $priceFollow = null ).
    $reconciler       = new \RecordToko\ReconcileRunner( $client, $store, $logger, $practice_pull, $offline_sold_out, $price_follow );
    // Discogs moves the copies left of a sold listing to a new listing: the record follows it (0.7.7).
    $splits           = new \RecordToko\ListingSplitFollower( $client, $store, $sync_state, $logger, $practice_pull );
    $reconciler->setSplitFollower( $splits );

    $container = array(
        'transport'  => $transport,
        'cache'      => $cache,
        'client'     => $client,
        'enricher'   => $enricher,
        'mapper'     => $mapper,
        'store'      => $store,
        'logger'     => $logger,
        'runner'     => $runner,
        'sync_state' => $sync_state,
        'poller'     => new \RecordToko\OrderPoller( $client, $sync_state, $logger ),
        'sync_engine' => new \RecordToko\SyncEngine( $store, $logger, $practice_pull ),
        'reconciler' => $reconciler,
        // A cancelled Discogs order brings its record back with the next order poll (0.7.5).
        'cancelled_orders' => new \RecordToko\CancelledOrderCheck( $client, $sync_state, $logger, $reconciler ),
        'splits'     => $splits,
        'new_listings' => new \RecordToko\NewListingImporter( $runner, $logger, $client ),
        'writer'     => new \RecordToko\DiscogsWriter( $client, $logger, $practice ),
        'margin'     => new \RecordToko\MarginCalculator(),
        'composer'   => new \RecordToko\ListingComposer(),
    );

    return $container;
}
