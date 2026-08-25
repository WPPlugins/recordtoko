<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Transient-backed adapter for \RecordToko\CacheStore.
 */
class RecordToko_WP_Cache implements \RecordToko\CacheStore {
    public function get( string $key ): ?array {
        $value = get_transient( $key );
        if ( false === $value || ! is_array( $value ) ) {
            return null;
        }
        return $value;
    }

    public function set( string $key, array $value, int $ttlSeconds ): void {
        set_transient( $key, $value, $ttlSeconds );
    }
}
