<?php
namespace RecordToko;

class ProductMapper {
    private PriceEngine $prices;
    public function __construct( PriceEngine $prices ) { $this->prices = $prices; }

    public function map( array $listing, array $release, ?float $override = null ): array {
        $nameParts = array_filter( array( $release['format'], $release['year'] ) );
        $name = sprintf( '%s – %s', $release['artist'], $release['title'] );
        if ( ! empty( $nameParts ) ) {
            $name .= sprintf( ' (%s)', implode( ', ', $nameParts ) );
        }
        $rows = '';
        foreach ( $release['tracklist'] as $t ) {
            $rows .= sprintf( '<tr><td>%s</td><td>%s</td><td>%s</td></tr>', htmlspecialchars( $t['position'] ), htmlspecialchars( $t['title'] ), htmlspecialchars( $t['duration'] ) );
        }
        $catno = strtolower( trim( $release['catno'] ) ) === 'none' ? '' : trim( $release['catno'] );
        $description = sprintf(
            '<p><strong>Label:</strong> %s%s<br><strong>Media condition:</strong> %s<br><strong>Sleeve condition:</strong> %s%s</p><table class="recordtoko-tracklist">%s</table>',
            htmlspecialchars( $release['label'] ),
            '' !== $catno ? ' (' . htmlspecialchars( $catno ) . ')' : '',
            htmlspecialchars( $listing['condition'] ),
            htmlspecialchars( $listing['sleeve_condition'] ),
            NotesLine::render( (string) $listing['comments'] ),
            $rows
        );
        // The Discogs price itself, in the seller's own Discogs currency (0.7.1; see DiscogsPrice).
        $discogsPrice = DiscogsPrice::normalize( $listing['price'] ?? null, $listing['currency'] ?? null );
        return array(
            'sku'              => 'RTK-' . $listing['listing_id'],
            'name'             => $name,
            'price'            => $this->prices->calculate( $listing['price'], $override ),
            'discogs_price'    => null === $discogsPrice ? null : $discogsPrice['price'],
            'discogs_currency' => null === $discogsPrice ? '' : $discogsPrice['currency'],
            'description'      => $description,
            'short_description'=> htmlspecialchars( $listing['condition'] ) . ' / ' . htmlspecialchars( $listing['sleeve_condition'] ),
            // The notes the description was written with (0.7.1): the reconcile follows them from here.
            'notes'            => (string) $listing['comments'],
            'categories'       => array_values( array_unique( array_merge( $release['genres'], $release['styles'] ) ) ),
            'release_id'       => (int) ( $listing['release_id'] ?? 0 ),
            'condition'        => $listing['condition'],
            'sleeve_condition' => $listing['sleeve_condition'],
            'catno'            => $catno,
            'image_url'        => $release['image_url'],
            'discogs_url'      => $release['discogs_url'],
            'videos'           => $release['videos'] ?? array(),
            'attribution_html' => sprintf( 'Data provided by <a href="%s">Discogs</a>', htmlspecialchars( $release['discogs_url'], ENT_QUOTES ) ),
            'status'           => 'For Sale' === $listing['status'] ? 'publish' : 'draft',
            'weight'           => $listing['weight'] ?? null,
            'format_quantity'  => $listing['format_quantity'] ?? null,
            'quantity'         => max( 0, (int) ( $listing['quantity'] ?? 1 ) ),
        );
    }
}
