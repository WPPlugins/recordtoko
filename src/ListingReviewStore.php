<?php
namespace RecordToko;

/**
 * A store that knows when a Draft listed from the shop is no longer under
 * review (0.7.6).
 *
 * The List tab creates Drafts for the seller to review, here or on Discogs.
 * A Draft published through the tab is marked For Sale by the tab; one the
 * seller published on Discogs itself was never marked, so it stayed under
 * review in the shop for good: listed as a Draft ready to publish, and left
 * out of the rule that takes an offline listing out of the shop. The
 * reconcile tells the store when it reads such a listing For Sale.
 *
 * Optional, like DiscogsPriceStore: a store without it keeps the behaviour
 * from before 0.7.6.
 */
interface ListingReviewStore {
    /**
     * The listing of this record, listed from the shop as a Draft, was read
     * For Sale on Discogs: its review is over (the List tab's marker becomes
     * For Sale). Plain bookkeeping: no product save, nothing pushed.
     */
    public function endReview( int $id ): void;
}
