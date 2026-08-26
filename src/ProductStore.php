<?php
namespace RecordToko;
interface ProductStore {
    /** @return ?array{id:int,has_own_photo:bool,owned:bool,stock:int} */
    public function findBySku( string $sku ): ?array;
    public function create( array $def ): int;
    public function update( int $id, array $def ): void;
    /** Sets stock quantity only; 0 also marks the product out of stock. */
    public function setStock( int $id, int $qty ): void;
}
