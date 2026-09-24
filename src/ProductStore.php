<?php
namespace RecordToko;
interface ProductStore {
    /**
     * Looks a product up by its Discogs SKU (RTK-{listing_id}).
     *
     * pending     = shop-side removals (sales, manual reductions) not yet reflected on Discogs
     * last_qty    = the Discogs quantity last read for this listing (0 = never read)
     * sales_since = Discogs sales applied since the last reconcile
     *
     * @return ?array{id:int,has_own_photo:bool,owned:bool,stock:int,pending:int,last_qty:int,sales_since:int}
     */
    public function findBySku( string $sku ): ?array;
    public function create( array $def ): int;
    public function update( int $id, array $def ): void;
    /** Sets stock quantity only; 0 also marks the product out of stock. */
    public function setStock( int $id, int $qty ): void;
    /**
     * Updates sync bookkeeping. Accepted keys: pending, last_qty, sales_since
     * (ints) and detach (true = archive the current listing link so the
     * product becomes listable again). Unknown keys are ignored.
     */
    public function updateSyncState( int $id, array $fields ): void;
}
