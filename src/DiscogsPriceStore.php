<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.1): keeps the price of a product's
 * Discogs listing (see DiscogsPrice) as plain bookkeeping. Writing it is no
 * product save: nothing is pushed to Discogs and the product does not change
 * in the shop.
 */
interface DiscogsPriceStore {
    /**
     * @return array{price:string,currency:string} what is stored now ('' when nothing)
     */
    public function storedDiscogsPrice( int $id ): array;

    /**
     * @param string $price    decimal string with a dot, e.g. "17.50"
     * @param string $currency ISO code, '' when unknown
     */
    public function storeDiscogsPrice( int $id, string $price, string $currency ): void;
}
