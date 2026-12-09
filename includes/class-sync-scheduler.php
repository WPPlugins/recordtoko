<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Schedules and runs the recurring sync jobs (order poll + daily reconcile)
 * via Action Scheduler, which ships with WooCommerce.
 */
class RecordToko_Sync_Scheduler {
    const POLL_HOOK      = 'recordtoko_poll_orders';
    const RECONCILE_HOOK = 'recordtoko_reconcile';
    /** The next portion of a daily reconciliation that did not fit in one (0.7.6). */
    const RECONCILE_MORE_HOOK = 'recordtoko_reconcile_more';
    const SNAPSHOT_HOOK  = 'recordtoko_snapshot';
    /** One listing checked right away: a record restored from the trash (0.7.6). */
    const CHECK_HOOK     = 'recordtoko_check_listing';
    const GROUP          = 'recordtoko';
    /**
     * Seconds of work in one portion of the daily reconciliation (0.7.6): as
     * long as Action Scheduler gives one batch of jobs by default. With a
     * Discogs rate-limit pause on top a portion stays far below the 300
     * seconds after which Action Scheduler counts a job as failed and lets
     * other jobs run beside it.
     */
    const PORTION_SECONDS = 30;
    /** Share of PHP's memory limit at which a portion ends; from half of it the object cache is emptied first. */
    const PORTION_MEMORY = 0.7;
    /** Hours after which a reconciliation that has not finished is given up (a portion died); the next daily run starts over. */
    const RUN_MAX_HOURS = 12;
    /** One reconciliation at a time (0.7.6); see lock(). */
    const LOCK = 'recordtoko_reconcile_lock';
    /** Seconds after which the lock counts as left behind by a portion that died. */
    const LOCK_TTL = 1800;
    /** One order check at a time (0.7.6); see apply_new_orders(). */
    const ORDERS_LOCK = 'recordtoko_orders_lock';
    /**
     * Seconds after which the order-check lock counts as left behind by a
     * check that died: twice the 300 seconds Action Scheduler gives a job, so
     * a check still reading is never taken over, and one that died holds up
     * two 5-minute polls at most.
     */
    const ORDERS_LOCK_TTL = 600;

    /** @var string this request's reconcile lock, '' when it holds none */
    private static $lock_token = '';

    public static function init(): void {
        // Handlers are registered unconditionally: Action Scheduler may run
        // them in requests where is_admin() is false (same rule as the
        // import batch hook in class-admin.php).
        add_action( self::POLL_HOOK, array( __CLASS__, 'run_poll' ) );
        add_action( self::RECONCILE_HOOK, array( __CLASS__, 'run_reconcile' ) );
        add_action( self::RECONCILE_MORE_HOOK, array( __CLASS__, 'run_reconcile_more' ) );
        add_action( self::CHECK_HOOK, array( __CLASS__, 'run_listing_check' ) );
        add_action( 'untrashed_post', array( __CLASS__, 'on_product_restored' ) );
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
                'price_follow' => '0', // '1' = the daily reconcile applies the price rule to a changed Discogs price (0.7.6)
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
        $token   = (string) get_option( 'recordtoko_token', '' );
        $s       = '' !== $token ? self::sync_settings() : array();
        $enabled = '' !== $token && ( '1' === $s['enabled_pull'] || '1' === $s['enabled_push'] );
        if ( ! $enabled ) {
            // The interval option exists while jobs of ours may be scheduled
            // (unschedule() drops it once they are all gone), so a shop without
            // a token does not search the Action Scheduler tables on every page view (beheer-9).
            if ( false !== get_option( 'recordtoko_sync_interval_applied', false ) ) {
                self::unschedule();
            }
            return;
        }
        $interval = max( 5, (int) $s['interval'] ) * MINUTE_IN_SECONDS;
        if ( (int) get_option( 'recordtoko_sync_interval_applied', 0 ) !== $interval ) {
            // Cancels the waiting poll only. One that is running right now
            // schedules its next run with the old interval when it ends, so
            // the new interval counts as applied only once a poll is
            // scheduled with it below; until then each page view tries again (gap2.3-7).
            as_unschedule_all_actions( self::POLL_HOOK, array(), self::GROUP );
        }
        if ( false === as_has_scheduled_action( self::POLL_HOOK, array(), self::GROUP )
            && as_schedule_recurring_action( time() + $interval, $interval, self::POLL_HOOK, array(), self::GROUP, true ) ) {
            update_option( 'recordtoko_sync_interval_applied', $interval, false );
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

    /**
     * The seller saved the sync settings (Sync tab). "Discogs → shop"
     * switched back on (0.7.6): the next order check replays the Discogs
     * orders placed meanwhile — right for every record that was in the shop
     * — and a full reconciliation is queued right away, so a record imported
     * during the pause, whose quantity may count such a sale already, gets
     * that copy back within minutes instead of a day.
     */
    public static function settings_saved( array $before, array $after ): void {
        if ( '1' === (string) ( $before['enabled_pull'] ?? '1' ) || '1' !== (string) ( $after['enabled_pull'] ?? '1' ) ) {
            return;
        }
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return;
        }
        self::queue_fresh_run();
        recordtoko_container()['logger']->log( '-', 'sync-attention', 'Discogs → shop switched on again: the Discogs orders placed meanwhile are applied with the next order check, and a full reconciliation is queued to check every record against Discogs' );
    }

    /**
     * A product was restored from the trash (0.7.6). While it was there its
     * Discogs listing may have sold (the sale was counted on it, see
     * SyncEngine) or been deleted, yet the restore puts it back for sale in
     * the shop as it was. Its listing is checked right away, in the
     * background, instead of at the next daily run.
     */
    public static function on_product_restored( $post_id ): void {
        $post_id = (int) $post_id;
        if ( 'product' !== get_post_type( $post_id ) ) {
            return;
        }
        $listing_id = (int) get_post_meta( $post_id, '_recordtoko_listing_id', true );
        if ( $listing_id <= 0 ) {
            return;
        }
        $s      = self::sync_settings();
        $logger = recordtoko_container()['logger'];
        if ( '1' !== $s['enabled_pull'] || '' === (string) get_option( 'recordtoko_token', '' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
            $logger->log( 'RTK-' . $listing_id, 'sync-attention', sprintf( 'record restored from the trash — check its Discogs listing %d before selling it, as it may have sold there meanwhile (Discogs → shop is off)', $listing_id ) );
            return;
        }
        if ( ! as_has_scheduled_action( self::CHECK_HOOK, array( $listing_id ), self::GROUP ) ) {
            as_enqueue_async_action( self::CHECK_HOOK, array( $listing_id ), self::GROUP );
        }
        $logger->log( 'RTK-' . $listing_id, 'sync-attention', sprintf( 'record restored from the trash — its Discogs listing %d is checked right away, as it may have sold there meanwhile', $listing_id ) );
    }

    /**
     * Checks one listing against Discogs (queued by on_product_restored()).
     * Like the daily run, the new Discogs orders come in first, so a sale
     * made since the last order poll is booked before the listing is read.
     */
    public static function run_listing_check( $listing_id ): void {
        $listing_id = (int) $listing_id;
        $s          = self::sync_settings();
        if ( '1' !== $s['enabled_pull'] || $listing_id <= 0 ) {
            return;
        }
        $c = recordtoko_container();
        RecordToko_Order_Listener::$suppress = true;
        try {
            try {
                $not_applied = self::apply_new_orders( $c );
                if ( null === $not_applied ) {
                    throw new \RuntimeException( 'another order check is reading them right now' );
                }
            } catch ( \Throwable $e ) {
                $c['logger']->log( 'RTK-' . $listing_id, 'reconcile-attention', sprintf( 'listing %d could not be checked right away (the new Discogs orders could not be read first: %s) — the daily reconciliation checks it', $listing_id, $e->getMessage() ) );
                return;
            }
            if ( in_array( $listing_id, $not_applied, true ) ) {
                $c['logger']->log( 'RTK-' . $listing_id, 'reconcile-attention', sprintf( 'listing %d could not be checked right away (a Discogs sale of it could not be applied in the shop first) — the daily reconciliation checks it', $listing_id ) );
                return;
            }
            $c['reconciler']->checkOne( $listing_id );
        } catch ( \Throwable $e ) {
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-error', sprintf( 'Check of listing %d failed: %s — the daily reconciliation checks it', $listing_id, $e->getMessage() ) );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }

    public static function unschedule(): void {
        if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
            return;
        }
        $hooks = array( self::POLL_HOOK, self::RECONCILE_HOOK, self::RECONCILE_MORE_HOOK, self::SNAPSHOT_HOOK );
        foreach ( $hooks as $hook ) {
            as_unschedule_all_actions( $hook, array(), self::GROUP );
        }
        // Only waiting jobs are cancelled: one that is running right now
        // schedules its next run when it ends. The interval option stays
        // until that one is cancelled too, so ensure_scheduled() comes back for it.
        foreach ( $hooks as $hook ) {
            if ( false !== as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
                return;
            }
        }
        delete_option( 'recordtoko_sync_interval_applied' );
    }

    /**
     * One poll round: fetch new Discogs orders, apply stock changes. With the
     * automatic import on, then the quick check for new Discogs listings
     * (0.6.2) — after the orders, so a record sold on Discogs a moment ago is
     * settled first, and in its own error handling, so a failure there never
     * reads as a failed order poll.
     *
     * Whose orders they are is settled first (0.7.6): a token that is not
     * looked up yet is, and while a token of another Discogs account waits
     * for the seller, nothing is read (the admin notice says so).
     */
    public static function run_poll(): void {
        $s = self::sync_settings();
        if ( '1' !== $s['enabled_pull'] ) {
            return;
        }
        $c = recordtoko_container();
        if ( '' !== self::account_pending( $c ) ) {
            return;
        }
        RecordToko_Order_Listener::$suppress = true; // our own stock writes must not echo back to Discogs
        try {
            try {
                // Cached after the first lookup (one identity call), so the Sync tab
                // shows the Discogs user from the first order check on.
                $username = self::discogs_username( $c );
                if ( '' !== self::account_pending( $c ) ) {
                    return;
                }
                if ( null === self::apply_new_orders( $c ) ) {
                    return; // another check is reading the orders right now: the next poll carries on
                }
                self::token_state( $c )->reached();
            } catch ( \Throwable $e ) {
                self::note_refusal( $c, $e );
                $c['logger']->log( '-', 'sync-error', 'Order poll failed: ' . $e->getMessage() );
                return; // Discogs is not answering: the quick check waits for the next poll
            }
            try {
                // Before the quick check for new listings: a sold listing back for sale
                // after a cancelled order is linked to its record, not imported again.
                $c['cancelled_orders']->run();
            } catch ( \Throwable $e ) {
                $c['logger']->log( '-', 'sync-error', 'Check of cancelled Discogs orders failed: ' . $e->getMessage() . ' — tried again with the next poll' );
            }
            if ( '1' === $s['auto_import'] ) {
                RecordToko_Auto_Import::run_quick( $c, '1' === $s['practice_pull'], $username );
            }
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }

    /**
     * Fetches the Discogs orders since the last poll and applies their sales
     * to the shop, one order at a time (0.7.6): the poller marks an order as
     * seen only once its sales are applied, and keeps a sale the engine could
     * not apply for the next check.
     *
     * One order check at a time (0.7.6): the poll, the daily run and the
     * check of a restored record all bring the new orders in, and two of
     * them side by side (more than one Action Scheduler runner) would read
     * the same orders from the same place and apply each sale twice.
     *
     * @return int[]|null listings whose Discogs sale could not be applied this
     *                    time; null when another order check is running (nothing read)
     */
    private static function apply_new_orders( array $c ): ?array {
        $token = self::claim( self::ORDERS_LOCK, self::ORDERS_LOCK_TTL );
        if ( '' === $token ) {
            return null;
        }
        try {
            $failed = array();
            $c['poller']->run(
                static function ( array $events ) use ( $c, &$failed ): array {
                    $not = (array) ( $c['sync_engine']->applyAll( $events )['failed'] ?? array() );
                    foreach ( $not as $event ) {
                        $failed[ (int) ( $event['listing_id'] ?? 0 ) ] = true;
                    }
                    return $not;
                }
            );
            return array_keys( $failed );
        } finally {
            self::release( self::ORDERS_LOCK, $token );
        }
    }

    /**
     * The Discogs username of the stored token, looked up once and kept. The
     * username belongs to the token it was looked up with: a new token may be
     * another Discogs account, whose public inventory must never be read as
     * ours. '' when Discogs does not say.
     */
    private static function discogs_username( array $c ): string {
        $token_tag = \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) );
        $username  = self::token_state( $c )->username( $token_tag );
        if ( '' === $username ) {
            $username = (string) ( $c['client']->getIdentity()['username'] ?? '' );
            if ( '' !== $username ) {
                self::account_seen( $c, $username, $token_tag );
            }
        }
        return $username;
    }

    /**
     * Discogs says the token belongs to $username. A token of another account
     * than the one the shop's records are linked to waits for the seller: one
     * log line, the admin notice, and from here on no call that touches either
     * account (gap2.3-2).
     */
    private static function account_seen( array $c, string $username, string $token_tag ): void {
        $tokens = self::token_state( $c );
        if ( 'changed' !== $tokens->observe( $username, $token_tag ) ) {
            return;
        }
        $c['logger']->log( '-', 'sync-attention', sprintf(
            'The Discogs token belongs to user %s, but your records are linked to listings of %s — syncing and every Discogs call for your shop are paused until you confirm the change on the Sync tab or put the old token back',
            $username,
            $tokens->account()
        ) );
        self::guard_client( $c['client'], $c['sync_state'] );
    }

    /** The other Discogs account the stored token belongs to, while the seller has not confirmed it; '' when none. */
    private static function account_pending( array $c ): string {
        return self::token_state( $c )->pending( \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) ) );
    }

    /**
     * Pauses every call of $client that touches a seller's account while a
     * token of another Discogs account waits for the seller (the container
     * calls this for the client it builds).
     */
    public static function guard_client( \RecordToko\DiscogsClient $client, \RecordToko\SyncStateStore $state ): void {
        $tag = \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) );
        if ( '' === ( new \RecordToko\TokenState( $state ) )->pending( $tag ) ) {
            return;
        }
        $client->pauseAccountCalls( __( 'RecordToko is paused: your Discogs token belongs to another Discogs account than the one your records are linked to. Confirm the change on the Sync tab, or put the old token back on the Settings tab.', 'recordtoko' ) );
    }

    /**
     * The account change waiting for the seller, for the admin notice:
     * array( new account, the shop's account ), or an empty array.
     *
     * @return array{0?:string,1?:string}
     */
    public static function account_change(): array {
        $tokens = new \RecordToko\TokenState( new RecordToko_Sync_State_Store() );
        $new    = $tokens->pending( \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) ) );
        return '' === $new ? array() : array( $new, $tokens->account() );
    }

    /**
     * The seller confirms that the shop now sells from the account of the
     * stored token, as named in the notice ($account). Returns false when
     * that is not the change waiting (an old link, or the token changed since).
     */
    public static function confirm_account( string $account ): bool {
        $c       = recordtoko_container();
        $tokens  = self::token_state( $c );
        $tag     = \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) );
        $pending = $tokens->pending( $tag );
        if ( '' === $pending || strtolower( $pending ) !== strtolower( $account ) ) {
            return false;
        }
        $old = $tokens->account();
        $tokens->confirm( $tag, gmdate( 'c' ) );
        $c['logger']->log( '-', 'sync-attention', sprintf(
            'Discogs account change confirmed: RecordToko now syncs with Discogs user %s (was %s); its orders count from now on — import its inventory on the Import tab',
            $pending,
            $old
        ) );
        return true;
    }

    /** The Discogs user of the stored token, as last looked up; '' when not known (Settings tab). */
    public static function token_username(): string {
        $tag = \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) );
        return ( new \RecordToko\TokenState( new RecordToko_Sync_State_Store() ) )->username( $tag );
    }

    /**
     * HTTP status Discogs refused the stored token with on a sync call (401/403);
     * 0 when it did not, or when the token has changed since.
     */
    public static function token_refused(): int {
        $tag = \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) );
        return ( new \RecordToko\TokenState( new RecordToko_Sync_State_Store() ) )->refusedStatus( $tag );
    }

    /**
     * Checks a token with Discogs before it is saved (Settings tab): one
     * identity request, no retries, so a slow Discogs never holds up the page.
     *
     * @return array{result:string,username:string,status:int,error:string}
     *         result 'ok' (Discogs knows the token), 'refused' (HTTP 401/403)
     *         or 'unknown' (no clear answer: the token cannot be judged)
     */
    public static function check_token( string $token ): array {
        $client = new \RecordToko\DiscogsClient( new RecordToko_WP_Transport(), $token, self::user_agent() );
        try {
            $identity = $client->checkToken();
        } catch ( \RecordToko\AuthException $e ) {
            return array( 'result' => 'refused', 'username' => '', 'status' => (int) $e->getCode(), 'error' => $e->getMessage() );
        } catch ( \RuntimeException $e ) {
            return array( 'result' => 'unknown', 'username' => '', 'status' => 0, 'error' => $e->getMessage() );
        }
        $username = (string) ( $identity['username'] ?? '' );
        if ( '' === $username ) {
            return array( 'result' => 'unknown', 'username' => '', 'status' => 0, 'error' => __( 'Discogs did not say which user the token belongs to', 'recordtoko' ) );
        }
        return array( 'result' => 'ok', 'username' => $username, 'status' => 200, 'error' => '' );
    }

    /**
     * A new token was saved. $username: the Discogs user it belongs to, when the
     * check on save found it; '' leaves the lookup to the next sync.
     */
    public static function token_saved( string $token, string $username ): void {
        $c = recordtoko_container();
        if ( '' !== $token && '' !== $username ) {
            self::account_seen( $c, $username, \RecordToko\TokenState::tag( $token ) );
            return;
        }
        self::token_state( $c )->forget(); // not known yet: the Sync tab must not keep showing the old token's user
    }

    /** The User-Agent Discogs asks every application to send. */
    public static function user_agent(): string {
        return 'RecordToko/' . RECORDTOKO_VERSION . ' +https://wordpress.org/plugins/recordtoko/';
    }

    private static function token_state( array $c ): \RecordToko\TokenState {
        return new \RecordToko\TokenState( $c['sync_state'] );
    }

    /** Discogs refused the token (401/403): kept for the admin notice until a call gets through. */
    private static function note_refusal( array $c, \Throwable $e ): void {
        if ( $e instanceof \RecordToko\AuthException ) {
            self::token_state( $c )->refused( (int) $e->getCode(), \RecordToko\TokenState::tag( (string) get_option( 'recordtoko_token', '' ) ) );
        }
    }

    /**
     * Queues a full reconcile right after a manual import that created
     * records (0.7.6). The export can be days old: a listing that sold on
     * Discogs since still reads For Sale in it, and an import never reads
     * Discogs live for a listing the shop never knew. The reconcile does, so
     * such a record is taken out of the shop now instead of at the next daily
     * run (in practice mode it is reported). Only when the reconcile would
     * run at all: sync from Discogs on and a token saved.
     *
     * @return bool true when a reconcile was queued
     */
    public static function reconcile_after_import( int $created ): bool {
        if ( $created <= 0 || ! function_exists( 'as_enqueue_async_action' ) ) {
            return false;
        }
        if ( '1' !== self::sync_settings()['enabled_pull'] || '' === (string) get_option( 'recordtoko_token', '' ) ) {
            return false;
        }
        self::queue_fresh_run();
        return true;
    }

    /**
     * Queues a full reconciliation that has to read every record (0.7.6):
     * after an import that created records, or Discogs → shop switched back
     * on. A run in progress carries on from where it is, past inventory
     * pages it read before those records were there, so the request is kept
     * in the sync state as well: when that run is done, a fresh one starts
     * from page 1 (see reconcile()). A run that begins after this covers it.
     */
    private static function queue_fresh_run(): void {
        recordtoko_container()['sync_state']->set( 'reconcile_again', '1' );
        as_enqueue_async_action( self::RECONCILE_HOOK, array(), self::GROUP );
    }

    /**
     * Daily full reconciliation between the Discogs inventory and shop stock.
     *
     * The new Discogs orders come in first (0.7.6): a Discogs sale made since
     * the last order poll is then booked before the inventory is read, so the
     * read never takes its drop in quantity for open shop sales the seller
     * settled on Discogs by hand, after which the poll would take the same
     * sale out of the shop again. When the orders cannot be read, the
     * reconcile waits for the next daily run; a listing whose sale could not
     * be applied is left alone until then. While another order check is
     * reading them, it is tried again in a few minutes (queue_retry()).
     *
     * In portions (0.7.6): a run does PORTION_SECONDS of work, or less when
     * memory runs short, and a run that is not done by then carries on in a
     * job of its own (run_reconcile_more()), where it stopped. A small shop's
     * run fits in one portion, as before. A run still in progress when this
     * daily job comes is carried on, not started again; when an import asked
     * for a fresh run meanwhile (queue_fresh_run()), one follows it.
     */
    public static function run_reconcile(): void {
        self::reconcile( false );
    }

    /** The next portion of a daily reconciliation in progress (0.7.6); nothing when none is. */
    public static function run_reconcile_more(): void {
        self::reconcile( true );
    }

    /** @param bool $more a continuation: carries on a run in progress, never starts one */
    private static function reconcile( bool $more ): void {
        $s       = self::sync_settings();
        $cursors = new RecordToko_Reconcile_Cursor_Store();
        if ( '1' !== $s['enabled_pull'] ) {
            if ( null !== $cursors->cursor() ) {
                $cursors->storeCursor( null ); // a run in progress stops with Discogs → shop
            }
            return;
        }
        $c = recordtoko_container();
        if ( ! self::lock() ) {
            // A continuation stays quiet: the portion running queues the next one itself.
            if ( ! $more ) {
                $c['logger']->log( '-', 'reconcile-attention', 'Reconcile skipped: another reconciliation is running right now' );
            }
            return;
        }
        $done = false; // the run read its last record in this portion
        RecordToko_Order_Listener::$suppress = true;
        try {
            $state    = $c['sync_state'];
            $username = self::discogs_username( $c );
            if ( '' === $username ) {
                $c['logger']->log( '-', 'sync-error', 'Reconcile skipped: could not determine the Discogs username.' );
                return;
            }
            $pending = self::account_pending( $c );
            if ( '' !== $pending ) {
                // Another account's inventory is no measure for records linked to this one.
                $c['logger']->log( '-', 'sync-skip', sprintf(
                    'Reconcile skipped: the token belongs to Discogs user %s, not to %s — confirm the change on the Sync tab or put the old token back',
                    $pending,
                    self::token_state( $c )->account()
                ) );
                return;
            }
            $cursor = self::run_in_progress( $c, $cursors, $username, $more );
            if ( null === $cursor ) {
                if ( $more ) {
                    return;
                }
                try {
                    $not_applied = self::apply_new_orders( $c );
                } catch ( \Throwable $e ) {
                    self::note_refusal( $c, $e );
                    $c['logger']->log( '-', 'sync-error', 'Reconcile skipped: the new Discogs orders could not be read first (' . $e->getMessage() . ') — tried again at the next daily run' );
                    return;
                }
                if ( null === $not_applied ) {
                    // As when they cannot be read: no run on an order book another check is still applying.
                    // That check ends within minutes, or its lock (left by one that died) is taken over
                    // after ORDERS_LOCK_TTL: the run is tried again then, not at the next daily run.
                    self::queue_retry();
                    $c['logger']->log( '-', 'reconcile-attention', 'Reconcile skipped: another order check is reading the new Discogs orders right now — tried again in a few minutes' );
                    return;
                }
                // A listing whose new Discogs sale could not be applied is left alone today: the
                // read would take its drop in quantity for open shop sales settled by hand.
                $state->set( 'reconcile_again', '0' ); // this run reads every record: it is the fresh run asked for
                $c['reconciler']->begin( $username, $not_applied, $cursors );
            }
            $summary = $c['reconciler']->carryOn( $cursors, self::portion_budget() );
            self::token_state( $c )->reached();
            if ( null === $summary ) {
                self::queue_next_portion();
                return;
            }
            $done = true;
            $state->set( 'last_reconcile', gmdate( 'c' ) );
            $state->set( 'shop_sold_open', (string) (int) ( $summary['shop_sold_open'] ?? 0 ) );
            // Missing-listing pass (0.5.1): 'brake' = unusually many linked
            // listings were missing from the inventory and Discogs did not
            // confirm the deletions, so the run changed nothing (admin notice
            // until a run without the brake; confirmed deletions are processed
            // in portions, 0.7.6); 'gone' = how many listings Discogs
            // confirmed deleted (shown on the Sync tab).
            $state->set( 'reconcile_brake', ! empty( $summary['brake'] ) ? '1' : '0' );
            $state->set( 'reconcile_gone', (string) (int) ( $summary['gone'] ?? 0 ) );
            // Listings linked to more than one product (0.7.6): admin notice until a run finds none.
            $state->set( 'shared_links', (string) (int) ( $summary['shared'] ?? 0 ) );
            // An inventory past the client's page cap was read in part (0.7.6): the Sync tab says so.
            $state->set( 'inventory_capped', (string) (int) ( $summary['capped'] ?? 0 ) );
            // Not after a brake: an inventory that looks wrong is no base for adding records.
            if ( '1' === $s['auto_import'] && empty( $summary['brake'] ) ) {
                RecordToko_Auto_Import::run( $c, '1' === $s['practice_pull'], $username );
            }
        } catch ( \Throwable $e ) {
            self::note_refusal( $c, $e );
            $cursors->storeCursor( null ); // aborted, as a run in one go: the next daily run starts over
            $c['logger']->log( '-', 'sync-error', 'Reconcile failed: ' . $e->getMessage() );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
            self::unlock();
        }
        if ( $done ) {
            self::queue_run_asked_for( $c['sync_state'] );
        }
    }

    /**
     * Queues the fresh run an import (or Discogs → shop switched on) asked
     * for during the run that is done now (0.7.6): one that reads every page.
     * Only once that run let go of its lock: a job queued before finds the
     * lock taken and stops, and the request with it. An import that asks
     * up to this moment is seen here; one after it finds the lock free.
     *
     * A full reconciliation that is due and still waiting (the import's own
     * job, queued behind this run's last portion) begins that fresh run
     * itself and clears the request then: a second one queued here would
     * read every page once more.
     */
    private static function queue_run_asked_for( \RecordToko\SyncStateStore $state ): void {
        if ( '1' !== $state->get( 'reconcile_again' ) ) {
            return;
        }
        $waiting = as_get_scheduled_actions( array( 'hook' => self::RECONCILE_HOOK, 'group' => self::GROUP, 'status' => 'pending', 'date' => time(), 'date_compare' => '<=', 'per_page' => 1 ), 'ids' );
        if ( ! empty( $waiting ) ) {
            return;
        }
        $state->set( 'reconcile_again', '0' );
        as_enqueue_async_action( self::RECONCILE_HOOK, array(), self::GROUP );
    }

    /** One reconciliation at a time (0.7.6); see claim(). A lock this request holds is never forgotten. */
    private static function lock(): bool {
        $token = self::claim( self::LOCK, self::LOCK_TTL );
        if ( '' === $token ) {
            return false;
        }
        self::$lock_token = $token;
        return true;
    }

    /** Releases the reconcile lock — only our own, never one a later portion took over. */
    private static function unlock(): void {
        self::release( self::LOCK, self::$lock_token );
        self::$lock_token = '';
    }

    /**
     * Takes the lock row $name (0.7.6). An INSERT IGNORE on the options table
     * is atomic; a lock older than $ttl seconds belongs to a job that died
     * and is taken over, as with the automatic import's lock.
     *
     * @return string the token that holds the lock, '' when another job holds it
     */
    private static function claim( string $name, int $ttl ): string {
        global $wpdb;
        $token = time() . '|' . bin2hex( random_bytes( 6 ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock row must bypass the options cache.
        $got = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            $token
        ) );
        if ( ! $got ) {
            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
            if ( time() - (int) $held < $ttl ) {
                return '';
            }
            $got = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $token,
                $name,
                $held
            ) );
        }
        // phpcs:enable
        return 1 === (int) $got ? $token : '';
    }

    /** Releases the lock row $name if $token still holds it: never one a later job took over. */
    private static function release( string $name, string $token ): void {
        global $wpdb;
        if ( '' === $token ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see claim().
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
        wp_cache_delete( $name, 'options' );
    }

    /**
     * The place of the run in progress, or null when there is none to carry
     * on. A run that has not finished RUN_MAX_HOURS after it began lost a
     * portion along the way (a fatal error, a host that ended the request):
     * it is reported and given up, and so is a run that read another Discogs
     * account than the token's now.
     */
    private static function run_in_progress( array $c, RecordToko_Reconcile_Cursor_Store $cursors, string $username, bool $more ): ?array {
        $cursor = $cursors->cursor();
        if ( null === $cursor ) {
            return null;
        }
        $hours = (int) floor( ( time() - (int) ( $cursor['started'] ?? 0 ) ) / HOUR_IN_SECONDS );
        $user  = (string) ( $cursor['user'] ?? '' );
        if ( $user !== $username ) {
            $why = sprintf( 'The reconciliation in progress read the Discogs inventory of %s, not of %s', $user, $username );
        } elseif ( $hours >= self::RUN_MAX_HOURS ) {
            $why = sprintf( 'The reconciliation that started %d hours ago did not finish (it stopped at %s)', $hours, self::where( $cursor ) );
        } else {
            return $cursor;
        }
        $cursors->storeCursor( null );
        $c['logger']->log( '-', 'sync-error', $why . ( $more ? ' — the next daily run starts over' : ' — a new one starts now' ) );
        return null;
    }

    /** Where a run stopped, for the log line. */
    private static function where( array $cursor ): string {
        switch ( (string) ( $cursor['phase'] ?? '' ) ) {
            case 'inventory':
                return sprintf( 'inventory page %d of %d', (int) ( $cursor['page'] ?? 0 ), (int) ( $cursor['pages'] ?? 0 ) );
            case 'missing':
                return 'the records missing from the inventory';
            default:
                return 'the follow-up of the records';
        }
    }

    /**
     * Tries the reconciliation again once the order-check lock may be taken
     * over (0.7.6), unless a reconciliation is due by then anyway (one queued,
     * a retry waiting, or the daily run itself).
     */
    private static function queue_retry(): void {
        $at     = time() + self::ORDERS_LOCK_TTL + 60;
        $queued = as_get_scheduled_actions( array( 'hook' => self::RECONCILE_HOOK, 'group' => self::GROUP, 'status' => 'pending', 'date' => $at, 'date_compare' => '<=', 'per_page' => 1 ), 'ids' );
        if ( empty( $queued ) ) {
            as_schedule_single_action( $at, self::RECONCILE_HOOK, array(), self::GROUP );
        }
    }

    /** Queues the next portion of the run in progress, unless one is queued already. */
    private static function queue_next_portion(): void {
        // Pending only: this portion is itself a running continuation.
        $queued = as_get_scheduled_actions( array( 'hook' => self::RECONCILE_MORE_HOOK, 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1 ), 'ids' );
        if ( empty( $queued ) ) {
            as_enqueue_async_action( self::RECONCILE_MORE_HOOK, array(), self::GROUP );
        }
    }

    /**
     * When a portion should end, asked after every piece of work (an
     * inventory page, a missing listing, the follow-up of a page): after
     * PORTION_SECONDS, or when memory runs short. From half the memory limit
     * on, WordPress's object cache is emptied first: the products and meta
     * read so far stay there all request long.
     *
     * @return callable():bool
     */
    private static function portion_budget(): callable {
        $started = time();
        $limit   = max( 0, (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) );
        return static function () use ( $started, $limit ): bool {
            if ( $limit > 0 && memory_get_usage() >= $limit / 2 ) {
                if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                    wp_cache_flush_runtime();
                }
                gc_collect_cycles();
            }
            return self::portion_spent( time() - $started, memory_get_usage(), $limit );
        };
    }

    /**
     * True when a portion has had its time, or uses PORTION_MEMORY of the
     * memory PHP allows ($limit in bytes; 0: no limit).
     */
    public static function portion_spent( int $seconds, int $memory, int $limit ): bool {
        return $seconds >= self::PORTION_SECONDS || ( $limit > 0 && $memory >= $limit * self::PORTION_MEMORY );
    }
}
