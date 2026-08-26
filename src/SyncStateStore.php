<?php
namespace RecordToko;
/** Small key-value state for the sync (poll cursor, last reconcile, …). */
interface SyncStateStore {
    public function get( string $key ): ?string;
    public function set( string $key, string $value ): void;
}
