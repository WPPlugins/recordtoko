<?php
namespace RecordToko\FairScan;

/**
 * What a fair scan does to a product, decided without WordPress.
 */
final class SaleDecision {
	/**
	 * @param array|null $live  what the live check found (0.7.7): Availability::combine() with its
	 *                          'webshop' (WebshopClaims) and 'discogs' (DiscogsVerdict) parts; null:
	 *                          not checked, decided as before
	 * @param bool       $ask   somebody is there to answer: a sale that would sell a copy twice is
	 *                          not booked but asked about (action 'conflict')
	 * @param bool       $force the answer was: sell it anyway
	 * @return array{action: string, new_stock: ?int, conflict?: ?array} action is one of
	 *         sell, duplicate, unmanaged, already_offline, not_found, conflict. conflict, only with
	 *         $live: the other sale of this copy, or null (see conflictOf()).
	 */
	public static function decide( bool $exists, bool $managesStock, ?int $stock, bool $scanSeen, ?array $live = null, bool $ask = false, bool $force = false ): array {
		$decision = self::decideStock( $exists, $managesStock, $stock, $scanSeen );
		if ( null === $live ) {
			return $decision;
		}
		$conflict = 'sell' === $decision['action'] ? self::conflictOf( $live, $force ) : null;
		if ( null !== $conflict && $ask && ! $force && 'stop' === ( $live['level'] ?? '' ) ) {
			$decision = self::result( 'conflict' );
		}
		return $decision + array( 'conflict' => $conflict );
	}

	/**
	 * The sale elsewhere of the copy this sale takes (0.7.7).
	 *
	 * @return array{source: string, kind: string, order: ?string, at: ?int, after_scan: ?bool, acked: bool}|null
	 *         source discogs (kind sold) or webshop (kind paid, paying or unpaid); acked: the seller
	 *         was told and sold it anyway. after_scan is for the caller (firstAtFair()).
	 */
	private static function conflictOf( array $live, bool $acked ): ?array {
		if ( ! isset( $live['left'] ) || $live['left'] > 0 ) {
			return null;
		}
		if ( (int) ( $live['discogs']['unbooked'] ?? 0 ) >= 1 ) {
			return self::conflict( 'discogs', 'sold', $live['discogs']['order'] ?? null, $live['discogs']['order_at'] ?? null, $acked );
		}
		return self::webshopConflict( $live['webshop'] ?? array(), $acked );
	}

	/**
	 * The conflict of a sale just written with the webshop's claims as they
	 * are now (0.7.7): a customer may have started paying in between.
	 *
	 * @param array $claims WebshopClaims::assess(), read after the write
	 */
	public static function afterWrite( int $stockAfter, array $claims ): ?array {
		return $stockAfter - (int) ( $claims['claimed'] ?? 0 ) < 0 ? self::webshopConflict( $claims, false ) : null;
	}

	/** Was the record sold here before it sold elsewhere (0.7.7)? null: one of the two times is not known. */
	public static function firstAtFair( ?int $scannedAt, ?int $otherAt ): ?bool {
		return null === $scannedAt || null === $otherAt ? null : $otherAt > $scannedAt;
	}

	private static function webshopConflict( array $claims, bool $acked ): ?array {
		return isset( $claims['kind'] ) ? self::conflict( 'webshop', $claims['kind'], $claims['order'] ?? null, $claims['since'] ?? null, $acked ) : null;
	}

	private static function conflict( string $source, string $kind, ?string $order, ?int $at, bool $acked ): array {
		return array(
			'source'     => $source,
			'kind'       => $kind,
			'order'      => $order,
			'at'         => $at,
			'after_scan' => null,
			'acked'      => $acked,
		);
	}

	/** decide() by the stock alone, as it was before 0.7.7. */
	private static function decideStock( bool $exists, bool $managesStock, ?int $stock, bool $scanSeen ): array {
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
	 * Whether the stock write of a sale left as 'intent' happened (0.7.6).
	 * The stock reaching the target is no proof on its own: another sale can
	 * have lowered it in the meantime. In Shop mode the intent carries the
	 * order it created: done when WooCommerce lowered the stock for that
	 * order ($orderStockReduced; null when that order is gone or not ours).
	 * In Fair mode the sale leaves its scan id on the product in the same
	 * save as the stock ($marked): done when it is there and the stock
	 * reached the target.
	 */
	public static function intentDone( array $entry, ?int $stock, bool $marked, ?bool $orderStockReduced ): bool {
		if ( (int) ( $entry['order'] ?? 0 ) > 0 ) {
			return true === $orderStockReduced;
		}
		return $marked && self::scanDone( $entry, $stock );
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
