<?php
namespace RecordToko;
interface CacheStore {
    public function get( string $key ): ?array;
    public function set( string $key, array $value, int $ttlSeconds ): void;
}
