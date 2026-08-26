<?php
namespace RecordToko;

/**
 * Daily full reconciliation between the Discogs inventory and the shop.
 *
 * Hard rules only: a sold listing empties shop stock, a for-sale listing
 * restores it. Every other status is flagged for a human, never touched.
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

    /** @return array{checked:int,fixed:int,attention:int,unknown:int} */
    public function run( string $username ): array {
        $sum = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0 );
        foreach ( $this->client->getUserInventory( $username ) as $listing ) {
            $sum['checked']++;
            $status  = (string) ( $listing['status'] ?? '' );
            $sku     = 'RTK-' . (int) ( $listing['id'] ?? 0 );
            $product = $this->store->findBySku( $sku );
            if ( null === $product || ( array_key_exists( 'owned', $product ) && ! $product['owned'] ) ) {
                $sum['unknown']++; // summarised at the end, not logged per item
                continue;
            }
            $stock = (int) ( $product['stock'] ?? 0 );
            if ( 'Sold' === $status && $stock > 0 ) {
                $this->fix( $sku, (int) $product['id'], 0, 'Discogs listing sold — stock set to 0' );
                $sum['fixed']++;
            } elseif ( 'For Sale' === $status && $stock <= 0 ) {
                $this->fix( $sku, (int) $product['id'], 1, 'listing is for sale on Discogs — stock restored to 1' );
                $sum['fixed']++;
            } elseif ( 'Sold' !== $status && 'For Sale' !== $status && $stock > 0 ) {
                // Draft/Expired/Deleted/Suspended/Violation with shop stock: never touch, only flag.
                $this->log->log( $sku, 'reconcile-attention', sprintf(
                    'listing status is "%s" on Discogs while shop stock is %d — no automatic action taken',
                    $status, $stock
                ) );
                $sum['attention']++;
            }
        }
        $this->log->log( '-', 'reconcile', sprintf(
            'checked %d listings: %d fixed, %d attention, %d unknown',
            $sum['checked'], $sum['fixed'], $sum['attention'], $sum['unknown']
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
}
