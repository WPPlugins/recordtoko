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
}
