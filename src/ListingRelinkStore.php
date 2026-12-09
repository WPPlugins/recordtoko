<?php
namespace RecordToko;

/**
 * A store that can give a record back the listing link the reconcile
 * archived when that listing sold on Discogs (0.7.5).
 *
 * When a Discogs order is cancelled, Discogs usually puts the same listing
 * (same id) up for sale again. If the daily reconcile had already archived
 * the link as sold by then, no product owns the listing any more and the
 * record stayed sold out in the shop. With this store the reconcile finds
 * the product the listing was archived on and links it again.
 *
 * Optional, like DiscogsPriceStore: a store without it keeps the behaviour
 * from before 0.7.5.
 */
interface ListingRelinkStore {
    /**
     * Every product (trashed ones left out) whose archived links hold this
     * listing.
     *
     *   id         the product id
     *   sku        the product's own SKU ('' when it has none)
     *   last       the listing is the product's most recent archived link
     *   listing_id the listing the product is linked to now (0 = none)
     *   stock      the product's stock now
     *   managed    the product manages its stock
     *   open       shop-side removals still open on the listing when it was
     *              archived; null = not recorded (archived before 0.7.5)
     *   from_shop  the record had been listed from the shop (List on Discogs
     *              tab) rather than imported
     *   touched    the product's stock changed after the link was archived
     *              (an order, a hand or bulk edit, a Fair/Shop Scan sale)
     *
     * @return array<int,array{id:int,sku:string,last:bool,listing_id:int,stock:int,managed:bool,open:?int,from_shop:bool,touched:bool}>
     */
    public function archivedLinks( int $listingId ): array;

    /**
     * Links the product to the listing again: the listing id, the shop's
     * listing marker for a record listed from the shop, pending, last_qty
     * and a fresh sales_since. The archived entry for the listing leaves the
     * history. The stock is not touched: the caller sets it.
     *
     * $pushOpen: shop sales still open (pending) get the removal push a shop
     * sale gets, if shop sales are followed on Discogs. Only the automatic
     * relink after a cancelled Discogs order asks for it; "Link back" on the
     * Sync tab writes nothing to Discogs and leaves them to the seller
     * (0.7.6).
     */
    public function relink( int $productId, int $listingId, bool $fromShop, int $pending, int $lastQty, bool $pushOpen = false ): void;
}
