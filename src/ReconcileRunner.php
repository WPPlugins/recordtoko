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
 *   other     → flag for a human when the shop still holds stock; never
 *               touch it. Bookkeeping (last_qty) is kept current.
 *
 * Practice mode: no stock writes, no detach; bookkeeping IS updated so the
 * counters stay right. Practice log rows carry " (practice mode)".
 */
class ReconcileRunner {
    private DiscogsClient $client;
    private ProductStore $store;
    private ChangeLogger $log;
    private bool $practice;

    public function __construct( DiscogsClient $client, ProductStore $store, ChangeLogger $log, bool $practice ) {
        $this->client   = $client;
        $this->store    = $store;
        $this->log      = $log;
        $this->practice = $practice;
    }

    /** @return array{checked:int,fixed:int,attention:int,unknown:int,detached:int,shop_sold_open:int} */
    public function run( string $username ): array {
        $sum = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'shop_sold_open' => 0 );
        foreach ( $this->client->getUserInventory( $username ) as $listing ) {
            $sum['checked']++;
            $status    = (string) ( $listing['status'] ?? '' );
            $listingId = (int) ( $listing['id'] ?? 0 );
            $qty       = isset( $listing['quantity'] ) ? (int) $listing['quantity'] : 1;
            $sku       = 'RTK-' . $listingId;
            $product   = $this->store->findBySku( $sku );
            if ( null === $product || ( array_key_exists( 'owned', $product ) && ! $product['owned'] ) ) {
                $sum['unknown']++; // summarised at the end, not logged per item
                continue;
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
                $this->detach( $sku, $productId, $listingId );
                $sum['detached']++;
                continue;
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
                    continue;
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
                continue;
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
        $this->log->log( '-', 'reconcile', sprintf(
            'checked %d listings: %d fixed, %d attention, %d unknown, %d detached, %d shop-side removals still open on Discogs',
            $sum['checked'], $sum['fixed'], $sum['attention'], $sum['unknown'], $sum['detached'], $sum['shop_sold_open']
        ) );
        return $sum;
    }

    /** Applies a stock fix, or in practice mode only logs what would have happened. */
    private function fix( string $sku, int $productId, int $qty, string $detail ): void {
        if ( ! $this->practice ) {
            $this->store->setStock( $productId, $qty );
        }
        $action = 'reconcile-fix' . ( $this->practice ? ' (practice mode)' : '' );
        $this->log->log( $sku, $action, $detail );
    }

    /**
     * Archives the listing link of a definitively sold listing and resets the
     * counters. Structural change, so practice mode only logs it.
     */
    private function detach( string $sku, int $productId, int $listingId ): void {
        if ( ! $this->practice ) {
            $this->store->updateSyncState( $productId, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
        }
        $action = 'listing-detached' . ( $this->practice ? ' (practice mode)' : '' );
        $this->log->log( $sku, $action, sprintf(
            'listing %d is sold on Discogs — link archived; the record can be listed again when stock returns',
            $listingId
        ) );
    }

    /** "1 unreflected shop-side removal" / "2 unreflected shop-side removals". */
    private function removals( int $n ): string {
        return sprintf( '%d unreflected shop-side removal%s', $n, 1 === $n ? '' : 's' );
    }
}
