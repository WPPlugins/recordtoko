<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Writes change-log entries into {$wpdb->prefix}recordtoko_log.
 */
class RecordToko_WP_Change_Logger implements \RecordToko\ChangeLogger {
    public function log( string $sku, string $action, string $detail ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own plugin log table; $wpdb->insert with format specifiers is the intended API for it.
        $wpdb->insert(
            $wpdb->prefix . 'recordtoko_log',
            array(
                'time'   => current_time( 'mysql' ),
                'sku'    => $sku,
                'action' => $action,
                'detail' => $detail,
            ),
            array( '%s', '%s', '%s', '%s' )
        );
    }
}
