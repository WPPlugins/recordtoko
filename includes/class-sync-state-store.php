<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Options-backed adapter for \RecordToko\SyncStateStore.
 * All state lives in one non-autoloaded option array.
 */
class RecordToko_Sync_State_Store implements \RecordToko\SyncStateStore {
    private const OPTION = 'recordtoko_sync_state';

    /**
     * Keys read from what is stored, never from this process's copy (0.7.6):
     * the order poll's place, seen orders and sales to try again. The poll,
     * the daily run and the listing check all bring in the new orders; one
     * that started from a copy read before another runner's poll stored its
     * progress applied the same Discogs order again (client-1). And the
     * fresh reconciliation an import asks for while a run is in progress,
     * which that run reads when it is done (reconcile-portions-1). And the
     * split follower's lists and the moment the orders were last read in
     * full (0.7.7), which a reconciliation portion must see as the order
     * poll in another runner left them.
     */
    private const FRESH = array( 'orders_cursor', 'orders_seen', 'orders_retry', 'reconcile_again', 'splits_waiting', 'splits_unbooked', 'orders_read_at' );

    public function get( string $key ): ?string {
        if ( in_array( $key, self::FRESH, true ) ) {
            $this->forget_cached_copy();
        }
        $state = get_option( self::OPTION, array() );
        return isset( $state[ $key ] ) ? (string) $state[ $key ] : null;
    }

    /**
     * Changes one key of what is stored now. WordPress keeps the array this
     * process read first; a long run (the daily reconcile) writing that copy
     * back would undo what another runner stored meanwhile — the order
     * poll's cursor and seen orders, so the same Discogs order was applied
     * twice (gap2.1-1). So the stored array is read again first.
     */
    public function set( string $key, string $value ): void {
        $this->forget_cached_copy();
        $state         = get_option( self::OPTION, array() );
        $state         = is_array( $state ) ? $state : array();
        $state[ $key ] = $value;
        update_option( self::OPTION, $state, false );
    }

    /** Drops this process's copy, also the note that the option did not exist yet. */
    private function forget_cached_copy(): void {
        wp_cache_delete( self::OPTION, 'options' );
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $missing ) && isset( $missing[ self::OPTION ] ) ) {
            unset( $missing[ self::OPTION ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
    }
}
