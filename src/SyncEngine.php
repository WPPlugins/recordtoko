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

        if ( $stock <= 0 ) {
            // Discogs verkocht er wél één: tellen, anders kan de verzoening de
            // N-daling op Discogs niet verklaren. Voorraad blijft ongemoeid.
            $this->store->updateSyncState( $id, array( 'sales_since' => $salesSince + 1 ) );
            $this->log->log( $sku, 'sync-conflict', 'sold on Discogs but already sold out in the shop — first paid wins — consider cancelling Discogs order ' . $orderId . ' (Item Unavailable) if the shop order was paid first' );
            return 'conflict';
        }

        // Eén exemplaar per orderregel; stock > 0 hier, dus nooit negatief.
        $newStock = $stock - 1;
        if ( $this->practice ) {
            $this->log->log( $sku, 'discogs-sale (practice mode)', 'sold on Discogs (order ' . $orderId . ') — would set stock ' . $stock . ' → ' . $newStock );
        } else {
            $this->store->setStock( $id, $newStock );
            $this->log->log( $sku, 'discogs-sale', 'sold on Discogs (order ' . $orderId . ') — stock ' . $stock . ' → ' . $newStock );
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
     * @param array $events OrderPoller events, oldest first.
     * @return array{sold:int,conflict:int,cancelled:int,unknown:int,foreign:int}
     */
    public function applyAll( array $events ): array {
        $sum = array( 'sold' => 0, 'conflict' => 0, 'cancelled' => 0, 'unknown' => 0, 'foreign' => 0 );
        foreach ( $events as $event ) {
            $sum[ $this->applyDiscogsSale( $event ) ]++;
        }
        return $sum;
    }
}
