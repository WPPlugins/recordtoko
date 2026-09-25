<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-wp-transport.php';
require_once __DIR__ . '/class-wp-cache.php';
require_once __DIR__ . '/class-wc-product-store.php';
require_once __DIR__ . '/class-wp-change-logger.php';
require_once __DIR__ . '/class-sync-state-store.php';
require_once __DIR__ . '/class-sync-scheduler.php';
require_once __DIR__ . '/class-order-listener.php';
require_once __DIR__ . '/class-auto-import.php';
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
require_once __DIR__ . '/class-admin.php';
require_once __DIR__ . '/class-video-tab.php';
RecordToko_Admin::init();
RecordToko_Video_Tab::init();
RecordToko_Sync_Scheduler::init();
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

register_activation_hook( RECORDTOKO_PLUGIN_FILE, 'recordtoko_activate' );
register_deactivation_hook( RECORDTOKO_PLUGIN_FILE, array( 'RecordToko_Sync_Scheduler', 'unschedule' ) );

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
    $user_agent = 'RecordToko/' . RECORDTOKO_VERSION . ' +https://wordpress.org/plugins/recordtoko/';

    $transport = new RecordToko_WP_Transport();
    $cache     = new RecordToko_WP_Cache();
    $client    = new \RecordToko\DiscogsClient( $transport, $token, $user_agent );
    $enricher  = new \RecordToko\ReleaseEnricher( $client, $cache );
    $mapper    = new \RecordToko\ProductMapper( new \RecordToko\PriceEngine( $price_rule ) );
    $store     = new RecordToko_WC_Product_Store();
    $logger    = new RecordToko_WP_Change_Logger();
    $runner    = new \RecordToko\ImportRunner( $enricher, $mapper, $store, $logger, $client );

    $sync             = RecordToko_Sync_Scheduler::sync_settings();
    $practice         = '1' === $sync['practice'];      // Discogs writes
    $practice_pull    = '1' === $sync['practice_pull']; // shop stock writes
    $offline_sold_out = '1' === ( $sync['offline_sold_out'] ?? '0' ); // Draft/Expired on Discogs = sold out in the shop
    $sync_state       = new RecordToko_Sync_State_Store();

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
        // Constructor order: ( DiscogsClient, ProductStore, ChangeLogger, bool $practice, bool $offlineMeansSoldOut = false ).
        'reconciler' => new \RecordToko\ReconcileRunner( $client, $store, $logger, $practice_pull, $offline_sold_out ),
        'new_listings' => new \RecordToko\NewListingImporter( $runner, $logger, $client ),
        'writer'     => new \RecordToko\DiscogsWriter( $client, $logger, $practice ),
        'margin'     => new \RecordToko\MarginCalculator(),
        'composer'   => new \RecordToko\ListingComposer(),
    );

    return $container;
}
