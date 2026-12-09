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
	/** How many earlier shop addresses remember() keeps. */
	const MAX_HOMES = 10;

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
	 * $homeUrls: the shop's address, or every address its stickers were
	 * printed under (0.7.6); "www." and no "www." count as the same.
	 *
	 * @param string|string[] $homeUrls
	 */
	public static function codeFromUrl( string $text, $homeUrls ): ?string {
		$bases = array_filter( array_map( array( __CLASS__, 'base' ), array_filter( (array) $homeUrls, 'is_string' ) ), 'strlen' );
		if ( ! preg_match( '#^https?://(.+)/q/([0-9a-z]{1,10})/?$#', strtolower( trim( $text ) ), $m ) ) {
			return null;
		}
		// Only "www." is dropped from the scanned address: nothing else is loosened.
		if ( ! in_array( preg_replace( '#^www\.#', '', $m[1] ), $bases, true ) ) {
			return null;
		}
		return null === Code::toProductId( $m[2] ) ? null : strtoupper( $m[2] );
	}

	/** An address as stickers are compared: no scheme, no trailing slash, lowercase, no leading "www.". */
	public static function base( string $homeUrl ): string {
		$base = preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', rtrim( trim( $homeUrl ), '/' ) );
		return (string) preg_replace( '#^www\.#', '', strtolower( (string) $base ) );
	}

	/**
	 * The addresses stickers were printed under, with $homeUrl added once
	 * (newest last, at most $max): stickers printed before the shop moved to
	 * another domain or dropped "www." keep scanning in the app.
	 *
	 * @param array $known earlier bases, as stored
	 * @return string[]
	 */
	public static function remember( array $known, string $homeUrl, int $max = self::MAX_HOMES ): array {
		$out = array();
		foreach ( $known as $base ) {
			if ( is_string( $base ) && '' !== self::base( $base ) ) {
				$out[] = self::base( $base );
			}
		}
		$base = self::base( $homeUrl );
		if ( '' !== $base ) {
			$out[] = $base;
		}
		$out = array_values( array_unique( array_reverse( $out ) ) );
		return array_reverse( array_slice( $out, 0, max( 1, $max ) ) );
	}
}
