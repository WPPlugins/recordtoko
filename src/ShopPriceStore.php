<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.6): lets the shop price follow a changed
 * Discogs price by the price rule, for a seller who opted in (sync setting
 * "price_follow"). Only the shop's own price is written; nothing goes to
 * Discogs.
 */
interface ShopPriceStore {
    /**
     * The product's regular price while the price rule leads it; null when
     * it does not: a price the seller set by hand (price lock), a record
     * listed from the shop (the seller's own price), or no price at all.
     */
    public function ruleLedPrice( int $id ): ?string;

    /** Sets the regular price. Never pushed to Discogs, never locks the price. */
    public function setShopPrice( int $id, string $price ): void;

    /**
     * The Discogs price the shop price came from, while a change of the
     * Discogs price waits to be followed: practice mode saw it and kept the
     * Discogs price current anyway (for stickers and the scan app). null:
     * nothing waits.
     *
     * @return array{price:string,currency:string}|null
     */
    public function priceFollowFrom( int $id ): ?array;

    /**
     * Keeps what priceFollowFrom() returns, or with null forgets it. Plain
     * bookkeeping: no product save, nothing to Discogs.
     *
     * @param array{price:string,currency:string}|null $from
     */
    public function keepPriceFollowFrom( int $id, ?array $from ): void;
}
