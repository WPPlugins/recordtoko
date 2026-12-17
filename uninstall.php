<?php
/**
 * Uninstall cleanup for RecordToko: removes the plugin's settings and state,
 * including the stored Discogs access token, the price rule, import
 * bookkeeping, the release cache (transients) and the change-log table.
 *
 * Imported WooCommerce products are intentionally left in place — they
 * belong to the shop owner — and so is what RecordToko stored with them:
 * the Discogs details (release, conditions, catalogue number, purchase
 * price, Discogs link) together with the sync counters that belong to that
 * link (open shop sales, last read quantity), and the markers on shop order
 * lines that say a sale was counted. They are one unit: after a reinstall
 * the plugin carries on from them instead of counting old sales again or
 * putting sold copies back on sale. Only the review flags of the 0.6.0
 * update repair go, because the log lines they point to are dropped.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes RecordToko data for the current site.
 */
function recordtoko_uninstall_site() {
	global $wpdb;

	$options = array(
		'recordtoko_token',
		'recordtoko_site_address',
		'recordtoko_price_rule',
		'recordtoko_pending_import',
		'recordtoko_import_total',
		'recordtoko_import_started',
		'recordtoko_import_batches_expected',
		'recordtoko_import_batches_done',
		'recordtoko_import_created',
		'recordtoko_db_version',
		'recordtoko_sync_settings',
		'recordtoko_sync_state',
		'recordtoko_sync_interval_applied',
		'recordtoko_vat_settings',
		'recordtoko_margin_carryover',
		'recordtoko_listen_tab',
		'recordtoko_snapshots',
		'recordtoko_import_high_water',
		'recordtoko_auto_import_skip',
		'recordtoko_first_read_repair',
		'recordtoko_first_read_repair_lock',
		'recordtoko_legacy_lines_marked',
		'recordtoko_legacy_lines_running',
		'recordtoko_auto_import_retry',
		'recordtoko_auto_import_failures',
		'recordtoko_removed_open',
		'recordtoko_removed_for_sale',
		'recordtoko_relink_flags',
		'recordtoko_import_high_water_before',
		'recordtoko_auto_import_lock',
		'recordtoko_fair_scan',
		'recordtoko_fair_scan_used',
		'recordtoko_token_autoload_off',
		'recordtoko_reconcile_run',
		'recordtoko_reconcile_lock',
		'recordtoko_orders_lock',
		'recordtoko_round_lock',
		'recordtoko_fetch_now',
		'recordtoko_format_fill_cursor',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// The 0.6.0 repair's review flags point at change-log lines, and the log is dropped below.
	delete_post_meta_by_key( '_recordtoko_repair_review' );
	delete_post_meta_by_key( '_recordtoko_repair_seen' );

	// Fair/Shop Scan data, unless the separate "RecordToko Fair Scan" plugin is still
	// installed: it shares these settings, its scan log and the sticker marks.
	if ( ! file_exists( WP_PLUGIN_DIR . '/recordtoko-fairscan/recordtoko-fairscan.php' ) ) {
		foreach ( array( 'rtfs_record_order', 'rtfs_scan_log', 'rtfs_rewrite_version', '_rtfs_lock', 'rtfs_app_slug', 'rtfs_app_slug_previous' ) as $option ) {
			delete_option( $option );
		}
		delete_post_meta_by_key( '_rtfs_sticker_printed' );
		delete_metadata( 'user', 0, 'rtfs_locale', '', true );
	}
	// The price on the stickers (0.7.1) and what else is on them (0.8.2) are the
	// module's own; the separate plugin never reads them.
	delete_option( 'rtfs_sticker_price' );
	delete_option( 'rtfs_sticker_layout' );
	// So are the shop addresses stickers were printed under, when the shop
	// switched between Fair and Shop mode, and the latest scans that changed
	// a product's stock (all 0.7.6).
	delete_option( 'rtfs_home_history' );
	delete_option( 'rtfs_record_order_log' );
	delete_post_meta_by_key( '_rtfs_scans' );
	delete_post_meta_by_key( '_rtfs_sticker_price' );

	// The parts of a daily reconciliation in progress (one option per inventory page).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", 'recordtoko\\_reconcile\\_part\\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, core options table.

	// Other caches and counters (value and timeout rows): Discogs orders, price
	// suggestions, release search, the Fair/Shop Scan brake and its look at Discogs,
	// the Import tab's count for "Fill the format" (both 0.7.7).
	foreach ( array( 'recordtoko\\_orders\\_cache', 'recordtoko\\_orders\\_soon', 'recordtoko\\_pricesug\\_%', 'recordtoko\\_search\\_%', 'rtfs\\_brake\\_%', 'rtfs\\_dc\\_%', 'recordtoko\\_format\\_fill\\_count' ) as $pattern ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\\_transient\\_' . $pattern, '\\_transient\\_timeout\\_' . $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, core options table.
	}

	// Release-cache transients (both the value and the timeout rows).
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_recordtoko\\_release\\_%' OR option_name LIKE '\\_transient\\_timeout\\_recordtoko\\_release\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- fixed literal pattern on core options table; uninstall context.

	// Pending/recurring background jobs (Action Scheduler ships with WooCommerce,
	// which may already be deactivated during uninstall — hence the guard).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'recordtoko' );
	}
	// The daily clean-up of the Fair/Shop Scan log (WP-cron, 0.7.6).
	wp_clear_scheduled_hook( 'rtfs_prune_scan_log' );

	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}recordtoko_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own plugin table, uninstall context.
}

if ( is_multisite() ) {
	$recordtoko_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $recordtoko_site_ids as $recordtoko_site_id ) {
		switch_to_blog( (int) $recordtoko_site_id );
		recordtoko_uninstall_site();
		restore_current_blog();
	}
} else {
	recordtoko_uninstall_site();
}
