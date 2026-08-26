<?php
namespace RecordToko;

/**
 * The ONLY class that writes to Discogs — every mutation flows through here,
 * so it is deliberately cautious: it re-reads the listing first, refuses to
 * touch anything in an unexpected state, and in practice mode it only logs
 * what it would have done without sending a single write.
 */
class DiscogsWriter {
    private const EDITABLE_STATUSES = array( 'For Sale', 'Draft', 'Expired' );

    private DiscogsClient $client;
    private ChangeLogger $log;
    private bool $practice;

    public function __construct( DiscogsClient $client, ChangeLogger $log, bool $practice ) {
        $this->client   = $client;
        $this->log      = $log;
        $this->practice = $practice;
    }

    /** Product sold in the shop: take the Discogs listing offline (status Draft). */
    public function pauseListing( int $listingId, int $productId ): string {
        $sku = 'RTK-' . $listingId;
        try {
            $listing = $this->client->getListing( $listingId );
            $status  = (string) ( $listing['status'] ?? '' );
            if ( 'Sold' === $status ) {
                $this->log->log( $sku, 'sync-conflict', 'listing already sold on Discogs — double sale, first paid wins; consider cancelling one order' );
                return 'conflict';
            }
            if ( ! in_array( $status, self::EDITABLE_STATUSES, true ) ) {
                $this->log->log( $sku, 'sync-skip', sprintf( 'status "%s" cannot be edited — left untouched', $status ) );
                return 'skip';
            }
            if ( 'Draft' === $status ) {
                $this->log->log( $sku, 'sync-skip', 'already draft' );
                return 'skip';
            }
            $detail = 'shop sale — listing set to Draft';
            if ( $this->practice ) {
                $this->log->log( $sku, 'end-listing (practice mode)', $detail );
                return 'practice';
            }
            $this->client->editListing( $listingId, $this->editFields( $listing, $productId, 'Draft' ) );
            $this->log->log( $sku, 'end-listing', $detail );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /** Shop order cancelled or refunded: put the Draft listing back on sale. */
    public function resumeListing( int $listingId, int $productId ): string {
        $sku = 'RTK-' . $listingId;
        try {
            $listing = $this->client->getListing( $listingId );
            $status  = (string) ( $listing['status'] ?? '' );
            if ( 'Draft' !== $status ) {
                $this->log->log( $sku, 'sync-skip', sprintf( 'status "%s" is not Draft — nothing to relist', $status ) );
                return 'skip';
            }
            $detail = 'shop order cancelled — listing back For Sale';
            if ( $this->practice ) {
                $this->log->log( $sku, 'relist (practice mode)', $detail );
                return 'practice';
            }
            $this->client->editListing( $listingId, $this->editFields( $listing, $productId, 'For Sale' ) );
            $this->log->log( $sku, 'relist', $detail );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /** Push a new shop price to the Discogs listing, keeping its current status. */
    public function pushPrice( int $listingId, float $newPrice, int $productId ): string {
        $sku = 'RTK-' . $listingId;
        try {
            $listing = $this->client->getListing( $listingId );
            $status  = (string) ( $listing['status'] ?? '' );
            if ( 'Sold' === $status || ! in_array( $status, self::EDITABLE_STATUSES, true ) ) {
                $this->log->log( $sku, 'sync-skip', sprintf( 'status "%s" cannot be edited — price not pushed', $status ) );
                return 'skip';
            }
            $rounded = round( $newPrice, 2 );
            $detail  = sprintf( 'price %.2f → %.2f', $this->sellerPrice( $listing ), $rounded );
            if ( $this->practice ) {
                $this->log->log( $sku, 'price-push (practice mode)', $detail );
                return 'practice';
            }
            $this->client->editListing( $listingId, $this->editFields( $listing, $productId, $status, $rounded ) );
            $this->log->log( $sku, 'price-push', $detail );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /** Permanent removal — only ever triggered by an explicit user action in the adapter. */
    public function removeListing( int $listingId ): string {
        $sku = 'RTK-' . $listingId;
        try {
            $detail = 'listing permanently removed from Discogs';
            if ( $this->practice ) {
                $this->log->log( $sku, 'delete-listing (practice mode)', $detail );
                return 'practice';
            }
            $this->client->deleteListing( $listingId );
            $this->log->log( $sku, 'delete-listing', $detail );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * One failed listing must never kill a batch: log and report 'error'.
     * Exception: RateLimitedException is rethrown by the callers above,
     * because a hard rate-limit means every next write would fail too.
     */
    private function fail( string $sku, \RuntimeException $e ): string {
        $this->log->log( $sku, 'sync-error', $e->getMessage() );
        return 'error';
    }

    /**
     * Discogs' edit endpoint requires the full field set, so every write
     * resends the listing's own values with only the intended change applied.
     */
    private function editFields( array $listing, int $productId, string $status, ?float $price = null ): array {
        $fields = array(
            'release_id'  => (int) ( $listing['release']['id'] ?? 0 ),
            'condition'   => (string) ( $listing['condition'] ?? '' ),
            'price'       => null === $price ? $this->sellerPrice( $listing ) : $price,
            'status'      => $status,
            'external_id' => (string) $productId,
        );
        if ( isset( $listing['sleeve_condition'] ) ) {
            $fields['sleeve_condition'] = (string) $listing['sleeve_condition'];
        }
        return $fields;
    }

    /** Price in the seller's own currency: original_price.value when present, price.value otherwise. */
    private function sellerPrice( array $listing ): float {
        if ( isset( $listing['original_price']['value'] ) ) {
            return (float) $listing['original_price']['value'];
        }
        return (float) ( $listing['price']['value'] ?? 0.0 );
    }

    /**
     * Creates a new listing, always as Draft with the shop product id as
     * external_id — publishing is a separate step (resumeListing).
     *
     * @param array $fields validated payload from ListingComposer
     * @return array{outcome:string,listing_id:int}
     */
    public function createListing( array $fields, int $productId ): array {
        $fields['status']      = 'Draft';
        $fields['external_id'] = (string) $productId;
        $sku = 'RTK-new-' . $productId;
        if ( $this->practice ) {
            $this->log->log( $sku, 'create-listing (practice mode)', sprintf( 'would create a Draft listing for release %d at %.2f', $fields['release_id'] ?? 0, $fields['price'] ?? 0 ) );
            return array( 'outcome' => 'practice', 'listing_id' => 0 );
        }
        try {
            $id = $this->client->createListing( $fields );
        } catch ( RateLimitedException $e ) {
            throw $e;
        } catch ( \RuntimeException $e ) {
            $this->log->log( $sku, 'sync-error', 'Create listing failed: ' . $e->getMessage() );
            return array( 'outcome' => 'error', 'listing_id' => 0 );
        }
        $this->log->log( 'RTK-' . $id, 'create-listing', sprintf( 'Draft listing %d created for release %d at %.2f', $id, $fields['release_id'] ?? 0, $fields['price'] ?? 0 ) );
        return array( 'outcome' => 'ok', 'listing_id' => $id );
    }
}
