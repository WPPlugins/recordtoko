<?php
namespace RecordToko;

/**
 * The price of a record's Discogs listing (0.7.1).
 *
 * The shop price is computed from the Discogs price (PriceEngine), so the
 * Discogs price itself is kept next to it, in the seller's own Discogs
 * currency, as two pieces of post meta:
 *   _recordtoko_discogs_price     decimal string with a dot, e.g. "17.50"
 *   _recordtoko_discogs_currency  ISO code, e.g. "EUR"; '' when unknown
 * Every import writes them (create and update), the daily reconcile keeps
 * them current from the inventory it reads anyway, a price push from the
 * shop updates the price, and archiving the listing link (sold, deleted on
 * Discogs) removes them. Fair/Shop Scan prints the price on QR stickers.
 *
 * This class is the pure part: turning Discogs data into the stored form,
 * and resolve(), which decides which price a product has. WordPress code
 * calls RecordToko_WC_Product_Store::discogs_price().
 */
final class DiscogsPrice {
    /** resolve() source: the stored Discogs price (import, reconcile or price push). */
    public const FROM_DISCOGS = 'discogs';
    /** resolve() source: a record listed from the shop, the price the shop last pushed to Discogs. */
    public const FROM_LAST_PUSHED = 'last_pushed';
    /** resolve() source: a record listed from the shop, the price it was listed with (List tab). */
    public const FROM_TARGET = 'target';

    /**
     * A price and currency in the form RecordToko stores them.
     *
     * @param mixed $value    a number or numeric string
     * @param mixed $currency an ISO code; anything else counts as unknown
     * @return array{price:string,currency:string}|null null when $value is no usable price
     */
    public static function normalize( $value, $currency ): ?array {
        if ( ! is_numeric( $value ) || (float) $value <= 0 ) {
            return null;
        }
        $code = strtoupper( trim( is_string( $currency ) ? $currency : '' ) );
        return array(
            'price'    => number_format( (float) $value, 2, '.', '' ),
            'currency' => 1 === preg_match( '/^[A-Z]{3}$/', $code ) ? $code : '',
        );
    }

    /**
     * The price of a listing object as the Discogs API returns it, in the
     * seller's own currency: original_price, with price (which may be
     * converted) as the fallback, exactly like NewListingImporter::toRow().
     *
     * @return array{price:string,currency:string}|null null when the listing carries no price
     */
    public static function fromListing( array $listing ): ?array {
        $value    = $listing['original_price']['value'] ?? ( $listing['price']['value'] ?? null );
        $currency = $listing['original_price']['curr_abbr'] ?? ( $listing['price']['currency'] ?? null );
        return self::normalize( $value, $currency );
    }

    /**
     * The Discogs price of a product, from its post meta.
     *
     *   - No listing linked (never listed, or the link was archived because
     *     the listing sold or was deleted on Discogs): null. An old Discogs
     *     price is not the record's price any more.
     *   - The stored Discogs price, in the Discogs currency ('' = unknown).
     *   - A record listed from the shop (listing_status set) whose price
     *     RecordToko has not read from Discogs yet: the price the shop last
     *     pushed to Discogs, else the price it was listed with, both in the
     *     shop currency.
     *   - Otherwise null: no Discogs price is known.
     *
     * @param array{listing_id?:mixed,discogs_price?:mixed,discogs_currency?:mixed,listing_status?:mixed,last_pushed_price?:mixed,target_price?:mixed} $meta
     *        the meta values as get_post_meta( $id, $key, true ) returns them
     * @return array{amount:float,currency:string,source:string}|null
     */
    public static function resolve( array $meta, string $shopCurrency ): ?array {
        if ( (int) ( $meta['listing_id'] ?? 0 ) <= 0 ) {
            return null;
        }
        $stored = self::normalize( $meta['discogs_price'] ?? null, $meta['discogs_currency'] ?? null );
        if ( null !== $stored ) {
            return array( 'amount' => (float) $stored['price'], 'currency' => $stored['currency'], 'source' => self::FROM_DISCOGS );
        }
        if ( '' === (string) ( $meta['listing_status'] ?? '' ) ) {
            return null;
        }
        foreach ( array( 'last_pushed_price' => self::FROM_LAST_PUSHED, 'target_price' => self::FROM_TARGET ) as $key => $source ) {
            $price = self::normalize( $meta[ $key ] ?? null, null );
            if ( null !== $price ) {
                return array( 'amount' => (float) $price['price'], 'currency' => $shopCurrency, 'source' => $source );
            }
        }
        return null;
    }
}
