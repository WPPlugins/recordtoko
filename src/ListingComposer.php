<?php
namespace RecordToko;

/**
 * Validates and composes the payload for a new Discogs listing. New listings
 * are always composed as Draft — publishing is a separate, deliberate step.
 */
class ListingComposer {
    private const MEDIA_CONDITIONS = array(
        'Mint (M)', 'Near Mint (NM or M-)', 'Very Good Plus (VG+)', 'Very Good (VG)',
        'Good Plus (G+)', 'Good (G)', 'Fair (F)', 'Poor (P)',
    );
    private const SLEEVE_EXTRA = array( 'Generic', 'Not Graded', 'No Cover' );

    /**
     * @param array $row {release_id:int, condition:string, sleeve_condition?:string, price:float, comments?:string}
     * @return array{payload:array,errors:array<int,string>}
     */
    public function compose( array $row ): array {
        $errors = array();

        $release = (int) ( $row['release_id'] ?? 0 );
        if ( $release <= 0 ) {
            $errors[] = 'No Discogs release linked to this record yet.';
        }

        $condition = (string) ( $row['condition'] ?? '' );
        if ( ! in_array( $condition, self::MEDIA_CONDITIONS, true ) ) {
            $errors[] = 'Media condition must be one of the Discogs grading values.';
        }

        $sleeve = (string) ( $row['sleeve_condition'] ?? '' );
        if ( '' !== $sleeve && ! in_array( $sleeve, array_merge( self::MEDIA_CONDITIONS, self::SLEEVE_EXTRA ), true ) ) {
            $errors[] = 'Sleeve condition must be one of the Discogs grading values.';
        }

        $price = round( (float) ( $row['price'] ?? 0 ), 2 );
        if ( $price <= 0 ) {
            $errors[] = 'Price must be above zero.';
        }

        $payload = array(
            'release_id' => $release,
            'condition'  => $condition,
            'price'      => $price,
            'status'     => 'Draft',
        );
        if ( '' !== $sleeve ) {
            $payload['sleeve_condition'] = $sleeve;
        }
        $comments = trim( (string) ( $row['comments'] ?? '' ) );
        if ( '' !== $comments ) {
            $payload['comments'] = $comments;
        }

        return array( 'payload' => $payload, 'errors' => $errors );
    }

    /** @return array<int,string> the valid media grading values, for UI selects */
    public static function mediaConditions(): array {
        return self::MEDIA_CONDITIONS;
    }

    /** @return array<int,string> the valid sleeve grading values, for UI selects */
    public static function sleeveConditions(): array {
        return array_merge( self::MEDIA_CONDITIONS, self::SLEEVE_EXTRA );
    }
}
