<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Schedules and runs the recurring sync jobs (order poll + daily reconcile)
 * via Action Scheduler, which ships with WooCommerce.
 */
class RecordToko_Sync_Scheduler {
    const POLL_HOOK      = 'recordtoko_poll_orders';
    const RECONCILE_HOOK = 'recordtoko_reconcile';
    const GROUP          = 'recordtoko';

    public static function init(): void {
        // Handlers are registered unconditionally: Action Scheduler may run
        // them in requests where is_admin() is false (same rule as the
        // import batch hook in class-admin.php).
        add_action( self::POLL_HOOK, array( __CLASS__, 'run_poll' ) );
        add_action( self::RECONCILE_HOOK, array( __CLASS__, 'run_reconcile' ) );
        add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
    }

    /** Single source of truth for the sync settings and their defaults. */
    public static function sync_settings(): array {
        return wp_parse_args(
            (array) get_option( 'recordtoko_sync_settings', array() ),
            array(
                'practice'     => '1', // practice mode ON by default: log everything, write nothing.
                'enabled_pull' => '1', // Discogs -> shop (orders + reconcile)
                'enabled_push' => '1', // shop -> Discogs (pause listing on sale)
                'price_push'   => '0', // shop price changes -> Discogs (off: price rules lead)
                'delete_mode'  => '0', // '1' = delete listing on shop sale instead of Draft
                'interval'     => 5,   // poll interval in minutes
            )
        );
    }

    /** (Re)schedules the recurring jobs; runs on every init, cheap when nothing changed. */
    public static function ensure_scheduled(): void {
        if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
            return;
        }
        $s       = self::sync_settings();
        $token   = (string) get_option( 'recordtoko_token', '' );
        $enabled = '' !== $token && ( '1' === $s['enabled_pull'] || '1' === $s['enabled_push'] );
        if ( ! $enabled ) {
            self::unschedule();
            return;
        }
        $interval = max( 5, (int) $s['interval'] ) * MINUTE_IN_SECONDS;
        if ( (int) get_option( 'recordtoko_sync_interval_applied', 0 ) !== $interval ) {
            as_unschedule_all_actions( self::POLL_HOOK, array(), self::GROUP );
            update_option( 'recordtoko_sync_interval_applied', $interval, false );
        }
        if ( false === as_has_scheduled_action( self::POLL_HOOK, array(), self::GROUP ) ) {
            as_schedule_recurring_action( time() + $interval, $interval, self::POLL_HOOK, array(), self::GROUP, true );
        }
        if ( false === as_has_scheduled_action( self::RECONCILE_HOOK, array(), self::GROUP ) ) {
            as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::RECONCILE_HOOK, array(), self::GROUP, true );
        }
    }

    public static function unschedule(): void {
        if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
            return;
        }
        as_unschedule_all_actions( self::POLL_HOOK, array(), self::GROUP );
        as_unschedule_all_actions( self::RECONCILE_HOOK, array(), self::GROUP );
        delete_option( 'recordtoko_sync_interval_applied' );
    }

    /** One poll round: fetch new Discogs orders, apply stock changes. */
    public static function run_poll(): void {
        $s = self::sync_settings();
        if ( '1' !== $s['enabled_pull'] ) {
            return;
        }
        $c = recordtoko_container();
        RecordToko_Order_Listener::$suppress = true; // our own stock writes must not echo back to Discogs
        try {
            $events = $c['poller']->run();
            if ( ! empty( $events ) ) {
                $c['sync_engine']->applyAll( $events );
            }
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Order poll failed: ' . $e->getMessage() );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }

    /** Daily full reconciliation between the Discogs inventory and shop stock. */
    public static function run_reconcile(): void {
        $s = self::sync_settings();
        if ( '1' !== $s['enabled_pull'] ) {
            return;
        }
        $c = recordtoko_container();
        RecordToko_Order_Listener::$suppress = true;
        try {
            $state    = $c['sync_state'];
            $username = (string) $state->get( 'username' );
            if ( '' === $username ) {
                $username = (string) ( $c['client']->getIdentity()['username'] ?? '' );
                if ( '' !== $username ) {
                    $state->set( 'username', $username );
                }
            }
            if ( '' === $username ) {
                $c['logger']->log( '-', 'sync-error', 'Reconcile skipped: could not determine the Discogs username.' );
                return;
            }
            $c['reconciler']->run( $username );
            $state->set( 'last_reconcile', gmdate( 'c' ) );
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Reconcile failed: ' . $e->getMessage() );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }
}
