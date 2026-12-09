<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Writes change-log entries into {$wpdb->prefix}recordtoko_log, and prunes
 * the old ones once a day (0.7.6).
 */
class RecordToko_WP_Change_Logger implements \RecordToko\ChangeLogger {
    /** Days a log line is kept; the filter 'recordtoko_log_keep_days' can change it (30 at least). */
    const KEEP_DAYS = 180;

    /**
     * Log actions the plugin reads back as data, so they are kept for good:
     * 'create' (an import's new product: the import high-water mark),
     * 'create-listing' (a listing made from the shop: the skip list of the
     * automatic import and the first read), 'reconcile-init' and the 0.6.0
     * repair's 'migration-fix' / 'migration-review'.
     */
    const KEEP_ACTIONS = array( 'create', 'create-listing', 'reconcile-init', 'migration-fix', 'migration-review' );

    /** Rows one DELETE removes; a big backlog goes in several, at most PRUNE_ROUNDS. */
    const PRUNE_BATCH  = 5000;
    const PRUNE_ROUNDS = 20;

    public static function init(): void {
        // Housekeeping with the daily restore point, which is scheduled whenever any sync is on.
        add_action( RecordToko_Sync_Scheduler::SNAPSHOT_HOOK, array( __CLASS__, 'prune' ), 20 );
    }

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

    /**
     * Deletes log lines older than the keep period, except KEEP_ACTIONS.
     * Nothing goes before the 0.6.0 repair is done: it reads every line
     * after a record's first read to decide whether anything happened to it.
     * One line in the log says how many went. Returns that number.
     */
    public static function prune(): int {
        if ( false === get_option( RecordToko_Upgrade::FIRST_READ_REPAIR, false ) ) {
            return 0;
        }
        global $wpdb;
        $days   = max( 30, (int) apply_filters( 'recordtoko_log_keep_days', self::KEEP_DAYS ) );
        $cutoff = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ); // the time column is site-local (current_time( 'mysql' ))
        $keep   = implode( ', ', array_fill( 0, count( self::KEEP_ACTIONS ), '%s' ) );
        $total  = 0;
        for ( $round = 0; $round < self::PRUNE_ROUNDS; $round++ ) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own plugin table built from $wpdb->prefix; the NOT IN() list is a fixed-length series of %s placeholders; all values go through $wpdb->prepare(), one array with the cutoff, every kept action and the batch size, which the sniff cannot count.
            $deleted = (int) $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->prefix}recordtoko_log WHERE time < %s AND action NOT IN ({$keep}) LIMIT %d",
                    array_merge( array( $cutoff ), self::KEEP_ACTIONS, array( self::PRUNE_BATCH ) )
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $total += max( 0, $deleted );
            if ( $deleted < self::PRUNE_BATCH ) {
                break;
            }
        }
        if ( $total > 0 ) {
            ( new self() )->log( '-', 'log-pruned', sprintf( '%d log lines older than %d days removed', $total, $days ) );
        }
        return $total;
    }
}
