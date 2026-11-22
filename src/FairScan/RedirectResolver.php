<?php
namespace RecordToko\FairScan;

/**
 * Where a customer lands after scanning a sticker with an ordinary camera:
 * the seller's Discogs listing while the record is in stock, otherwise the
 * Discogs release page, otherwise the shop's own product page. A product that
 * is not published (draft, pending, private) never reveals its Discogs page:
 * the scan lands on $permalink, which the route sets to the shop home.
 */
final class RedirectResolver {
	public static function target( ?int $stock, string $listingId, string $releaseId, string $permalink, bool $published = true ): string {
		if ( ! $published ) {
			return $permalink;
		}
		if ( null !== $stock && $stock > 0 && self::isId( $listingId ) ) {
			return 'https://www.discogs.com/sell/item/' . $listingId;
		}
		if ( self::isId( $releaseId ) ) {
			return 'https://www.discogs.com/release/' . $releaseId;
		}
		return $permalink;
	}

	/**
	 * Is the product open to the public? Published, not hidden from the
	 * catalogue and without a password (Fable check 20-11). Anything else
	 * goes to the shop home, the same as an unknown code.
	 */
	public static function isPublic( string $status, string $visibility, bool $hasPassword ): bool {
		return 'publish' === $status && 'hidden' !== $visibility && ! $hasPassword;
	}

	private static function isId( string $id ): bool {
		return 1 === preg_match( '/^[1-9][0-9]{0,19}$/', $id );
	}
}
