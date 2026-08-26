<?php
namespace RecordToko;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://memory stream used purely for fgetcsv parsing of an in-memory string; no filesystem is touched.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages carry CSV field values as plain data; the admin layer escapes them with esc_html() before display.
class InventoryCsvParser {
    public function parse( string $csvText ): array {
        $handle = fopen( 'php://memory', 'r+' );
        fwrite( $handle, $csvText );
        rewind( $handle );
        $header = fgetcsv( $handle, 0, ',', '"', '\\' );
        if ( false === $header || ! in_array( 'release_id', $header, true ) || ! in_array( 'listing_id', $header, true ) ) {
            throw new CsvFormatException( 'CSV is missing required columns listing_id/release_id.' );
        }
        $rows = array();
        while ( ( $cols = fgetcsv( $handle, 0, ',', '"', '\\' ) ) !== false ) {
            if ( array( null ) === $cols ) { continue; }
            $cols = array_slice( $cols, 0, count( $header ) );
            $r = array_combine( $header, array_pad( $cols, count( $header ), '' ) );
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
                'location'         => $r['location'] ?? '',
                'weight'           => $this->parseNullableFloat( $r['weight'] ?? '' ),
                'format_quantity'  => $this->parseNullableInt( $r['format_quantity'] ?? '' ),
            );
        }
        fclose( $handle );
        return $rows;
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
