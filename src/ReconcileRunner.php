<?php
namespace RecordToko;

/**
 * Daily full reconciliation between the Discogs inventory and the shop,
 * on the copies model.
 *
 * A listing carries N copies (Discogs "quantity"). Per product the plugin
 * keeps: stock (shop), pending (shop-side removals — sales, manual
 * reductions — not yet reflected on Discogs), last_qty (N as last read,
 * 0 = never read) and sales_since (Discogs sales applied since the last
 * reconcile). Target stock = max(0, N − pending).
 *
 * Hard rule "sold is sold": stock only ever goes UP when Discogs shows more
 * copies than the shop plus its pending removals account for — never on
 * status alone.
 *
 *   Sold      → definitive: stock to 0, listing link archived (detach),
 *               counters reset.
 *   For Sale  → first read (last_qty 0): take the shop as truth, record the
 *               difference as pending, touch no stock.
 *               Otherwise: drops in N not explained by Discogs sales mean
 *               the seller processed shop sales by hand → reduce pending;
 *               then fix stock to the target when it differs.
 *   Draft /   → with the "offline listings count as sold out" setting on:
 *   Expired     stock to 0, link kept (the listing still exists), N kept as
 *               last_qty so a later For Sale restores the copies through
 *               the normal target rule. Exception: a Draft the seller created
 *               FROM the shop and has not published yet (in_review) was never
 *               for sale on Discogs, so it stays for sale in the shop and is
 *               handled as "other". Setting off: see "other".
 *   other     → flag for a human when the shop still holds stock; never
 *               touch it. Bookkeeping (last_qty) is kept current.
 *
 * Missing pass: a listing the seller DELETED on Discogs never shows up in
 * the inventory, so the loop above would never see it. After the loop every
 * linked product whose listing was not returned is checked one by one with
 * getListing(): 404 → the listing is gone → stock 0 and detach
 * ('listing-gone'); a listing that does exist (pagination missed it) goes
 * through the same rules as the main loop; any other error is logged and
 * retried tomorrow. Safety brake: when more than 25 linked records — or
 * more than 5% of them — are missing, that smells like an API problem and
 * nothing is processed.
 *
 * Practice mode: no stock writes, no detach; bookkeeping IS updated so the
 * counters stay right. Practice log rows carry " (practice mode)".
 */
class ReconcileRunner {
    /** Statuses that mean "not for sale right now" while the listing still exists. */
    private const OFFLINE_STATUSES = array( 'Draft', 'Expired' );
    /** Missing pass brake: more than max(BRAKE_MIN_COUNT, BRAKE_FRACTION × linked) missing = do nothing. */
    private const BRAKE_MIN_COUNT = 25;
    private const BRAKE_FRACTION  = 0.05;

    private DiscogsClient $client;
    private ProductStore $store;
    private ChangeLogger $log;
    private bool $practice;
    private bool $offlineMeansSoldOut;

    public function __construct( DiscogsClient $client, ProductStore $store, ChangeLogger $log, bool $practice, bool $offlineMeansSoldOut = false ) {
        $this->client              = $client;
        $this->store               = $store;
        $this->log                 = $log;
        $this->practice            = $practice;
        $this->offlineMeansSoldOut = $offlineMeansSoldOut;
    }

    /**
     * @return array{checked:int,fixed:int,attention:int,unknown:int,detached:int,shop_sold_open:int,missing:int,gone:int,error:int,brake:bool}
     *   checked  listings looked at (inventory rows plus missing ones fetched one by one)
     *   missing  linked records the inventory did not return
     *   gone     of those: deleted on Discogs (404) → stock 0, link archived
     *   error    of those: could not be checked today, left untouched
     *   brake    true when the missing pass was skipped as a precaution
     */
    public function run( string $username ): array {
        $sum  = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false );
        $seen = array();
        foreach ( $this->client->getUserInventory( $username ) as $listing ) {
            $listingId          = (int) ( $listing['id'] ?? 0 );
            $seen[ $listingId ] = true;
            $this->processListing( $listingId, $listing, $sum );
        }
        $this->missingPass( $seen, $sum );
        $this->log->log( '-', 'reconcile', $this->summaryLine( $sum ) );
        return $sum;
    }

    /**
     * Applies the reconcile rules to one listing, whether it came from the
     * inventory or from a one-by-one getListing() in the missing pass.
     *
     * @param array $listing raw listing object: status, quantity (id not needed)
     * @param array $sum     running totals, updated in place
     */
    private function processListing( int $listingId, array $listing, array &$sum ): void {
        $sum['checked']++;
        $status  = (string) ( $listing['status'] ?? '' );
        $qty     = isset( $listing['quantity'] ) ? (int) $listing['quantity'] : 1;
        $sku     = 'RTK-' . $listingId;
        $product = $this->store->findBySku( $sku );
        if ( null === $product || ( array_key_exists( 'owned', $product ) && ! $product['owned'] ) ) {
            $sum['unknown']++; // summarised at the end, not logged per item
            return;
        }
        $productId  = (int) $product['id'];
        $stock      = (int) ( $product['stock'] ?? 0 );
        $pending    = max( 0, (int) ( $product['pending'] ?? 0 ) );
        $lastQty    = max( 0, (int) ( $product['last_qty'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $product['sales_since'] ?? 0 ) );

        if ( 'Sold' === $status ) {
            if ( $stock > 0 ) {
                $this->fix( $sku, $productId, 0, 'Discogs listing sold out — stock set to 0' );
                $sum['fixed']++;
            }
            $this->detach( $sku, $productId, sprintf(
                'listing %d is sold on Discogs — link archived; the record can be listed again when stock returns',
                $listingId
            ) );
            $sum['detached']++;
            return;
        }

        if ( 'For Sale' === $status ) {
            if ( 0 === $lastQty ) {
                // First read: the shop is taken as truth, nothing is restored or removed.
                $newPending = max( 0, $qty - $stock );
                $this->store->updateSyncState( $productId, array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 ) );
                if ( $newPending > 0 ) {
                    $this->log->log( $sku, 'reconcile-init', sprintf(
                        'first read: Discogs %d, shop %d → %s recorded',
                        $qty, $stock, $this->removals( $newPending )
                    ) );
                }
                $sum['shop_sold_open'] += $newPending;
                return;
            }
            // Drops in N that Discogs sales do not explain = the seller applied shop sales on Discogs.
            $adjustment = max( 0, ( $lastQty - $qty ) - $salesSince );
            $newPending = max( 0, $pending - $adjustment );
            $target     = max( 0, $qty - $newPending );
            if ( $stock !== $target ) {
                $this->fix( $sku, $productId, $target, sprintf(
                    'Discogs %d, %s → stock %d (was %d)',
                    $qty, $this->removals( $newPending ), $target, $stock
                ) );
                $sum['fixed']++;
            }
            $this->store->updateSyncState( $productId, array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 ) );
            $sum['shop_sold_open'] += $newPending;
            return;
        }

        if ( $this->offlineMeansSoldOut && in_array( $status, self::OFFLINE_STATUSES, true ) && empty( $product['in_review'] ) ) {
            // Not for sale on Discogs = not for sale in the shop. The listing still exists, so
            // the link stays. last_qty keeps N as read (NOT 0: 0 means "first read", which would
            // take the empty shop as truth); pending is left alone. When the listing comes back
            // For Sale, the target max(0, N − pending) brings the copies back through the rule
            // above. A Draft set by the plugin's own push already has stock 0 → nothing to fix.
            // A Draft created from the shop for review (in_review) is skipped here: that record
            // is for sale in the shop and was never for sale on Discogs, so "offline" says
            // nothing about a sale — it falls through to the attention rule below.
            if ( $stock > 0 ) {
                $this->fix( $sku, $productId, 0, sprintf(
                    'listing is %s on Discogs — stock set to 0 (offline listings count as sold out)',
                    $status
                ) );
                $sum['fixed']++;
            }
            $this->store->updateSyncState( $productId, array( 'last_qty' => $qty, 'sales_since' => 0 ) );
            return;
        }

        // Draft/Expired/Deleted/Suspended/Violation with shop stock: never touch, only flag.
        if ( $stock > 0 ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing status is "%s" on Discogs while shop stock is %d — no automatic action taken',
                $status, $stock
            ) );
            $sum['attention']++;
        }
        $this->store->updateSyncState( $productId, array( 'last_qty' => $qty, 'sales_since' => 0 ) );
    }

    /**
     * Linked products whose listing the inventory did not return. Each one is
     * confirmed with getListing() before anything happens to it.
     *
     * @param array<int,bool> $seen listing ids the inventory did return
     */
    private function missingPass( array $seen, array &$sum ): void {
        $linked  = $this->store->linkedProducts();
        $missing = array();
        foreach ( $linked as $product ) {
            $listingId = (int) ( $product['listing_id'] ?? 0 );
            if ( $listingId > 0 && ! isset( $seen[ $listingId ] ) ) {
                $missing[] = $product;
            }
        }
        $sum['missing'] = count( $missing );
        if ( 0 === count( $missing ) ) {
            return;
        }
        $limit = max( self::BRAKE_MIN_COUNT, (int) ceil( self::BRAKE_FRACTION * count( $linked ) ) );
        if ( count( $missing ) > $limit ) {
            $sum['brake'] = true;
            $this->log->log( '-', 'reconcile-attention', sprintf(
                '%d linked records are missing from the Discogs inventory (%d%% of %d) — looks like an API problem, nothing changed; will retry tomorrow',
                count( $missing ), (int) round( 100 * count( $missing ) / count( $linked ) ), count( $linked )
            ) );
            return;
        }
        foreach ( $missing as $product ) {
            $listingId = (int) $product['listing_id'];
            $sku       = (string) $product['sku'];
            try {
                $listing = $this->client->getListing( $listingId );
            } catch ( NotFoundException $e ) {
                $this->gone( $sku, (int) $product['id'], $listingId, (int) ( $product['stock'] ?? 0 ) );
                $sum['gone']++;
                continue;
            } catch ( RateLimitedException $e ) {
                throw $e; // hard rate limit: abort the whole run, do not keep hammering
            } catch ( \RuntimeException $e ) {
                $this->log->log( $sku, 'sync-error', sprintf(
                    'listing %d is missing from the inventory but could not be checked (%s) — left untouched, will retry tomorrow',
                    $listingId, $e->getMessage()
                ) );
                $sum['error']++;
                continue;
            }
            // The listing does exist (pagination missed it): same rules as the main loop.
            $this->processListing( $listingId, $listing, $sum );
        }
    }

    /** Listing deleted on Discogs (404): like Sold — stock 0 and the link archived. */
    private function gone( string $sku, int $productId, int $listingId, int $stock ): void {
        if ( $stock > 0 ) {
            $this->fix( $sku, $productId, 0, sprintf( 'listing %d no longer exists on Discogs — stock set to 0', $listingId ), 'listing-gone' );
        }
        $this->detach( $sku, $productId, sprintf(
            'listing %d no longer exists on Discogs — link archived; the record can be listed again when stock returns',
            $listingId
        ) );
    }

    /** Applies a stock fix, or in practice mode only logs what would have happened. */
    private function fix( string $sku, int $productId, int $qty, string $detail, string $action = 'reconcile-fix' ): void {
        if ( ! $this->practice ) {
            $this->store->setStock( $productId, $qty );
        }
        $this->log->log( $sku, $action . ( $this->practice ? ' (practice mode)' : '' ), $detail );
    }

    /**
     * Archives the listing link of a listing that is definitively over (sold,
     * or deleted on Discogs) and resets the counters. Structural change, so
     * practice mode only logs it.
     */
    private function detach( string $sku, int $productId, string $detail ): void {
        if ( ! $this->practice ) {
            $this->store->updateSyncState( $productId, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
        }
        $this->log->log( $sku, 'listing-detached' . ( $this->practice ? ' (practice mode)' : '' ), $detail );
    }

    private function summaryLine( array $sum ): string {
        $line = sprintf(
            'checked %d listings: %d fixed, %d attention, %d unknown, %d detached, %d shop-side removals still open on Discogs; %d linked records missing from the inventory',
            $sum['checked'], $sum['fixed'], $sum['attention'], $sum['unknown'], $sum['detached'], $sum['shop_sold_open'], $sum['missing']
        );
        if ( $sum['brake'] ) {
            return $line . ' — safety brake on, nothing changed';
        }
        return $line . sprintf( ': %d gone, %d could not be checked', $sum['gone'], $sum['error'] );
    }

    /** "1 unreflected shop-side removal" / "2 unreflected shop-side removals". */
    private function removals( int $n ): string {
        return sprintf( '%d unreflected shop-side removal%s', $n, 1 === $n ? '' : 's' );
    }
}
