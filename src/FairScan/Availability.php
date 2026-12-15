<?php
namespace RecordToko\FairScan;

/**
 * The stock, the webshop's claims (WebshopClaims) and the Discogs verdict
 * (DiscogsVerdict) together in one answer (0.7.7): how many copies are free
 * to sell here, and how loudly the app must speak up. A part that could not
 * be checked counts as nothing found: a sale is never held up by it.
 */
final class Availability {
	/**
	 * @param int|null   $stock   null: the shop does not keep count of it
	 * @param array|null $webshop WebshopClaims::assess(); null: not checked
	 * @param array|null $discogs a DiscogsVerdict; null: not checked
	 * @return array{left: ?int, level: string, cause: string}
	 *         left: copies left for a sale here. level: stop (the last copy is somebody
	 *         else's: ask before booking), warn (look twice), info or none. cause: discogs,
	 *         webshop or '' — what the level is about.
	 */
	public static function combine( ?int $stock, ?array $webshop, ?array $discogs ): array {
		if ( null === $stock ) {
			return self::result( null, 'none' );
		}
		if ( $stock <= 0 ) {
			return self::result( 0, 'none' );
		}
		$claimed  = (int) ( $webshop['claimed'] ?? 0 );
		$unbooked = (int) ( $discogs['unbooked'] ?? 0 );
		$left     = $stock - $claimed - $unbooked;
		if ( $left <= 0 ) {
			if ( $unbooked >= 1 ) {
				return self::result( $left, 'stop', 'discogs' );
			}
			return self::result( $left, in_array( $webshop['state'] ?? '', array( 'paying', 'paid' ), true ) ? 'stop' : 'warn', 'webshop' );
		}
		if ( $unbooked >= 1 || ( null !== $discogs && self::doubtful( $discogs ) ) ) {
			return self::result( $left, 'warn', 'discogs' );
		}
		if ( $claimed >= 1 ) {
			return self::result( $left, 'info', 'webshop' );
		}
		return null !== $discogs && self::differs( $discogs, $stock )
			? self::result( $left, 'info', 'discogs' )
			: self::result( $left, 'none' );
	}

	/** Discogs says something that may mean the record is gone, without proof. */
	private static function doubtful( array $discogs ): bool {
		switch ( $discogs['state'] ) {
			case 'gone':
				return true;
			case 'sold':
				return 'not_found' === $discogs['booked'];
			case 'offline':
				return ! empty( $discogs['offline_sold_out'] );
		}
		return false;
	}

	/** Discogs shows the record differently from the shop, nothing to worry about. */
	private static function differs( array $discogs, int $stock ): bool {
		switch ( $discogs['state'] ) {
			case 'offline':
			case 'blocked':
			case 'sold':
				return true;
			case 'for_sale':
				return null !== $discogs['copies'] && $discogs['copies'] < $stock;
		}
		return false;
	}

	private static function result( ?int $left, string $level, string $cause = '' ): array {
		return array(
			'left'  => $left,
			'level' => $level,
			'cause' => $cause,
		);
	}
}
