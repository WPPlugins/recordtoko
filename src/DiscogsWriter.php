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
    /** HTTP status Discogs refused the token with on the last 'error' (0.7.6); 0 when that was another failure. */
    private int $refused = 0;
    /** The quantity edit the last lowerQuantity()/lowerQuantityBy() call sent (0.7.6); empty when it sent none. */
    private array $sentEdit = array();

    public function __construct( DiscogsClient $client, ChangeLogger $log, bool $practice ) {
        $this->client   = $client;
        $this->log      = $log;
        $this->practice = $practice;
    }

    /**
     * Product sold in the shop: take the Discogs listing offline (status Draft).
     *
     * @return string 'ok' | 'practice' | 'skip' | 'conflict' | 'error' |
     *         'gone' (the listing no longer exists on Discogs — nothing to pause, not an error)
     */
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
            $copies = $this->quantity( $listing );
            $detail = sprintf( 'shop sale — listing set to Draft (%d %s)', $copies, 1 === $copies ? 'copy' : 'copies' );
            if ( $this->practice ) {
                $this->log->log( $sku, 'end-listing (practice mode)', $detail );
                return 'practice';
            }
            $this->client->editListing( $listingId, $this->editFields( $listing, $productId, 'Draft' ) );
            $this->log->log( $sku, 'end-listing', $detail );
            $this->checkOwnFields( $sku, $listingId, $listing );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( NotFoundException $e ) {
            return $this->gone( $sku, $listingId, 'pause' ); // must precede the RuntimeException catch: NotFoundException extends it
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * Shop sale of one copy of a multi-copy listing: lower the Discogs
     * quantity so the listing stays For Sale with the remaining copies.
     *
     * The Discogs API does not document a quantity parameter on the edit
     * endpoint, so this is a try-and-verify: after the write the listing is
     * re-read, and only a matching quantity counts as success. Anything else
     * is reported as 'unsupported' with a sync-attention entry so the seller
     * can lower it by hand — never silently assumed.
     *
     * @return string 'ok' | 'practice' | 'skip' | 'unsupported' | 'error' |
     *         'gone' (the listing no longer exists on Discogs — nothing to lower, not an error)
     */
    public function lowerQuantity( int $listingId, int $newQty, int $productId ): string {
        $sku            = 'RTK-' . $listingId;
        $newQty         = max( 0, $newQty );
        $this->sentEdit = array();
        try {
            $listing = $this->client->getListing( $listingId );
            $status  = (string) ( $listing['status'] ?? '' );
            if ( 'For Sale' !== $status ) {
                $this->log->log( $sku, 'sync-skip', sprintf( 'status "%s" is not For Sale — quantity not lowered', $status ) );
                return 'skip';
            }
            $current = $this->quantity( $listing );
            if ( $newQty >= $current ) {
                // Lowering only: never raise a listing's quantity through this path, and skip a no-op edit.
                $this->log->log( $sku, 'sync-skip', sprintf( 'listing %d holds %d, target %d is not lower — quantity left untouched', $listingId, $current, $newQty ) );
                return 'skip';
            }
            if ( $this->practice ) {
                $this->log->log( $sku, 'quantity-push (practice mode)', sprintf( 'would lower quantity of listing %d from %d to %d', $listingId, $current, $newQty ) );
                return 'practice';
            }
            $fields             = $this->editFields( $listing, $productId, $status );
            $fields['quantity'] = $newQty;
            $this->sentEdit     = array( 'listing' => $listingId, 'before' => $current, 'target' => $newQty );
            $this->client->editListing( $listingId, $fields );

            $after    = $this->client->getListing( $listingId );
            $afterQty = (int) ( $after['quantity'] ?? -1 );
            if ( $afterQty === $newQty ) {
                $this->log->log( $sku, 'quantity-push', sprintf( 'quantity of listing %d lowered %d → %d', $listingId, $current, $newQty ) );
                $this->checkOwnFields( $sku, $listingId, $listing, $after );
                return 'ok';
            }
            $still = $afterQty >= 0 ? $afterQty : $current;
            $this->log->log( $sku, 'sync-attention', sprintf( 'Discogs did not accept a quantity change for listing %d (still %d) — lower it to %d by hand', $listingId, $still, $newQty ) );
            $this->checkOwnFields( $sku, $listingId, $listing, $after );
            return 'unsupported';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( NotFoundException $e ) {
            return $this->gone( $sku, $listingId, 'lower' ); // must precede the RuntimeException catch: NotFoundException extends it
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * Lowers a listing's quantity BY a number of copies, measured against the
     * quantity Discogs reports right now — not against a stored value. If the
     * seller added copies on Discogs in the meantime, those are kept.
     *
     * @return array{outcome:string,quantity:int} outcome as lowerQuantity();
     *         quantity = the listing's copies after this call (fresh on skip/
     *         unsupported, target on ok, 0 on 'gone' — the listing no longer
     *         exists on Discogs, so it holds no copies — and -1 when Discogs
     *         could not be read)
     * @param bool $offlineWhenEmpty when lowering would leave no copies, change
     *         nothing and answer 'last-copies' (quantity = what Discogs holds),
     *         so the caller takes the listing offline instead — for a listing
     *         whose number of copies was never read
     */
    public function lowerQuantityBy( int $listingId, int $by, int $productId, bool $offlineWhenEmpty = false ): array {
        $sku            = 'RTK-' . $listingId;
        $this->sentEdit = array();
        if ( $by <= 0 ) {
            $this->log->log( $sku, 'sync-skip', 'nothing to lower (no open shop-side removals)' );
            return array( 'outcome' => 'skip', 'quantity' => -1 );
        }
        try {
            $listing = $this->client->getListing( $listingId );
        } catch ( RateLimitedException $e ) {
            throw $e;
        } catch ( NotFoundException $e ) {
            return array( 'outcome' => $this->gone( $sku, $listingId, 'lower' ), 'quantity' => 0 ); // before the RuntimeException catch
        } catch ( \RuntimeException $e ) {
            return array( 'outcome' => $this->fail( $sku, $e ), 'quantity' => -1 );
        }
        $current = $this->quantity( $listing );
        if ( $offlineWhenEmpty && $current <= $by ) {
            return array( 'outcome' => 'last-copies', 'quantity' => $current );
        }
        $target  = max( 0, $current - $by );
        $outcome = $this->lowerQuantity( $listingId, $target, $productId );
        return array( 'outcome' => $outcome, 'quantity' => 'ok' === $outcome ? $target : $current );
    }

    /**
     * The quantity edit the last lowerQuantity() or lowerQuantityBy() call
     * sent to Discogs, answered or not (0.7.6): what the listing held right
     * before and the quantity asked. A hard rate limit after the edit went
     * out (on the read that confirms it) ends the call with an exception, yet
     * Discogs may have applied the edit: the caller checks that before it
     * lowers the quantity again. Empty when the call sent no edit.
     *
     * @return array{listing:int,before:int,target:int}|array{}
     */
    public function sentQuantityEdit(): array {
        return $this->sentEdit;
    }

    /**
     * Shop order cancelled or refunded: put the Draft listing back on sale.
     *
     * @return string 'ok' | 'practice' | 'skip' | 'error' |
     *         'for-sale' (already For Sale on Discogs — nothing to relist; 0.7.6) |
     *         'gone' (the listing no longer exists on Discogs — nothing to relist, not an error)
     */
    public function resumeListing( int $listingId, int $productId ): string {
        $sku = 'RTK-' . $listingId;
        try {
            $listing = $this->client->getListing( $listingId );
            $status  = (string) ( $listing['status'] ?? '' );
            if ( 'Draft' !== $status ) {
                $this->log->log( $sku, 'sync-skip', sprintf( 'status "%s" is not Draft — nothing to relist', $status ) );
                return 'For Sale' === $status ? 'for-sale' : 'skip';
            }
            $detail = 'listing back For Sale';
            if ( $this->practice ) {
                $this->log->log( $sku, 'relist (practice mode)', $detail );
                return 'practice';
            }
            $this->client->editListing( $listingId, $this->editFields( $listing, $productId, 'For Sale' ) );
            $this->log->log( $sku, 'relist', $detail );
            $this->checkOwnFields( $sku, $listingId, $listing );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( NotFoundException $e ) {
            return $this->gone( $sku, $listingId, 'relist' ); // must precede the RuntimeException catch: NotFoundException extends it
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * Push a new shop price to the Discogs listing, keeping its current status.
     *
     * @return string 'ok' | 'practice' | 'skip' | 'error' |
     *         'gone' (the listing no longer exists on Discogs — nothing to reprice, not an error)
     */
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
            $this->checkOwnFields( $sku, $listingId, $listing );
            return 'ok';
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate-limit: abort the whole batch, do not keep hammering
        } catch ( NotFoundException $e ) {
            return $this->gone( $sku, $listingId, 'reprice' ); // must precede the RuntimeException catch: NotFoundException extends it
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * Permanent removal — only ever triggered by an explicit user action in the adapter.
     *
     * @return string 'ok' | 'practice' | 'error' |
     *         'gone' (the listing no longer exists on Discogs — nothing to remove, not an error)
     */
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
        } catch ( NotFoundException $e ) {
            return $this->gone( $sku, $listingId, 'remove' ); // must precede the RuntimeException catch: NotFoundException extends it
        } catch ( \RuntimeException $e ) {
            return $this->fail( $sku, $e );
        }
    }

    /**
     * One failed listing must never kill a batch: log and report 'error'.
     * Exceptions: RateLimitedException is rethrown by the callers above,
     * because a hard rate-limit means every next write would fail too; and
     * NotFoundException is routed to gone() first, because a listing the
     * seller removed on Discogs is not a failure at all.
     *
     * Whether the 'error' was Discogs refusing the token (AuthException,
     * HTTP 401/403) is kept for refusedStatus() (0.7.6); the outcome stays
     * 'error' for every caller.
     */
    private function fail( string $sku, \RuntimeException $e ): string {
        $this->refused = $e instanceof AuthException ? (int) $e->getCode() : 0;
        $this->log->log( $sku, 'sync-error', $e->getMessage() );
        return 'error';
    }

    /**
     * Right after a call that answered 'error' (0.7.6): the HTTP status
     * (401/403) Discogs refused the token with, so a caller can note it for
     * the token notice and skip retries that cannot succeed until the token
     * is replaced. 0 when the error was something else, such as no answer.
     */
    public function refusedStatus(): int {
        return $this->refused;
    }

    /**
     * Discogs answered 404: the seller deleted the listing (typically after a
     * sale at home). That is a normal event, not a sync error — log it as
     * 'listing-gone' and report 'gone' so the caller can close the product
     * on the shop side instead of retrying a write that can never succeed.
     *
     * @param string $verb what the call wanted to do: pause/relist/reprice/lower/remove
     */
    private function gone( string $sku, int $listingId, string $verb ): string {
        $this->log->log( $sku, 'listing-gone', sprintf( 'listing %d no longer exists on Discogs — nothing to %s', $listingId, $verb ) );
        return 'gone';
    }

    /**
     * Discogs' edit endpoint requires the full field set, and what it does
     * with an optional field left out is undocumented — it may clear it (the
     * docs give allow_offers a default of false). So every write resends ALL
     * of the listing's own editable values as just read, with only the
     * intended change applied: the seller's notes, offers setting, location,
     * weight and own reference are never lost. The notes go back as typed
     * text (see NotesText), so an edit cannot escape them a second time.
     * Fields Discogs did not return are left out, never sent as a blank.
     */
    private function editFields( array $listing, int $productId, string $status, ?float $price = null ): array {
        $fields = array(
            'release_id' => (int) ( $listing['release']['id'] ?? 0 ),
            'condition'  => (string) ( $listing['condition'] ?? '' ),
            'price'      => null === $price ? $this->sellerPrice( $listing ) : $price,
            'status'     => $status,
        );
        foreach ( array( 'sleeve_condition', 'comments', 'location' ) as $key ) {
            if ( isset( $listing[ $key ] ) && is_scalar( $listing[ $key ] ) ) {
                $fields[ $key ] = (string) $listing[ $key ];
            }
        }
        if ( isset( $fields['comments'] ) ) {
            $fields['comments'] = NotesText::typed( $fields['comments'] );
        }
        if ( isset( $listing['allow_offers'] ) && is_bool( $listing['allow_offers'] ) ) {
            $fields['allow_offers'] = $listing['allow_offers'];
        }
        foreach ( array( 'weight', 'format_quantity' ) as $key ) {
            // A number, or 'auto' (Discogs estimates it); anything else is left out.
            if ( isset( $listing[ $key ] ) && ( is_int( $listing[ $key ] ) || is_float( $listing[ $key ] ) || 'auto' === $listing[ $key ] ) ) {
                $fields[ $key ] = $listing[ $key ];
            }
        }
        // The seller's own reference stays, whatever it holds; only an empty one gets the shop product id.
        $ownRef                = isset( $listing['external_id'] ) && is_scalar( $listing['external_id'] ) ? (string) $listing['external_id'] : '';
        $fields['external_id'] = '' !== $ownRef ? $ownRef : (string) $productId;
        return $fields;
    }

    /**
     * After an edit: re-reads the listing (or uses the read the caller already
     * made) and compares the seller's own fields with what they were before.
     * How Discogs treats them on an edit is undocumented, so a change is never
     * assumed harmless: it is logged as sync-attention with the old values, to
     * be put back by hand. Notes are compared as typed text, numbers as
     * numbers; a field missing from either read is not compared, and a
     * failing re-read is not an error (the edit itself went through).
     */
    private function checkOwnFields( string $sku, int $listingId, array $before, ?array $after = null ): void {
        if ( null === $after ) {
            try {
                $after = $this->client->getListing( $listingId );
            } catch ( \RuntimeException $e ) {
                return;
            }
        }
        $changed = array();
        foreach ( array( 'comments', 'location', 'allow_offers', 'weight', 'format_quantity', 'sleeve_condition', 'external_id' ) as $key ) {
            if ( ! array_key_exists( $key, $before ) || ! array_key_exists( $key, $after ) ) {
                continue;
            }
            $was = $before[ $key ];
            $now = $after[ $key ];
            if ( 'external_id' === $key && '' === (string) $was ) {
                continue; // an empty reference gets the product id on purpose
            }
            if ( 'comments' === $key && is_scalar( $was ) && is_scalar( $now ) ) {
                $same = NotesText::typed( (string) $was ) === NotesText::typed( (string) $now );
            } elseif ( is_numeric( $was ) && is_numeric( $now ) ) {
                $same = (float) $was === (float) $now;
            } else {
                $same = $was === $now;
            }
            if ( ! $same ) {
                $changed[] = sprintf( '%s was %s, now %s', $key, (string) json_encode( 'comments' === $key && is_scalar( $was ) ? NotesText::typed( (string) $was ) : $was, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), (string) json_encode( $now, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
            }
        }
        if ( array() !== $changed ) {
            $this->log->log( $sku, 'sync-attention', sprintf( 'Discogs changed your own fields of listing %d with this edit — put them back by hand: %s', $listingId, implode( '; ', $changed ) ) );
        }
    }

    /** Number of copies the listing holds; Discogs omits the field for single-copy listings, so default 1. */
    private function quantity( array $listing ): int {
        return (int) ( $listing['quantity'] ?? 1 );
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
        } catch ( UnconfirmedWriteException $e ) {
            // Not sent again (a second Draft for one record): the seller looks first.
            $this->log->log( $sku, 'sync-error', 'Create listing failed: ' . $e->getMessage() . ' — the listing may have been created anyway: check your Drafts on Discogs before you try again' );
            return array( 'outcome' => 'error', 'listing_id' => 0 );
        } catch ( \RuntimeException $e ) {
            $this->log->log( $sku, 'sync-error', 'Create listing failed: ' . $e->getMessage() );
            return array( 'outcome' => 'error', 'listing_id' => 0 );
        }
        $this->log->log( 'RTK-' . $id, 'create-listing', sprintf( 'Draft listing %d created for release %d at %.2f', $id, $fields['release_id'] ?? 0, $fields['price'] ?? 0 ) );
        return array( 'outcome' => 'ok', 'listing_id' => $id );
    }
}
