<?php
namespace RecordToko\FairScan;

/**
 * The address printed in the QR sticker: <home>/Q/<CODE>.
 *
 * Scheme, host and the "/Q/<CODE>" part are uppercase so the QR fits the
 * alphanumeric mode (smaller code at the same size). A home path (WordPress
 * in a subdirectory) keeps its own case: server paths are case-sensitive.
 */
final class QrUrl {
	public static function forProduct( string $homeUrl, int $id ): string {
		$home = rtrim( $homeUrl, '/' );
		if ( preg_match( '#^([a-z][a-z0-9+.-]*://[^/]+)(.*)$#i', $home, $m ) ) {
			$home = strtoupper( $m[1] ) . $m[2];
		}
		return $home . '/Q/' . Code::fromProductId( $id );
	}

	/**
	 * The uppercase code from a scanned text, or null when the text is not one
	 * of this shop's QR addresses (another host, another path, plain text).
	 */
	public static function codeFromUrl( string $text, string $homeUrl ): ?string {
		$base = preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', rtrim( trim( $homeUrl ), '/' ) );
		if ( '' === $base ) {
			return null;
		}
		$pattern = '#^https?://' . preg_quote( strtolower( $base ), '#' ) . '/q/([0-9a-z]{1,10})/?$#';
		if ( ! preg_match( $pattern, strtolower( trim( $text ) ), $m ) ) {
			return null;
		}
		return null === Code::toProductId( $m[1] ) ? null : strtoupper( $m[1] );
	}
}
