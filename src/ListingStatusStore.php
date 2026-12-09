<?php
namespace RecordToko;

/**
 * A store that keeps whether a record's listing is offline on Discogs, as
 * the daily reconcile last read it (0.7.6).
 *
 * The "Unreflected shop sales" table on the Sync tab asks the seller to take
 * a sold single-copy listing offline on Discogs. Once the seller did, the
 * reconcile keeps the open shop sale (so the copy stays sold if the listing
 * comes back for sale), and without the status the table kept asking. With
 * it, the table says the listing is offline already.
 *
 * Display only: no sync rule reads it. Optional, like DiscogsPriceStore: a
 * store without it keeps the behaviour from before 0.7.6.
 */
interface ListingStatusStore {
    /**
     * The listing's Discogs status while it is not for sale (Draft,
     * Expired, …); '' when it is For Sale. A sold listing is archived with
     * its link, which forgets the status.
     */
    public function setListingOffline( int $productId, string $status ): void;
}
