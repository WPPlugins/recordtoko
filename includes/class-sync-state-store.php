<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Options-backed adapter for \RecordToko\SyncStateStore.
 * All state lives in one non-autoloaded option array.
 */
class RecordToko_Sync_State_Store implements \RecordToko\SyncStateStore {
    private const OPTION = 'recordtoko_sync_state';

    public function get( string $key ): ?string {
        $state = get_option( self::OPTION, array() );
        return isset( $state[ $key ] ) ? (string) $state[ $key ] : null;
    }

    public function set( string $key, string $value ): void {
        $state         = get_option( self::OPTION, array() );
        $state[ $key ] = $value;
        update_option( self::OPTION, $state, false );
    }
}
