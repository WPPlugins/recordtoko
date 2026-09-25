<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Schedules and runs the recurring sync jobs (order poll + daily reconcile)
 * via Action Scheduler, which ships with WooCommerce.
 */
class RecordToko_Sync_Scheduler {
    const POLL_HOOK      = 'recordtoko_poll_orders';
    const RECONCILE_HOOK = 'recordtoko_reconcile';
    const SNAPSHOT_HOOK  = 'recordtoko_snapshot';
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
        $stored = (array) get_option( 'recordtoko_sync_settings', array() );
        // 0.5.0 split practice mode per direction. Installs from before that
        // inherit their old single switch, so an update never changes behaviour.
        if ( ! isset( $stored['practice_pull'] ) ) {
            $stored['practice_pull'] = isset( $stored['practice'] ) ? (string) $stored['practice'] : '1';
        }
        return wp_parse_args(
            $stored,
            array(
                'practice'      => '1', // Discogs writes: log only (ON by default)
                'practice_pull' => '1', // shop stock changes from Discogs: log only (ON by default)
                'enabled_pull' => '1', // Discogs -> shop (orders + reconcile)
                'enabled_push' => '1', // shop -> Discogs (pause listing on sale)
                'price_push'   => '0', // shop price changes -> Discogs (off: price rules lead)
                'delete_mode'  => '0', // '1' = delete listing on shop sale instead of Draft
                'offline_sold_out' => '0', // '1' = Draft/Expired on Discogs counts as sold out in the shop (deleted listings always do)
                'auto_import'  => '0', // '1' = the daily reconcile adds new Discogs listings to the shop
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
        // Daily restore point, scheduled an hour before the reconcile so the
        // snapshot shows the state the reconcile started from.
        if ( false === as_has_scheduled_action( self::SNAPSHOT_HOOK, array(), self::GROUP ) ) {
            as_schedule_recurring_action( time() + DAY_IN_SECONDS - HOUR_IN_SECONDS, DAY_IN_SECONDS, self::SNAPSHOT_HOOK, array(), self::GROUP, true );
        }
    }

    public static function unschedule(): void {
        if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
            return;
        }
        as_unschedule_all_actions( self::POLL_HOOK, array(), self::GROUP );
        as_unschedule_all_actions( self::RECONCILE_HOOK, array(), self::GROUP );
        as_unschedule_all_actions( self::SNAPSHOT_HOOK, array(), self::GROUP );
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
            // The username belongs to the token it was looked up with: a new token may
            // be another Discogs account, whose public inventory must never be read as ours.
            $username  = (string) $state->get( 'username' );
            $token_tag = substr( md5( (string) get_option( 'recordtoko_token', '' ) ), 0, 12 );
            if ( '' !== $username && $token_tag !== (string) $state->get( 'username_for' ) ) {
                $username = '';
            }
            if ( '' === $username ) {
                $username = (string) ( $c['client']->getIdentity()['username'] ?? '' );
                if ( '' !== $username ) {
                    $state->set( 'username', $username );
                    $state->set( 'username_for', $token_tag );
                }
            }
            if ( '' === $username ) {
                $c['logger']->log( '-', 'sync-error', 'Reconcile skipped: could not determine the Discogs username.' );
                return;
            }
            $summary = $c['reconciler']->run( $username );
            $state->set( 'last_reconcile', gmdate( 'c' ) );
            $state->set( 'shop_sold_open', (string) (int) ( $summary['shop_sold_open'] ?? 0 ) );
            // Missing-listing pass (0.5.1): 'brake' = unusually many linked
            // listings were missing from the inventory, so the run changed
            // nothing (admin notice until the next clean run); 'gone' = how
            // many listings Discogs confirmed deleted (shown on the Sync tab).
            $state->set( 'reconcile_brake', ! empty( $summary['brake'] ) ? '1' : '0' );
            $state->set( 'reconcile_gone', (string) (int) ( $summary['gone'] ?? 0 ) );
            // Not after a brake: an inventory that looks wrong is no base for adding records.
            if ( '1' === $s['auto_import'] && empty( $summary['brake'] ) ) {
                RecordToko_Auto_Import::run( $c, '1' === $s['practice_pull'], $username );
            }
        } catch ( \Throwable $e ) {
            $c['logger']->log( '-', 'sync-error', 'Reconcile failed: ' . $e->getMessage() );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }
}
