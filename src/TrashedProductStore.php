<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.6): finds the record in the trash that
 * carries a listing's link. findBySku() no longer finds a trashed record,
 * but a Discogs sale of its listing must still be counted on it, so its
 * stock comes out right if it is restored.
 */
interface TrashedProductStore {
    /**
     * The one record in the trash linked to this Discogs listing, described
     * like findBySku(); null when there is none, or more than one (never
     * guess between them).
     */
    public function findTrashed( int $listingId ): ?array;
}
