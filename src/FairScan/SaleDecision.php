<?php
namespace RecordToko\FairScan;

/**
 * What a fair scan does to a product, decided without WordPress.
 */
final class SaleDecision {
	/**
	 * @return array{action: string, new_stock: ?int} action is one of
	 *         sell, duplicate, unmanaged, already_offline, not_found.
	 */
	public static function decide( bool $exists, bool $managesStock, ?int $stock, bool $scanSeen ): array {
		if ( ! $exists ) {
			return self::result( 'not_found' );
		}
		if ( $scanSeen ) {
			return self::result( 'duplicate' );
		}
		if ( ! $managesStock || null === $stock ) {
			return self::result( 'unmanaged' );
		}
		if ( $stock <= 0 ) {
			return self::result( 'already_offline' );
		}
		return self::result( 'sell', $stock - 1 );
	}

	/**
	 * Puts back one copy for a scan that really sold one and was not undone yet.
	 * RecordToko never raises a Discogs quantity, so a multi-copy listing gets
	 * the hint to raise it on Discogs by hand.
	 *
	 * @return array{action: string, new_stock: ?int, hint: string}
	 */
	public static function undo( bool $exists, bool $managesStock, ?int $stock, bool $scanWasSold, bool $alreadyUndone, int $discogsCopies ): array {
		if ( ! $exists ) {
			return self::result( 'not_found' ) + array( 'hint' => '' );
		}
		if ( ! $scanWasSold || $alreadyUndone || ! $managesStock || null === $stock ) {
			return self::result( 'nothing' ) + array( 'hint' => '' );
		}
		return self::result( 'restore', $stock + 1 ) + array( 'hint' => $discogsCopies > 1 ? 'raise_discogs_qty' : '' );
	}

	private static function result( string $action, ?int $newStock = null ): array {
		return array(
			'action'    => $action,
			'new_stock' => $newStock,
		);
	}

	/**
	 * Whether this scan's sale already happened. A logged 'sell' did; an
	 * 'intent' did only when the stock already reached the stock it was going
	 * to write (the request died after the save, before the final log write).
	 */
	public static function scanDone( ?array $entry, ?int $stock ): bool {
		if ( null === $entry ) {
			return false;
		}
		if ( 'sell' === ( $entry['action'] ?? '' ) ) {
			return true;
		}
		return 'intent' === ( $entry['action'] ?? '' )
			&& isset( $entry['target'] )
			&& null !== $stock
			&& $stock <= (int) $entry['target'];
	}

	/**
	 * Discogs copies that decide the undo hint. RecordToko lowers its own copy
	 * count after its push, so the count from the moment of the sale counts. A
	 * single copy goes back For Sale by itself; anything else (several copies,
	 * or never read: 0) is not raised again by RecordToko.
	 */
	public static function copiesForHint( bool $onDiscogs, ?int $copiesAtSale, int $copiesNow ): int {
		if ( ! $onDiscogs ) {
			return 0;
		}
		$copies = null === $copiesAtSale ? $copiesNow : $copiesAtSale;
		return 1 === $copies ? 1 : max( 2, $copies );
	}
}
