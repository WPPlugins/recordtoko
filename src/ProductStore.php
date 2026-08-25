<?php
namespace RecordToko;
interface ProductStore {
    public function findBySku( string $sku ): ?array;
    public function create( array $def ): int;
    public function update( int $id, array $def ): void;
}
