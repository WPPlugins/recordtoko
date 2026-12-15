<?php
namespace RecordToko;

/**
 * The record format as a shop term (0.7.7): the slug of the format attribute
 * term ("lp", "7-inch", "10-inch", "12-inch") for the Discogs format of a
 * release, the way the scan app's sticker list and a shop's format filter
 * group records. An LP is an LP whatever its size; anything else (a CD, a
 * cassette, a format Discogs does not size) has no term.
 */
final class FormatTerm {
    /** Discogs format descriptions to term slugs, the first that the format names wins. */
    private const TERMS = array(
        'LP'  => 'lp',
        '12"' => '12-inch',
        '10"' => '10-inch',
        '7"'  => '7-inch',
    );

    /**
     * @param string $format the Discogs format as ReleaseEnricher writes it, e.g. 'Vinyl 7" 45 RPM Single'
     * @return string|null the term slug, or null when the format names none of them
     */
    public static function slug( string $format ): ?string {
        $words = preg_split( '/\s+/u', trim( $format ) );
        $words = false === $words ? array() : $words;
        foreach ( self::TERMS as $word => $slug ) {
            if ( in_array( $word, $words, true ) ) {
                return $slug;
            }
        }
        return null;
    }

    /**
     * The term slug for a product title RecordToko made at import (ProductMapper:
     * 'Artist – Title (Vinyl 7" 45 RPM Single, 1975)'): the format is the last
     * bracketed part, without the year. Null when the title does not end that
     * way, for example when the seller renamed the record. A quote stored as
     * HTML (7&quot;) reads as the quote it is.
     */
    public static function fromTitle( string $title ): ?string {
        $title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        if ( ! preg_match( '/\(([^()]*)\)\s*$/u', $title, $m ) ) {
            return null;
        }
        $parts = array_map( 'trim', explode( ',', $m[1] ) );
        if ( count( $parts ) > 1 && preg_match( '/^\d{4}$/', (string) end( $parts ) ) ) {
            array_pop( $parts );
        }
        return 1 === count( $parts ) ? self::slug( $parts[0] ) : null;
    }
}
