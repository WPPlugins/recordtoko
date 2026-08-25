<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-wp-transport.php';
require_once __DIR__ . '/class-wp-cache.php';
require_once __DIR__ . '/class-wc-product-store.php';
require_once __DIR__ . '/class-wp-change-logger.php';
require_once __DIR__ . '/class-admin.php';
RecordToko_Admin::init();

register_activation_hook( RECORDTOKO_PLUGIN_FILE, 'recordtoko_activate' );

// Vangnet voor multisite (netwerkactivatie raakt alleen de actieve site),
// later toegevoegde sites en installaties zonder activatiehook (FTP): maak
// het schema alsnog aan zodra een admin-request het ontbreken constateert.
add_action( 'admin_init', 'recordtoko_maybe_upgrade_schema' );

/**
 * Creates/updates the log table once per site per plugin version.
 */
function recordtoko_maybe_upgrade_schema() {
    if ( get_option( 'recordtoko_db_version' ) === RECORDTOKO_VERSION ) {
        return;
    }
    recordtoko_activate();
    update_option( 'recordtoko_db_version', RECORDTOKO_VERSION, false );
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
        PRIMARY KEY  (id)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

add_action( 'before_woocommerce_init', 'recordtoko_declare_hpos_compatibility' );

/**
 * Declares compatibility with WooCommerce's custom order tables (HPOS).
 * This plugin never touches order data, so compatibility is unconditional.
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
            'type'     => 'percent',
            'amount'   => 0,
            'floor'    => null,
            'rounding' => 'none',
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
    $runner    = new \RecordToko\ImportRunner( $enricher, $mapper, $store, $logger );

    $container = array(
        'transport' => $transport,
        'cache'     => $cache,
        'client'    => $client,
        'enricher'  => $enricher,
        'mapper'    => $mapper,
        'store'     => $store,
        'logger'    => $logger,
        'runner'    => $runner,
    );

    return $container;
}
