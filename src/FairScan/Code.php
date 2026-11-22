<?php
namespace RecordToko\FairScan;

/**
 * Short product code used in the QR address: the product ID in base 36,
 * uppercase, so the QR can use its compact alphanumeric mode.
 */
final class Code {
	public static function fromProductId( int $id ): string {
		return strtoupper( base_convert( (string) $id, 10, 36 ) );
	}

	/** Product ID for a code (any case), or null when it is not a valid code. */
	public static function toProductId( string $code ): ?int {
		if ( ! preg_match( '/^[0-9A-Z]{1,10}$/i', $code ) ) {
			return null;
		}
		$id = intval( $code, 36 );
		return $id > 0 ? $id : null;
	}
}
