<?php
namespace RecordToko;

/**
 * Applies sale events from the OrderPoller to the shop.
 *
 * Regels:
 * - Eén plaat = voorraad 1; een Discogs-verkoop zet de voorraad altijd op 0
 *   (nooit stock-1, dus nooit negatief).
 * - Dubbelverkoop (al uitverkocht in de shop) wordt alleen gemeld — de engine
 *   annuleert NOOIT zelf een order; dat blijft een menselijke beslissing.
 * - Practice mode: geen enkele muterende actie, alleen dezelfde logregel met
 *   " (practice mode)" achter de action.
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

        if ( $existing['stock'] <= 0 ) {
            $this->log->log( $sku, 'sync-conflict', 'sold on Discogs but already sold out in the shop — first paid wins — consider cancelling Discogs order ' . $orderId . ' (Item Unavailable) if the shop order was paid first' );
            return 'conflict';
        }

        if ( $this->practice ) {
            $this->log->log( $sku, 'discogs-sale (practice mode)', 'sold on Discogs (order ' . $orderId . ') — would set stock to 0' );
        } else {
            // Altijd naar 0, nooit stock-1: voorraad kan zo nooit negatief worden.
            $this->store->setStock( $existing['id'], 0 );
            $this->log->log( $sku, 'discogs-sale', 'sold on Discogs (order ' . $orderId . ') — stock set to 0' );
        }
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
