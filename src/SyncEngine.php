<?php
namespace RecordToko;

/**
 * Applies sale events from the OrderPoller to the shop.
 *
 * Regels (exemplarenmodel):
 * - Eén event = één orderregel = één verkocht exemplaar: de shopvoorraad gaat
 *   met 1 omlaag (3 → 2), pas het laatste exemplaar maakt de voorraad 0.
 *   Hetzelfde listing-ID kan in één order herhaald voorkomen; elke event wordt
 *   apart verwerkt en ziet de voorraad zoals de vorige event die achterliet.
 * - De voorraad wordt nooit negatief: bij stock <= 0 is elke verkoop een
 *   conflict (dubbelverkoop). Die wordt alleen gemeld — de engine annuleert
 *   NOOIT zelf een order; dat blijft een menselijke beslissing.
 * - Bookkeeping: elke verwerkte Discogs-verkoop (ook een conflict) verhoogt
 *   sales_since met 1, zodat de dagelijkse verzoening de daling van N op
 *   Discogs kan verklaren en niet als "onbekend verschil" ziet.
 * - Practice mode: geen stock-writes, wél bookkeeping (de tellers moeten ook
 *   in de oefenstand kloppen), en dezelfde logregel met " (practice mode)"
 *   achter de action.
 */
class SyncEngine {
    private ProductStore $store;
    private ChangeLogger $log;
    private bool $practice;

    public function __construct( ProductStore $store, ChangeLogger $log, bool $practice ) {
        $this->store    = $store;
        $this->log      = $log;
        $this->practice = $practice;
    }

    /**
     * @param array $event OrderPoller event: order_id, listing_id (int), status, created.
     * @return string One of 'sold', 'conflict', 'cancelled', 'unknown', 'foreign'.
     */
    public function applyDiscogsSale( array $event ): string {
        $orderId = (string) $event['order_id'];
        $sku     = 'RTK-' . $event['listing_id'];

        if ( strpos( (string) $event['status'], 'Cancelled' ) === 0 ) {
            // Geen voorraadwijziging: de dagelijkse verzoening herstelt de
            // voorraad vanzelf als de plaat weer te koop komt.
            $this->log->log( $sku, 'discogs-order-cancelled', 'Discogs order ' . $orderId . ' was cancelled — stock left unchanged (daily reconciliation restores it if relisted)' );
            return 'cancelled';
        }

        $existing = $this->store->findBySku( $sku );
        if ( null === $existing ) {
            if ( $this->countedInTheTrash( $event, $orderId ) ) {
                return 'unknown';
            }
            $this->log->log( $sku, 'sync-skip', 'no product for listing ' . $event['listing_id'] . ' (order ' . $orderId . ')' );
            return 'unknown';
        }

        if ( array_key_exists( 'owned', $existing ) && ! $existing['owned'] ) {
            $this->log->log( $sku, 'sync-skip', 'foreign SKU, not ours — left untouched (order ' . $orderId . ')' );
            return 'foreign';
        }

        // A relisted record keeps its old RTK SKU: a late order for the old listing
        // must not land on the new link.
        $linkedTo = (int) ( $existing['listing_id'] ?? 0 );
        if ( $linkedTo > 0 && $linkedTo !== (int) $event['listing_id'] ) {
            $this->log->log( $sku, 'sync-skip', sprintf( 'the record is linked to listing %d now — order %s for the old listing left alone', $linkedTo, $orderId ) );
            return 'unknown';
        }

        $id         = (int) $existing['id'];
        $stock      = (int) $existing['stock'];
        $salesSince = (int) ( $existing['sales_since'] ?? 0 );
        if ( false === ( $existing['managed'] ?? true ) && ( $existing['in_stock'] ?? true ) ) {
            // Unmanaged stock reads 0 but is "in stock": count nothing, just take it off sale.
            // (Unmanaged and out of stock falls through to the conflict below: sold twice.)
            if ( $this->practice ) {
                $this->log->log( $sku, 'discogs-sale (practice mode)', 'sold on Discogs (order ' . $orderId . ') — would set the record out of stock (stock not managed)' );
            } else {
                $this->store->setStock( $id, 0 );
                $this->log->log( $sku, 'discogs-sale', 'sold on Discogs (order ' . $orderId . ') — record set out of stock (stock not managed)' );
            }
            $this->store->updateSyncState( $id, array( 'sales_since' => $salesSince + 1 ) );
            return 'sold';
        }

        // Placed before the record was added to the shop (0.7.6): its quantity there may
        // count this sale already (Discogs → shop was off meanwhile). Applied all the same,
        // as a sale the import did not count must not stay for sale; the line says so.
        $before = $this->placedBefore( $event, $existing );
        if ( $stock <= 0 ) {
            return $this->soldTwice( $sku, $id, $orderId, $salesSince, $before );
        }

        // Eén exemplaar per orderregel; stock > 0 hier, dus nooit negatief.
        $newStock = $stock - 1;
        if ( $this->practice ) {
            $this->log->log( $sku, 'discogs-sale (practice mode)', 'sold on Discogs (order ' . $orderId . ') — would set stock ' . $stock . ' → ' . $newStock );
        } else {
            if ( $this->store instanceof StockDecrementStore ) {
                // One copy off in one relative write (0.7.6): a shop sale saved since the
                // read above is not written over by the stock computed from that read.
                $after = $this->store->takeOneCopy( $id );
                if ( null === $after ) {
                    return $this->soldTwice( $sku, $id, $orderId, $salesSince, $before ); // a shop sale took the last copy first
                }
                $stock    = $after + 1;
                $newStock = $after;
            } else {
                $this->store->setStock( $id, $newStock );
            }
            $this->log->log( $sku, 'discogs-sale', 'sold on Discogs (order ' . $orderId . ') — stock ' . $stock . ' → ' . $newStock
                . ( $before ? ' (placed before this record was added to the shop: if the import counted this sale already, the daily reconciliation puts the copy back)' : '' ) );
        }
        $fields = array( 'sales_since' => $salesSince + 1 );
        if ( ! $this->practice ) {
            // This sale really took a shop copy: the first read must not mistake the
            // empty shop for a sale at home.
            $fields['took_since'] = (int) ( $existing['took_since'] ?? 0 ) + 1;
        }
        $this->store->updateSyncState( $id, $fields );
        return 'sold';
    }

    /**
     * Sold on Discogs while the shop has no copy left: a double sale. Counted
     * (the reconcile must be able to explain the drop in N on Discogs), the
     * stock left as it is, and only reported: cancelling stays a human call.
     */
    private function soldTwice( string $sku, int $id, string $orderId, int $salesSince, bool $placedBefore = false ): string {
        // Discogs verkocht er wél één: tellen, anders kan de verzoening de
        // N-daling op Discogs niet verklaren. Voorraad blijft ongemoeid.
        $this->store->updateSyncState( $id, array( 'sales_since' => $salesSince + 1 ) );
        $advice = 'consider cancelling Discogs order ' . $orderId . ' (Item Unavailable) if the shop order was paid first';
        $this->log->log( $sku, 'sync-conflict', $placedBefore
            ? 'sold on Discogs (order ' . $orderId . ', placed before this record was added to the shop) while the shop is sold out — if the import already counted this sale, nothing was sold twice and the daily reconciliation sets the stock from Discogs; otherwise first paid wins — ' . $advice
            : sprintf( 'sold on Discogs but already sold out in the shop — first paid wins — consider cancelling Discogs order %s (Item Unavailable) if the shop order was paid first', $orderId ) ); // as in RecordToko_Log_Text, so it shows translated
        return 'conflict';
    }

    /**
     * A sale of a record in the trash (0.7.6): counted on it — bookkeeping
     * only, no stock write — so that if the record is restored, the
     * reconcile explains the drop on Discogs by this sale instead of taking
     * it for an open shop sale settled by hand.
     */
    private function countedInTheTrash( array $event, string $orderId ): bool {
        if ( ! $this->store instanceof TrashedProductStore ) {
            return false;
        }
        $trashed = $this->store->findTrashed( (int) $event['listing_id'] );
        if ( null === $trashed || ( array_key_exists( 'owned', $trashed ) && ! $trashed['owned'] ) ) {
            return false;
        }
        $this->store->updateSyncState( (int) $trashed['id'], array( 'sales_since' => (int) ( $trashed['sales_since'] ?? 0 ) + 1 ) );
        $this->log->log( 'RTK-' . $event['listing_id'], 'sync-skip', sprintf( 'the record of listing %d is in the trash — the sale (order %s) is counted on it, so its stock is put right if it is restored', (int) $event['listing_id'], $orderId ) );
        return true;
    }

    /** The order was placed before the product was added to the shop (both known). */
    private function placedBefore( array $event, array $existing ): bool {
        $added  = (int) ( $existing['created'] ?? 0 );
        $placed = strtotime( (string) ( $event['created'] ?? '' ) );
        return $added > 0 && false !== $placed && $placed < $added;
    }

    /**
     * Each sale on its own (0.7.6): one that cannot be applied — a product
     * save that throws, through another plugin's hook or a database error —
     * is logged and handed back in 'failed', and the rest carry on. The
     * OrderPoller tries the failed ones again with the next order check.
     *
     * @param array $events OrderPoller events, oldest first.
     * @return array{sold:int,conflict:int,cancelled:int,unknown:int,foreign:int,failed:array<int,array>}
     */
    public function applyAll( array $events ): array {
        $sum = array( 'sold' => 0, 'conflict' => 0, 'cancelled' => 0, 'unknown' => 0, 'foreign' => 0, 'failed' => array() );
        foreach ( $events as $event ) {
            try {
                $sum[ $this->applyDiscogsSale( $event ) ]++;
            } catch ( \Throwable $e ) {
                $sum['failed'][] = $event;
                $this->log->log( 'RTK-' . (int) ( $event['listing_id'] ?? 0 ), 'sync-error', sprintf(
                    'Discogs order %s: the sale could not be applied in the shop (%s) — tried again with the next order check',
                    (string) ( $event['order_id'] ?? '' ),
                    $e->getMessage()
                ) );
            }
        }
        return $sum;
    }
}
