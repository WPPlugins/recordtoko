<?php
namespace RecordToko;

class ProductMapper {
    private PriceEngine $prices;
    public function __construct( PriceEngine $prices ) { $this->prices = $prices; }

    public function map( array $listing, array $release, ?float $override = null ): array {
        $nameParts = array_filter( array( $release['format'] ?? '', $release['year'] ) );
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
            // "media / sleeve"; only the media grade without a sleeve grade (0.8.0: no dangling slash).
            'short_description'=> GradeLine::short( (string) $listing['condition'], (string) $listing['sleeve_condition'] ),
            // The notes the description was written with (0.7.1): the reconcile follows them from here.
            'notes'            => (string) $listing['comments'],
            'categories'       => array_values( array_unique( array_merge( $release['genres'], $release['styles'] ) ) ),
            'release_id'       => (int) ( $listing['release_id'] ?? 0 ),
            'condition'        => $listing['condition'],
            'sleeve_condition' => $listing['sleeve_condition'],
            'catno'            => $catno,
            // The (first) label of the release, for "Label / location" in the app (0.7.7).
            'label'            => trim( (string) ( $release['label'] ?? '' ) ),
            'image_url'        => $release['image_url'],
            'discogs_url'      => $release['discogs_url'],
            'videos'           => $release['videos'] ?? array(),
            'attribution_html' => sprintf( 'Data provided by <a href="%s">Discogs</a>', htmlspecialchars( $release['discogs_url'], ENT_QUOTES ) ),
            'status'           => 'For Sale' === $listing['status'] ? 'publish' : 'draft',
            // The listing's own status on Discogs (0.7.6): the import may keep a product
            // published while its listing is a Draft; only For Sale ends a review.
            'discogs_status'   => (string) $listing['status'],
            'weight'           => $listing['weight'] ?? null,
            'format_quantity'  => $listing['format_quantity'] ?? null,
            // The release format ('Vinyl 7" 45 RPM Single'), for the shop's format attribute (0.7.7).
            'format'           => (string) ( $release['format'] ?? '' ),
            'quantity'         => max( 0, (int) ( $listing['quantity'] ?? 1 ) ),
            // The seller's private storage location ("Box 12") and when the listing was
            // posted (0.7.6), for the scan app; null = the data does not say.
            'location'         => isset( $listing['location'] ) && is_scalar( $listing['location'] ) ? trim( (string) $listing['location'] ) : null,
            'posted'           => self::posted( $listing['posted'] ?? null ),
        );
    }

    /**
     * The moment the listing was posted, as Discogs gives it (ISO 8601, e.g.
     * "2019-05-17T07:36:34-07:00"). Only a full date and time with its zone is
     * kept: without the zone the moment is unknown.
     */
    private static function posted( $value ): ?string {
        if ( ! is_string( $value ) ) {
            return null;
        }
        $value = trim( $value );
        return preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $value ) ? $value : null;
    }
}
