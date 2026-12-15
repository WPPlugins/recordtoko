<?php
namespace RecordToko\FairScan;

/**
 * The line RecordToko's log gets when a record sold twice (0.7.7): here by
 * scan, and on Discogs or in the webshop too. RecordToko changes nothing in
 * an order, so it says what the shop owner has to do. In English, like the
 * whole log; RecordToko_Log_Text shows it in the shop's language, so a
 * change here needs the same change there.
 */
final class ConflictLog {
	/**
	 * A sale that was booked while somebody else has the copy as well.
	 *
	 * @param array $conflict  see SaleDecision
	 * @param int   $listingId the record's Discogs listing
	 */
	public static function booked( array $conflict, int $listingId ): string {
		$order = (string) ( $conflict['order'] ?? '' );
		if ( 'webshop' === $conflict['source'] ) {
			return '' === $order
				? 'scan app: sold while a webshop customer is paying for this record — check the webshop orders and cancel or refund that one'
				: sprintf( 'scan app: sold while webshop order %1$s holds this record (%2$s) — check that order and cancel or refund it', $order, 'paying' === $conflict['kind'] ? 'being paid' : $conflict['kind'] );
		}
		if ( '' === $order || ! isset( $conflict['at'] ) ) {
			return sprintf(
				empty( $conflict['acked'] )
					? 'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel the Discogs order (Item Unavailable)'
					: 'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) (confirmed on the card) — cancel the Discogs order (Item Unavailable)',
				$listingId
			);
		}
		return sprintf(
			empty( $conflict['acked'] )
				? 'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel Discogs order %2$s (Item Unavailable)'
				: 'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) (confirmed on the card) — cancel Discogs order %2$s (Item Unavailable)',
			$listingId,
			$order,
			self::time( $conflict['at'] )
		);
	}

	/**
	 * A sale that came in too late to be booked: the copy was gone.
	 *
	 * @param array $sale      what took the last copy, see RTFS_Webshop::last_sale()
	 * @param int   $scannedAt unix
	 */
	public static function notBooked( array $sale, int $scannedAt ): string {
		$scanned = self::time( $scannedAt );
		$at      = self::time( (int) ( $sale['at'] ?? 0 ) );
		$order   = (string) ( $sale['order'] ?? '' );
		switch ( $sale['source'] ) {
			case 'webshop':
				$other = sprintf( 'webshop order %1$s, %2$s UTC', $order, $at );
				break;
			case 'discogs':
				$other = '' === $order ? sprintf( 'Discogs, %s UTC', $at ) : sprintf( 'Discogs order %1$s, %2$s UTC', $order, $at );
				break;
			case 'fair':
				return sprintf( 'scan app: sale scanned %1$s UTC not booked: already sold by scan at %2$s UTC — count the copies of this record', $scanned, $at );
			default:
				return sprintf( 'scan app: sale scanned %s UTC not booked: the shop had none left — the record was handed over; check the stock and the orders', $scanned );
		}
		return sprintf( 'scan app: sale scanned %1$s UTC not booked: already sold (%2$s) — the record was handed over; cancel or refund the other sale', $scanned, $other );
	}

	private static function time( int $at ): string {
		return gmdate( 'Y-m-d H:i', $at );
	}
}
