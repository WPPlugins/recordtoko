<?php
namespace RecordToko;

class ImportRunner {
    private ReleaseEnricher $enricher;
    private ProductMapper $mapper;
    private ProductStore $store;
    private ChangeLogger $log;
    private ?DiscogsClient $client;

    public function __construct( ReleaseEnricher $e, ProductMapper $m, ProductStore $s, ChangeLogger $l, ?DiscogsClient $client = null ) {
        $this->enricher = $e; $this->mapper = $m; $this->store = $s; $this->log = $l; $this->client = $client;
    }

    /**
     * @param bool $stopOnRateLimit rethrow a hard Discogs rate limit instead of
     *        logging it per row and carrying on (the automatic import stops
     *        and tries the rest next run; the manual import keeps going)
     * @return array{create:int,update:int,skip:int,error:int,preview:array,errors:array<string,string>}
     *         errors: sku → reason, for every row that ended in 'error'
     */
    public function run( array $rows, bool $dryRun, bool $stopOnRateLimit = false ): array {
        $sum = array( 'create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0, 'preview' => array(), 'errors' => array() );
        foreach ( $rows as $row ) {
            $sku = 'RTK-' . $row['listing_id'];
            try {
                // Every check that can skip the row first: a skipped row costs no Discogs request.
                $existing = $this->store->findBySku( $sku );
                if ( $existing && array_key_exists( 'owned', $existing ) && ! $existing['owned'] ) {
                    // SKU bestaat maar hoort niet bij een RecordToko-product: nooit overschrijven.
                    $sum['skip']++;
                    $this->log->log( $sku, $dryRun ? 'would-skip' : 'skip', 'SKU belongs to a product not managed by RecordToko — left untouched' );
                    continue;
                }
                $linkedTo = (int) ( $existing['listing_id'] ?? 0 );
                if ( $existing && $linkedTo > 0 && $linkedTo !== (int) $row['listing_id'] ) {
                    // A relisted record keeps its old RTK-{old id} SKU: this row is the old
                    // listing, the product belongs to listing $linkedTo now. Never relink it back.
                    $sum['skip']++;
                    $this->log->log( $sku, $dryRun ? 'would-skip' : 'skip', sprintf( 'the record is linked to listing %d now — this older listing is left alone', $linkedTo ) );
                    continue;
                }
                $carry = 0;
                if ( ! $existing ) {
                    if ( 'Sold' === ( $row['status'] ?? '' ) ) {
                        $sum['skip']++;
                        $this->log->log( $sku, $dryRun ? 'would-skip' : 'skip', 'listing is sold — no product created' );
                        continue;
                    }
                    $removed = $this->store->removedListing( (int) $row['listing_id'] );
                    if ( null !== $removed ) {
                        // This record was in the shop before and left it. An export can be older
                        // than that: only Discogs, read live, may say it is for sale again.
                        $live = $this->liveForSale( (int) $row['listing_id'] );
                        if ( null === $live ) {
                            $sum['skip']++;
                            $this->log->log( $sku, $dryRun ? 'would-skip' : 'skip', 'record was removed from the shop and is not for sale on Discogs now — no product created' );
                            continue;
                        }
                        $row['status']   = 'For Sale';
                        $row['quantity'] = max( 0, (int) ( $live['quantity'] ?? 1 ) );
                        $carry           = max( 0, $removed ); // sold in the shop, still open on Discogs
                    }
                }
                $def = $this->mapper->map( $row, $this->enricher->enrich( $row['release_id'] ) );
                $action   = $existing ? 'update' : 'create';
                if ( $existing && ! empty( $existing['has_own_photo'] ) ) {
                    unset( $def['image_url'] ); // fotoprioriteit: eigen foto wint altijd
                }
                $def = $this->decideStock( $sku, $def, $existing );
                $def = $this->decideStatus( $sku, $def, $existing, (string) ( $row['status'] ?? '' ) );
                if ( $carry > 0 ) {
                    $def['stock']   = max( 0, (int) $def['stock'] - $carry );
                    $def['pending'] = $carry;
                }
                if ( $dryRun ) {
                    $this->log->log( $sku, 'would-' . $action, $def['name'] );
                } elseif ( $existing ) {
                    $this->store->update( $existing['id'], $def );
                    $this->log->log( $sku, 'update', $def['name'] );
                } else {
                    $this->store->create( $def );
                    $this->log->log( $sku, 'create', $def['name'] );
                }
                $sum[ $action ]++;
                $sum['preview'][] = array( 'sku' => $sku, 'action' => $action, 'name' => $def['name'] );
            } catch ( \Throwable $e ) {
                if ( $stopOnRateLimit && $e instanceof RateLimitedException ) {
                    throw $e;
                }
                $sum['error']++;
                $sum['errors'][ $sku ] = $e->getMessage();
                $this->log->log( $sku, 'error', $e->getMessage() );
            }
        }
        return $sum;
    }

    /**
     * The listing as Discogs has it now, when it is for sale; null when it is
     * not (sold, draft, deleted) or cannot be read — then nothing is created.
     */
    private function liveForSale( int $listingId ): ?array {
        if ( null === $this->client ) {
            return null;
        }
        try {
            $live = $this->client->getListing( $listingId );
        } catch ( NotFoundException $e ) {
            return null;
        }
        return 'For Sale' === ( $live['status'] ?? '' ) ? $live : null;
    }

    /**
     * Exemplarenmodel: bepaalt $def['stock'] vóór create/update.
     *
     * N = Discogs-aantal (quantity); alleen een For Sale-listing (status publish)
     * telt mee, anders is de doelvoorraad 0. Doelvoorraad = max( 0, N − pending ).
     *
     * Dezelfde verrekening als ReconcileRunner: een daling van N die niet door
     * gepolde Discogs-verkopen (sales_since) verklaard wordt, betekent dat de
     * verkoper shopverkopen op Discogs verwerkt heeft — pending gaat evenveel
     * omlaag vóór de doelvoorraad berekend wordt.
     *
     * "Verkocht is verkocht": de import verhoogt de voorraad van een bestaand
     * product NOOIT. Een export kan ouder zijn dan de laatste verzoening (een
     * CSV van vorige week, of de laatst klaargezette export): een hoger N in
     * die export bewijst niet dat Discogs nu meer exemplaren heeft. Verhogen
     * doet alleen de dagelijkse verzoening, die live leest. Verlagen mag altijd.
     *
     * De bookkeeping (pending, last_qty, sales_since) is van de verzoening; de
     * import leest haar alleen. Voor een bestaand product stuurt de import dus
     * géén last_qty mee. Alleen een nieuw product start met last_qty = N (de
     * store zet pending op 0).
     */
    private function decideStock( string $sku, array $def, ?array $existing ): array {
        $n      = (int) $def['quantity'];
        $target = 'publish' === $def['status'] ? $n : 0;
        if ( ! $existing ) {
            $def['stock']    = $target;
            $def['last_qty'] = $n;
            return $def;
        }
        $current    = (int) ( $existing['stock'] ?? 0 );
        $lastQty    = max( 0, (int) ( $existing['last_qty'] ?? 0 ) );
        $pending    = $this->openRemovals( $n, $existing );
        if ( 'publish' === $def['status'] && 0 === $lastQty && 0 === $pending && $current > $n
            && ! empty( $existing['from_shop'] ) && false !== ( $existing['managed'] ?? true ) ) {
            // A listing made from the shop holds one copy; the shop may hold more. Until the
            // seller raises the quantity on Discogs the shop is right: the reconcile keeps the
            // stock and leaves the listing unread (ReconcileRunner::shopAhead()), and so does
            // the import (0.7.6).
            $def['stock'] = $current;
            unset( $def['last_qty'] );
            $this->log->log( $sku, 'import-hold', sprintf(
                'shop stock kept at %d — listed from the shop with %d copies, Discogs holds %d; raise the quantity on Discogs, the daily reconcile reads it then',
                $current, $current, $n
            ) );
            return $def;
        }
        $target = max( 0, $target - $pending );
        if ( $target > $current ) {
            $target = $current;
            $this->log->log( $sku, 'import-hold', sprintf( 'shop stock kept at %d — %s', $current, 0 === $lastQty
                ? 'listing never read before; the daily reconcile sets the stock from the Discogs quantity and the shop sales on record'
                : ( $n > $lastQty
                    ? 'the export may be older than the last reconcile; the daily reconcile raises the stock when Discogs really holds more'
                    : 'Discogs quantity did not rise (sold is sold)' ) ) );
        }
        $def['stock'] = $target;
        unset( $def['last_qty'] );
        return $def;
    }

    /**
     * Shop-side removals still open on Discogs for an existing product, after
     * the drop in N that Discogs sales do not explain (see decideStock()).
     */
    private function openRemovals( int $n, array $existing ): int {
        $lastQty    = max( 0, (int) ( $existing['last_qty'] ?? 0 ) );
        $pending    = max( 0, (int) ( $existing['pending'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $existing['sales_since'] ?? 0 ) );
        if ( $lastQty > 0 ) {
            $pending = max( 0, $pending - max( 0, ( $lastQty - $n ) - $salesSince ) );
        }
        return $pending;
    }

    /**
     * A listing that is not For Sale makes the product a draft — except a
     * Draft while shop-side removals are still open on it (0.7.6): that is
     * RecordToko's own push pausing the listing after a shop sale, not the
     * seller taking it offline. The published product stays published, sold
     * out (decideStock() already gave it no stock), so its page stays and a
     * cancelled order can bring the copy back into view.
     *
     * A record still under review (a Draft made on the List tab that the
     * seller has not published yet) is left alone: the store keeps its status
     * and stock, and only a For Sale row ends its review.
     */
    private function decideStatus( string $sku, array $def, ?array $existing, string $rowStatus ): array {
        if ( ! $existing || ! empty( $existing['in_review'] ) || 'draft' !== $def['status'] || 'Draft' !== $rowStatus || ! ( $existing['published'] ?? true ) ) {
            return $def;
        }
        $open = $this->openRemovals( (int) $def['quantity'], $existing );
        if ( $open > 0 ) {
            $def['status'] = 'publish';
            $this->log->log( $sku, 'import-hold', sprintf(
                'product kept published, sold out — the listing is a Draft on Discogs while %d shop-side removal%s still open there',
                $open, 1 === $open ? ' is' : 's are'
            ) );
        }
        return $def;
    }
}
