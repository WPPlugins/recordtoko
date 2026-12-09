<?php
namespace RecordToko;
interface ProductStore {
    /**
     * Looks a product up by its Discogs SKU (RTK-{listing_id}).
     *
     * pending     = shop-side removals (sales, manual reductions) not yet reflected on Discogs
     * last_qty    = the Discogs quantity last read for this listing (0 = never read)
     * sales_since = Discogs sales applied since the last reconcile
     * took_since  = of those, the ones that actually took a copy out of the shop
     *               (not a conflict, not practice mode)
     * extra_sold  = a record listed from the shop whose listing holds fewer
     *               copies than the shop, not read yet: the shop-side removals
     *               that came from the copies the listing never held. They stay
     *               sold when the listing is read later (0.7.1); absent = 0
     * absorbed    = what the last read took off pending for a drop in the
     *               Discogs quantity the Discogs sales did not explain, kept
     *               until the next read (0.7.6, see ReconcileRunner); absent = 0
     * shop_stock_seen = the shop stock as the order listener last saw it,
     *               moved by every stock change it sees and every RecordToko
     *               write; a different stock now is a change none of its hooks
     *               saw (0.7.6). null = not known
     * managed     = the product manages its stock (false: the stock reads 0 but
     *               says nothing about copies); absent = true
     * published   = the product is published; absent = true
     * in_stock    = the product's stock status is "in stock"; absent = true
     * in_review   = the listing was created from the shop as a Draft and has not
     *               been published yet (through the plugin, or read For Sale
     *               since 0.7.6): the record is for sale in the shop, Discogs
     *               never sold it
     * listing_id  = the listing the product is linked to right now (0 = none).
     *               A record relisted under a new listing keeps its old
     *               RTK-{old id} SKU, so a lookup by the old SKU can land on a
     *               product that now belongs to another listing.
     * created     = when the product was added to the shop, as a Unix time
     *               (0.7.6); absent or 0 = not known
     *
     * @return ?array{id:int,has_own_photo:bool,owned:bool,stock:int,pending:int,last_qty:int,sales_since:int,took_since:int,in_review:bool,listing_id:int,managed:bool,published:bool}
     */
    public function findBySku( string $sku ): ?array;
    public function create( array $def ): int;
    public function update( int $id, array $def ): void;
    /** Sets stock quantity only; 0 also marks the product out of stock. */
    public function setStock( int $id, int $qty ): void;
    /**
     * Updates sync bookkeeping. Accepted keys: pending, last_qty, sales_since,
     * took_since, extra_sold, absorbed (ints), shop_stock_seen (int, may be
     * negative) and detach (true = archive the current
     * listing link so the product becomes listable again). Unknown keys are
     * ignored.
     */
    public function updateSyncState( int $id, array $fields ): void;
    /**
     * Every product linked to a Discogs listing, for the reconcile's
     * missing-listing pass.
     *
     * managed: the product manages its stock (absent = true).
     *
     * @return array<int,array{id:int,sku:string,listing_id:int,stock:int,managed?:bool}>
     */
    public function linkedProducts(): array;
    /**
     * Real evidence of shop-side sales for a product: the copies in paid shop
     * orders that the order listener never booked — orders from before
     * 0.5.0 — and that belong to the current link. The store decides what
     * "belongs" means from what it knows (a record imported and linked since
     * creation: every such order; a relisted record: orders after the old
     * link was archived; a record listed from the shop: orders after that
     * listing was created); $since (the date Discogs gives the listing) is
     * only the fallback, because Discogs moves it when a Draft is relisted.
     */
    public function unbookedShopSales( int $id, ?string $since ): int;
    /**
     * Marks exactly the order lines unbookedShopSales() counted as booked for
     * the current listing, so they never count twice and a later
     * cancellation or refund flows through the normal booking. Called only
     * after the caller stored the pending that includes them.
     */
    public function markShopSalesBooked( int $id, ?string $since ): void;
    /**
     * Was this listing in the shop before and removed from it — its link
     * archived (sold, deleted on Discogs), or its product trashed or deleted?
     * null: never; otherwise the shop-side removals that were still open on
     * it at that moment (sold in the shop, not reflected on Discogs). An
     * import only creates a product for such a listing after Discogs
     * confirms, live, that it is for sale, and keeps those removals out.
     */
    public function removedListing( int $listingId ): ?int;

}
