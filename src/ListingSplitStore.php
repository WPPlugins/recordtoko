<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.7): moves a record's link to the listing
 * Discogs moved its remaining copies to (see ListingSplitFollower).
 */
interface ListingSplitStore {
    /**
     * The product follows listing $to instead of $from, keeping its SKU, its
     * stock and every counter: $to carries on where $from stopped, so the
     * daily reconciliation reads it as the same listing. $from goes into the
     * product's archived links (marked as split to $to). Shop sales still
     * open on Discogs get the removal push a shop sale gets, now on $to.
     */
    public function followSplit( int $productId, int $from, int $to ): void;

    /** Whether the product followed listing $listingId on to a remainder (its archived links say so). */
    public function followedOnFrom( int $productId, int $listingId ): bool;
}
