<?php
namespace RecordToko;

/**
 * The quick check for new Discogs listings (0.6.2), run with every order
 * poll while the automatic import is on.
 *
 * Discogs sends no notice when a record is put up for sale, and reading the
 * whole inventory costs one request per hundred listings: fine once a day
 * (the reconcile does it), too much every few minutes. The inventory can be
 * sorted by listing date, newest first, so one request shows the latest
 * hundred For Sale listings. Pages are read until one holds no new listing
 * (the older ones were seen on earlier checks), at most MAX_PAGES a check.
 *
 * A listing found here is new when it is For Sale, newer than the high-water
 * mark, belongs to the seller and the shop does not know it — no product with
 * its SKU or link (trashed products included) and not on the stored skip
 * list. NewListingImporter applies the full rules again before adding it.
 * Whatever this check cannot see (a manual import's retries below the mark,
 * listings beyond MAX_PAGES, a Draft published long after it was created)
 * stays with the daily reconcile, which reads the whole inventory.
 */
final class NewListingScout {
    /** Pages of a hundred listings read at most per check. */
    public const MAX_PAGES = 10;

    private DiscogsClient $client;
    /** @var callable(int[]):int[] listing ids → the ones the shop already knows */
    private $known;

    /**
     * @param callable $known receives listing ids, returns the subset the shop
     *                        knows (any product SKU or link, trash included,
     *                        plus the stored skip list)
     */
    public function __construct( DiscogsClient $client, callable $known ) {
        $this->client = $client;
        $this->known  = $known;
    }

    /**
     * @param int    $highWater highest listing id an import has covered; 0 = never imported (nothing to do)
     * @param string $seller    the Discogs username the listings must belong to
     * @return array<int,array> new raw listing objects, newest first
     */
    public function newListings( string $username, int $highWater, string $seller = '' ): array {
        if ( $highWater <= 0 || '' === $username ) {
            return array();
        }
        $seller = strtolower( '' !== $seller ? $seller : $username );
        $found  = array();
        for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
            $result = $this->client->getNewestForSale( $username, $page );
            $maybe  = array();
            foreach ( $result['listings'] as $listing ) {
                $id = (int) ( $listing['id'] ?? 0 );
                if ( $id <= $highWater || isset( $found[ $id ] ) || 'For Sale' !== ( $listing['status'] ?? '' ) ) {
                    continue;
                }
                $owner = strtolower( (string) ( $listing['seller']['username'] ?? '' ) );
                if ( '' !== $owner && $owner !== $seller ) {
                    continue; // someone else's listing: never ours to sell
                }
                $maybe[ $id ] = $listing;
            }
            $known = empty( $maybe ) ? array() : array_flip( array_map( 'intval', (array) call_user_func( $this->known, array_keys( $maybe ) ) ) );
            $new   = array_diff_key( $maybe, $known );
            foreach ( $new as $id => $listing ) {
                $found[ $id ] = $listing;
            }
            if ( empty( $new ) || $page >= (int) $result['pages'] ) {
                break;
            }
        }
        return array_values( $found );
    }
}
