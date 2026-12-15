<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "Fetch now" in the scan app's Stickers tab (0.7.7): new Discogs listings
 * into the shop right now, instead of at the next order check. One press is
 * one round of that check, by the same code (RecordToko_Sync_Scheduler::
 * round()): the orders first, then the new listings, with the same holds.
 *
 * Where the web server can (PHP-FPM, LiteSpeed), the answer goes out first
 * and the round runs at the end of the request; elsewhere within it. Either
 * way the app can ask what came of it (status()), so a phone that loses its
 * connection, or a proxy that stops waiting, costs nothing: a round may take
 * minutes when Discogs asks for a pause. Not a background job: those start
 * with the next visit or cron run, which is the wait this button is for.
 *
 * Never two at once, and no order check beside it: both take the round's
 * lock (RecordToko_Sync_Scheduler::claim_round()).
 */
final class RecordToko_Fetch_Now {
    /** Option: the last press that reached Discogs: its id, start, and state, then what came of it. */
    const STATE = 'recordtoko_fetch_now';
    /** Seconds between two presses that reach Discogs. */
    const GAP = 15;
    /** Seconds after which a press begins no other record; the rest comes with the next check or press. */
    const BUDGET = 30;
    /** Seconds after which a press that never reported back counts as ended by the host. */
    const LOST = 300;
    /** The counts in an answer; see NewListingImporter::run(). */
    const COUNTS = array( 'added', 'failed', 'waiting', 'too_new', 'settling' );

    /**
     * One press of the button. The same press sent again (the phone did not
     * get the answer) starts nothing: it gets what came of it so far.
     *
     * @param string $id the press, as the app named it
     * @return array{press:string,state:string,result:string,added:int,failed:int,waiting:int,too_new:int,settling:int,wait:int}
     *         state 'running' or 'done'; result when done: 'done', how Discogs failed
     *         ('error', 'rate', 'refused'), 'failed' (the shop itself did), what is in the way ('no_token', 'pull_off',
     *         'account', 'practice', 'no_import', 'import_running', 'brake'), 'busy' (an
     *         order check or another press is at it), 'soon' (pressed less than GAP
     *         seconds ago: again in "wait" seconds) or 'lost' (it never reported back)
     */
    public static function press( string $id ): array {
        $token = RecordToko_Sync_Scheduler::claim_round();
        $last  = self::last();
        if ( $id === ( $last['press'] ?? '' ) || '' === $token ) {
            RecordToko_Sync_Scheduler::release_round( $token );
            return $id === ( $last['press'] ?? '' ) ? self::status() : self::answer( $id, 'done', 'busy' );
        }
        $refused = self::refused();
        $ago     = time() - (int) ( $last['started'] ?? 0 );
        $wait    = $ago >= 0 ? self::GAP - $ago : 0; // a start in the future (the clock was set back) is no reason to wait
        if ( '' !== $refused || $wait > 0 ) {
            RecordToko_Sync_Scheduler::release_round( $token );
            return '' !== $refused ? self::answer( $id, 'done', $refused ) : self::answer( $id, 'done', 'soon', array( 'wait' => $wait ) );
        }
        $press = array( 'press' => $id, 'started' => time(), 'state' => 'running', 'result' => '' );
        self::remember( $press );
        ignore_user_abort( true ); // the phone going to sleep is no reason to stop halfway
        if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
            // Priority 2: after WordPress sent its output (1), before other plugins' own work there.
            add_action( 'shutdown', static function () use ( $press, $token ): void {
                function_exists( 'fastcgi_finish_request' ) ? fastcgi_finish_request() : litespeed_finish_request();
                self::work( $press, $token );
            }, 2 );
            return self::status();
        }
        self::work( $press, $token );
        return self::status();
    }

    /** What came of the last press that reached Discogs, in the shape of press(); no press yet: press and result ''. */
    public static function status(): array {
        $last  = self::last();
        $press = (string) ( $last['press'] ?? '' );
        if ( 'running' !== ( $last['state'] ?? '' ) ) {
            return self::answer( $press, 'done', (string) ( $last['result'] ?? '' ), $last );
        }
        return time() - (int) ( $last['started'] ?? 0 ) > self::LOST
            ? self::answer( $press, 'done', 'lost' )
            : self::answer( $press, 'running', '' );
    }

    /** One round of the order check and the new listings, and what came of it; then the lock goes. */
    private static function work( array $press, string $token ): void {
        if ( function_exists( 'wc_set_time_limit' ) ) {
            wc_set_time_limit( self::LOST );
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }
        $begun = microtime( true );
        $out   = array( 'result' => 'failed' );
        try {
            $out = RecordToko_Sync_Scheduler::round( true, static function () use ( $begun ): bool {
                return microtime( true ) - $begun > self::BUDGET;
            } );
        } catch ( \Throwable $e ) {
            $out = array( 'result' => \RecordToko\DiscogsFailure::code( $e ) );
            recordtoko_container()['logger']->log( '-', 'sync-error', 'Fetch now failed: ' . $e->getMessage() );
        } finally {
            self::remember( array( 'state' => 'done' ) + $out + $press );
            RecordToko_Sync_Scheduler::release_round( $token );
        }
    }

    /** What keeps it from adding any record, known without asking Discogs; '' when nothing. */
    private static function refused(): string {
        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            return 'no_token';
        }
        $s = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' !== $s['enabled_pull'] ) {
            return 'pull_off';
        }
        if ( array() !== RecordToko_Sync_Scheduler::account_change() ) {
            return 'account';
        }
        return RecordToko_Auto_Import::quick_blocked( recordtoko_container(), '1' === $s['practice_pull'] );
    }

    /** The last press as stored, past this request's cache: another request may have written it meanwhile. */
    private static function last(): array {
        wp_cache_delete( self::STATE, 'options' );
        $last = get_option( self::STATE, array() );
        return is_array( $last ) ? $last : array();
    }

    private static function remember( array $press ): void {
        update_option( self::STATE, $press, false );
    }

    /** One answer, always the same shape. */
    private static function answer( string $press, string $state, string $result, array $more = array() ): array {
        $out = array( 'press' => $press, 'state' => $state, 'result' => $result );
        foreach ( self::COUNTS as $key ) {
            $out[ $key ] = (int) ( $more[ $key ] ?? 0 );
        }
        $out['wait'] = (int) ( $more['wait'] ?? 0 );
        return $out;
    }
}
