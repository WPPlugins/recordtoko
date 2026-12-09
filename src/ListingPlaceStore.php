<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.6): keeps where a record is stored (the
 * seller's private location on Discogs, e.g. "Box 12") and when its listing
 * was posted, for the scan app. The import sets both; the daily
 * reconciliation keeps them up to date. Bookkeeping only: post meta, no
 * product save, nothing written to Discogs.
 */
interface ListingPlaceStore {
    /**
     * @param string|null $location written when it differs from the one kept;
     *        null: the listing does not say (what is known stays); '' is
     *        empty on Discogs too
     * @param string|null $posted   ISO 8601 as Discogs gives it; written only
     *        when the product has none yet; null: the listing does not say
     * @return bool whether anything was written
     */
    public function followListingPlace( int $id, ?string $location, ?string $posted ): bool;
}
