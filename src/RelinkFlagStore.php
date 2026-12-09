<?php
namespace RecordToko;

/**
 * Optional for a ProductStore with ListingRelinkStore (0.7.6): keeps the
 * sold listings back for sale on Discogs that the last reconciliation did
 * not link back on its own (see ReconcileRunner::relinkCancelledSale()). The
 * Sync tab lists them so the seller can link one back (linkBack()), and the
 * log names each one once instead of every night.
 */
interface RelinkFlagStore {
    /**
     * @return array<int,array{products:int[],why:string}> listing id → the
     *         records once linked to it and why it was not linked back
     */
    public function relinkFlags(): array;

    /** Replaces the list with what this run flagged. */
    public function storeRelinkFlags( array $flags ): void;
}
