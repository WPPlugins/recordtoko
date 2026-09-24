<?php
namespace RecordToko;

class ImportRunner {
    private ReleaseEnricher $enricher;
    private ProductMapper $mapper;
    private ProductStore $store;
    private ChangeLogger $log;

    public function __construct( ReleaseEnricher $e, ProductMapper $m, ProductStore $s, ChangeLogger $l ) {
        $this->enricher = $e; $this->mapper = $m; $this->store = $s; $this->log = $l;
    }

    public function run( array $rows, bool $dryRun ): array {
        $sum = array( 'create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0, 'preview' => array() );
        foreach ( $rows as $row ) {
            $sku = 'RTK-' . $row['listing_id'];
            try {
                $def      = $this->mapper->map( $row, $this->enricher->enrich( $row['release_id'] ) );
                $existing = $this->store->findBySku( $sku );
                if ( $existing && array_key_exists( 'owned', $existing ) && ! $existing['owned'] ) {
                    // SKU bestaat maar hoort niet bij een RecordToko-product: nooit overschrijven.
                    $sum['skip']++;
                    $this->log->log( $sku, $dryRun ? 'would-skip' : 'skip', 'SKU belongs to a product not managed by RecordToko — left untouched' );
                    continue;
                }
                $action   = $existing ? 'update' : 'create';
                if ( $existing && ! empty( $existing['has_own_photo'] ) ) {
                    unset( $def['image_url'] ); // fotoprioriteit: eigen foto wint altijd
                }
                $def = $this->decideStock( $sku, $def, $existing );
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
                $sum['error']++;
                $this->log->log( $sku, 'error', $e->getMessage() );
            }
        }
        return $sum;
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
     * "Verkocht is verkocht": de shopvoorraad wordt alleen verhóógd als N op
     * Discogs echt gestegen is boven het laatst gelezen aantal. Is de listing nog
     * nooit gelezen (last_qty 0), dan houden we de bestaande voorraad aan (de
     * verzoening initialiseert pending). Verlagen mag altijd.
     *
     * De bookkeeping (pending, last_qty, sales_since) is van de verzoening; de
     * import leest haar alleen. Voor een bestaand product stuurt de import dus
     * géén last_qty mee: bij 0 moet de first-read van de reconcile nog kunnen
     * draaien, en een vers last_qty zónder bijgewerkte pending/sales_since zou
     * de volgende verzoening op het verkeerde been zetten. Alleen een nieuw
     * product start met last_qty = N (de store zet pending op 0).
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
        $pending    = max( 0, (int) ( $existing['pending'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $existing['sales_since'] ?? 0 ) );
        if ( $lastQty > 0 ) {
            $adjustment = max( 0, ( $lastQty - $n ) - $salesSince );
            $pending    = max( 0, $pending - $adjustment );
        }
        $target = max( 0, $target - $pending );
        if ( $target > $current && ! ( $lastQty > 0 && $n > $lastQty ) ) {
            $target = $current;
            $this->log->log( $sku, 'import-hold', sprintf( 'shop stock kept at %d — %s', $current, 0 === $lastQty
                ? sprintf( 'listing never read before; reconcile will initialise pending to %d', max( 0, $n - $current ) )
                : 'Discogs quantity did not rise (sold is sold)' ) );
        }
        $def['stock'] = $target;
        unset( $def['last_qty'] );
        return $def;
    }
}
