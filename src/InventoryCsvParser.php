<?php
namespace RecordToko;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://memory stream used purely for fgetcsv parsing of an in-memory string; no filesystem is touched.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages carry CSV field values as plain data; the admin layer escapes them with esc_html() before display.
/**
 * Parses a Discogs inventory export into a uniform row structure.
 *
 * Two export layouts exist in the wild:
 *  - the classic one (columns such as status, weight, comments, currency, with
 *    human-readable values like "For Sale" and "Near Mint (NM or M-)"), and
 *  - the 2024+ one (weight_grams, public_notes, currency_id, and upper-case
 *    codes like FOR_SALE / NEAR_MINT).
 *
 * The new layout is detected on the header line and normalised to the classic
 * column names and values before the shared row builder runs, so callers see
 * exactly the same rows whichever export they were given.
 */
class InventoryCsvParser {
    /** Header columns that exist only in the 2024+ export; any one of them marks the new layout. */
    private const NEW_FORMAT_MARKERS = array( 'weight_grams', 'public_notes', 'currency_id' );

    /** 2024+ status codes → classic status labels. Unknown codes pass through unchanged. */
    private const STATUS_CODES = array(
        'FOR_SALE'  => 'For Sale',
        'DRAFT'     => 'Draft',
        'SOLD'      => 'Sold',
        'EXPIRED'   => 'Expired',
        // Rare in an export, but named the way the API (and ReconcileRunner) name them.
        'DELETED'   => 'Deleted',
        'SUSPENDED' => 'Suspended',
        'VIOLATION' => 'Violation',
    );

    /** 2024+ condition codes → full Discogs grade names. Unknown codes pass through unchanged. */
    private const CONDITION_CODES = array(
        'MINT'           => 'Mint (M)',
        'NEAR_MINT'      => 'Near Mint (NM or M-)',
        'VERY_GOOD_PLUS' => 'Very Good Plus (VG+)',
        'VERY_GOOD'      => 'Very Good (VG)',
        'GOOD_PLUS'      => 'Good Plus (G+)',
        'GOOD'           => 'Good (G)',
        'FAIR'           => 'Fair (F)',
        'POOR'           => 'Poor (P)',
        // Sleeve-only grades.
        'GENERIC'        => 'Generic',
        'NOT_GRADED'     => 'Not Graded',
        'NO_COVER'       => 'No Cover',
    );

    public function parse( string $csvText ): array {
        // A UTF-8 byte order mark (Excel "CSV UTF-8", some download tools) would stick to the
        // first header cell and make listing_id look missing.
        if ( 0 === strncmp( $csvText, "\xEF\xBB\xBF", 3 ) ) {
            $csvText = substr( $csvText, 3 );
        }
        $handle = fopen( 'php://memory', 'r+' );
        fwrite( $handle, $csvText );
        rewind( $handle );
        // Discogs writes RFC 4180 CSV: a quote inside a field is doubled, a backslash is an
        // ordinary character. With PHP's default '\\' escape a field ending in a backslash
        // would swallow the next row, so no escape character at all.
        $header = fgetcsv( $handle, 0, ',', '"', '' );
        if ( false !== $header ) {
            $header = array_map( 'trim', array_map( 'strval', $header ) );
        }
        if ( false === $header || ! in_array( 'release_id', $header, true ) || ! in_array( 'listing_id', $header, true ) ) {
            throw new CsvFormatException( 'CSV is missing required columns listing_id/release_id.' );
        }
        $isNewFormat = $this->isNewFormat( $header );
        $rows        = array();
        while ( ( $cols = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
            if ( array( null ) === $cols ) { continue; }
            $cols = array_slice( $cols, 0, count( $header ) );
            $r = array_combine( $header, array_pad( $cols, count( $header ), '' ) );
            if ( $isNewFormat ) {
                $r = $this->normalizeNewFormatRow( $r );
            }
            $rawPrice = trim( $r['price'] ?? '' );
            if ( '' !== $rawPrice && ! preg_match( '/^\d+(\.\d{1,2})?$/', $rawPrice ) ) {
                // Komma-decimalen ("9,99") of duizendtallen ("1.234,56") zouden door een
                // float-cast stil verminkt worden — liever luid weigeren met context.
                throw new CsvFormatException( sprintf( 'Unrecognized price format "%s" (row with listing_id %s). Use a dot as decimal separator, e.g. 9.99.', $rawPrice, $r['listing_id'] ?? '?' ) );
            }
            $rows[] = array(
                'listing_id'       => (string) $r['listing_id'],
                'release_id'       => (int) $r['release_id'],
                'price'            => '' === $rawPrice ? null : (float) $rawPrice,
                'currency'         => '' === trim( $r['currency'] ?? '' ) ? null : $r['currency'],
                'condition'        => $r['media_condition'] ?? '',
                'sleeve_condition' => $r['sleeve_condition'] ?? '',
                'status'           => $r['status'] ?? '',
                'comments'         => $r['comments'] ?? '',
                // The seller's storage location; null when the export has no such column (0.7.6),
                // so a re-import keeps the one known. An empty column still means "none".
                'location'         => $r['location'] ?? null,
                'weight'           => $this->parseNullableFloat( $r['weight'] ?? '' ),
                'format_quantity'  => $this->parseNullableInt( $r['format_quantity'] ?? '' ),
                // Copies offered under this listing; exports before 2022 have no column → 1.
                'quantity'         => max( 0, (int) ( $this->parseNullableInt( $r['quantity'] ?? '' ) ?? 1 ) ),
                // When the listing was posted (0.7.6), as the export gives it; ProductMapper keeps
                // it only as a full ISO 8601 time with its zone.
                'posted'           => trim( (string) ( $r['listed'] ?? '' ) ),
            );
        }
        fclose( $handle );
        return $rows;
    }

    private function isNewFormat( array $header ): bool {
        foreach ( self::NEW_FORMAT_MARKERS as $marker ) {
            if ( in_array( $marker, $header, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Rewrites a 2024+ row into the classic column names and values, so the
     * row builder in parse() needs no knowledge of the new layout. Columns the
     * classic layout never had (selling_fee, updated_at, title, ...) are dropped;
     * created_at becomes the classic 'listed'.
     *
     * currency_id is a numeric identifier whose mapping Discogs does not
     * document, so currency stays unknown ('') unless the file also carries a
     * literal 'currency' column.
     */
    private function normalizeNewFormatRow( array $r ): array {
        return array(
            'listing_id'       => $r['listing_id'] ?? '',
            'release_id'       => $r['release_id'] ?? '',
            'price'            => $r['price'] ?? '',
            'currency'         => $r['currency'] ?? '',
            'media_condition'  => $this->conditionName( $r['media_condition'] ?? '' ),
            'sleeve_condition' => $this->conditionName( $r['sleeve_condition'] ?? '' ),
            'status'           => $this->statusName( $r['status'] ?? '' ),
            'comments'         => $r['public_notes'] ?? '',
            'location'         => $r['location'] ?? null,
            'weight'           => $r['weight_grams'] ?? '',
            'format_quantity'  => $r['format_quantity'] ?? '',
            'quantity'         => $r['quantity'] ?? '',
            'listed'           => $r['created_at'] ?? '',
        );
    }

    private function statusName( string $code ): string {
        return self::STATUS_CODES[ strtoupper( trim( $code ) ) ] ?? $code;
    }

    private function conditionName( string $code ): string {
        return self::CONDITION_CODES[ strtoupper( trim( $code ) ) ] ?? $code;
    }

    /**
     * Weight in the CSV is grams; blank or non-numeric values (older exports
     * without the column, hand-edited rows) become null rather than 0, so a
     * missing weight is never mistaken for an intentional zero downstream.
     */
    private function parseNullableFloat( string $raw ): ?float {
        $raw = trim( $raw );
        return ( '' === $raw || ! is_numeric( $raw ) ) ? null : (float) $raw;
    }

    private function parseNullableInt( string $raw ): ?int {
        $raw = trim( $raw );
        return ( '' === $raw || ! is_numeric( $raw ) ) ? null : (int) $raw;
    }
}
