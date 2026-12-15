<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fair/Shop Scan module (RecordToko 0.7.0, formerly the separate plugin
 * "RecordToko Fair Scan"). Loaded by RecordToko_Fair_Scan_Module only when
 * the module is switched on and the separate plugin is not active; the RTFS_*
 * constants are defined there and point at this module.
 *
 * Boots on plugins_loaded (priority 20), after WooCommerce.
 */
function rtfs_boot() {
	if ( ! class_exists( 'WooCommerce' ) || ! RecordToko_Fair_Scan_Module::libraries_ready() ) {
		add_action( 'admin_notices', 'rtfs_notice_missing_requirements' );
		return;
	}
	require_once __DIR__ . '/class-rtfs-products.php';
	// The live check (0.7.7), before the classes that use it.
	require_once __DIR__ . '/class-rtfs-webshop.php';
	require_once __DIR__ . '/class-rtfs-discogs.php';
	require_once __DIR__ . '/class-rtfs-live.php';
	require_once __DIR__ . '/class-rtfs-sales.php';
	require_once __DIR__ . '/class-rtfs-routes.php';
	require_once __DIR__ . '/class-rtfs-rest.php';
	require_once __DIR__ . '/class-rtfs-settings.php';
	require_once __DIR__ . '/class-rtfs-strings.php';
	require_once __DIR__ . '/class-rtfs-app.php';
	RTFS_Routes::init();
	RTFS_Rest::init();
	RTFS_Settings::init();
	add_filter( 'woocommerce_email_enabled_new_order', array( 'RTFS_Sales', 'no_new_order_mail' ), 10, 2 );
	// When the shop switches between Fair and Shop mode: queued scans keep the mode they were made in (0.7.6).
	add_action( 'update_option_' . RTFS_Sales::ORDER_OPTION, array( 'RTFS_Sales', 'mode_changed' ), 10, 2 );
	add_action( 'add_option_' . RTFS_Sales::ORDER_OPTION, array( 'RTFS_Sales', 'mode_added' ), 10, 2 );
	// A sale and its undo change what is for sale: the next look at Discogs is a new one (0.7.7).
	add_action( 'rtfs_after_sell', array( 'RTFS_Discogs', 'forget' ) );
	add_action( 'rtfs_after_undo', array( 'RTFS_Discogs', 'forget' ) );
	do_action( 'rtfs_loaded' );
}
add_action( 'plugins_loaded', 'rtfs_boot', 20 );

function rtfs_notice_missing_requirements() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'RecordToko Fair/Shop Scan needs WooCommerce and its QR and PDF libraries. Reinstall RecordToko from wordpress.org.', 'recordtoko' ) . '</p></div>';
}
