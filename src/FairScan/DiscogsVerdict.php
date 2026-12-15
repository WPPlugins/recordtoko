<?php
namespace RecordToko\FairScan;

/**
 * What one read of a record's Discogs listing means for a sale in the shop
 * (0.7.7): is the record still for sale there, and does a Discogs buyer have
 * a copy that the shop has not taken off its stock yet? Between a sale on
 * Discogs and the shop's next order check there are some minutes in which the
 * shop still shows that copy.
 *
 * Built from plain values so it needs no WordPress: RTFS_Discogs hands in the
 * listing and the orders as Discogs returned them, and what the shop knows.
 * A verdict never says who bought the record, only the order number and time.
 *
 * A verdict: state (for_sale, sold, offline, blocked, gone, none, pending or
 * unchecked), status (Discogs's own word), copies (for sale there), unbooked
 * (copies sold there that are still in the shop's stock), booked (see
 * booked()), order, order_at, split, auto_book, offline_sold_out, reason
 * (of unchecked) and read_at.
 */
final class DiscogsVerdict {
	/** Discogs listing status => what it means here; any other status is 'blocked': not buyable there. */
	private const STATES = array(
		'For Sale' => 'for_sale',
		'Sold'     => 'sold',
		'Draft'    => 'offline',
		'Expired'  => 'offline',
		'Deleted'  => 'gone',
	);
	/**
	 * Seconds before the shop's last order read from which an order may have
	 * been missed by it: its clock and Discogs's can differ a little.
	 */
	private const READ_MARGIN = 60;

	/** A record that is not on Discogs, or that needs no check. */
	public static function none(): array {
		return self::verdict( 'none' );
	}

	/** A check that still has to be made (the card shows before Discogs answers). */
	public static function pending(): array {
		return self::verdict( 'pending' );
	}

	/** Discogs was not asked or did not answer: no_connection, no_answer, busy, token, paused, no_token or off. */
	public static function unchecked( string $reason ): array {
		return self::verdict( 'unchecked', array( 'reason' => $reason ) );
	}

	/**
	 * @param array      $listing the listing as Discogs returned it; status 'Deleted' when it answered 404
	 * @param array      $shop    what the shop knows: stock (int), listing_status (string, '' or 'draft'
	 *                            while a listing made from the shop is reviewed), split_waiting (bool, see
	 *                            splitWaiting()), auto_book (bool, the shop takes Discogs sales off its
	 *                            stock), offline_sold_out (bool, the setting), orders_seen (string[]),
	 *                            orders_read_at (int, unix), orders_retry (array, events that could not be
	 *                            applied yet)
	 * @param array|null $orders  the newest Discogs orders, newest first; null when they were not read
	 */
	public static function fromRead( array $listing, array $shop, ?array $orders, ?int $readAt = null ): array {
		$status  = (string) ( $listing['status'] ?? '' );
		$state   = self::STATES[ $status ] ?? 'blocked';
		$copies  = self::copies( $listing );
		$auto    = ! empty( $shop['auto_book'] );
		$verdict = self::verdict( $state, array(
			'status'    => $status,
			'copies'    => 'for_sale' === $state ? $copies : null,
			'auto_book' => $auto,
			'read_at'   => $readAt,
			// Only what the daily check would really do: it leaves a listing in review alone, and a shop that does not follow Discogs too.
			'offline_sold_out' => 'offline' === $state && $auto && ! empty( $shop['offline_sold_out'] ) && 'draft' !== ( $shop['listing_status'] ?? '' ),
		) );
		if ( 'sold' !== $state ) {
			return $verdict;
		}
		$verdict['split'] = ! empty( $shop['split_waiting'] );
		$order            = null === $orders ? null : self::findOrder( $orders, (int) ( $listing['id'] ?? 0 ) );
		if ( null !== $order ) {
			$at                  = strtotime( (string) ( $order['created'] ?? '' ) );
			$verdict['order']    = (string) ( $order['id'] ?? '' );
			$verdict['order_at'] = false === $at ? null : $at;
		}
		$verdict['booked']   = self::booked( $shop, (int) ( $listing['id'] ?? 0 ), $orders, $order );
		$verdict['unbooked'] = self::unbooked( $verdict['booked'], $listing, $order );
		return self::withStock( $verdict, (int) ( $shop['stock'] ?? 0 ) );
	}

	/**
	 * The same verdict for the stock as it is now: a record without stock holds
	 * nothing back for a Discogs buyer.
	 */
	public static function withStock( array $verdict, int $stock ): array {
		if ( $stock <= 0 ) {
			$verdict['booked']   = null;
			$verdict['unbooked'] = 0;
		}
		return $verdict;
	}

	/** Are the newest Discogs orders worth a request? Only for a sale there that the shop may not have taken off. */
	public static function needsOrders( array $listing, array $shop ): bool {
		return 'sold' === ( self::STATES[ (string) ( $listing['status'] ?? '' ) ] ?? '' )
			&& (int) ( $shop['stock'] ?? 0 ) >= 1
			&& ! empty( $shop['auto_book'] )
			&& empty( $shop['split_waiting'] );
	}

	/** The newest order for this listing that was not cancelled. */
	public static function findOrder( array $orders, int $listingId ): ?array {
		$found = null;
		$at    = 0;
		foreach ( $orders as $order ) {
			if ( ! is_array( $order ) || 0 === strpos( (string) ( $order['status'] ?? '' ), 'Cancelled' ) || 0 === self::copiesIn( $order, $listingId ) ) {
				continue;
			}
			$created = (int) strtotime( (string) ( $order['created'] ?? '' ) );
			if ( null === $found || $created > $at ) {
				$found = $order;
				$at    = $created;
			}
		}
		return $found;
	}

	/**
	 * Has the shop taken the copy off that sold on Discogs? 'yes', 'no',
	 * 'unknown' (the orders were not read) or 'not_found' (they were, and the
	 * sale is not among them).
	 */
	public static function booked( array $shop, int $listingId, ?array $orders, ?array $order ): string {
		if ( empty( $shop['auto_book'] ) ) {
			return 'no'; // this shop leaves that to its owner
		}
		if ( ! empty( $shop['split_waiting'] ) ) {
			return 'yes'; // the order check follows a split only after it took the copy off
		}
		if ( null === $orders ) {
			return 'unknown';
		}
		if ( null === $order ) {
			return 'not_found';
		}
		$id = (string) ( $order['id'] ?? '' );
		foreach ( (array) ( $shop['orders_retry'] ?? array() ) as $event ) {
			if ( is_array( $event ) && (string) ( $event['order_id'] ?? '' ) === $id && (int) ( $event['listing_id'] ?? 0 ) === $listingId ) {
				return 'no'; // seen, but it could not be taken off yet: the next order check tries again
			}
		}
		if ( in_array( $id, array_map( 'strval', (array) ( $shop['orders_seen'] ?? array() ) ), true ) ) {
			return 'yes';
		}
		$at     = strtotime( (string) ( $order['created'] ?? '' ) );
		$readAt = (int) ( $shop['orders_read_at'] ?? 0 );
		// The seen list keeps 200 ids. An older order the shop has read too.
		return false !== $at && $readAt > 0 && $at < $readAt - self::READ_MARGIN ? 'yes' : 'no';
	}

	/**
	 * Does a sale of this listing that the shop did take off wait for the new
	 * listing Discogs made for the copies left? From the poll state of
	 * ListingSplitFollower. An entry without an order is such a new listing
	 * that sold in its turn: that sale may not have been taken off yet.
	 */
	public static function splitWaiting( string $json, int $listingId ): bool {
		$entries = json_decode( $json, true );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( is_array( $entry ) && (int) ( $entry['listing'] ?? 0 ) === $listingId && '' !== (string) ( $entry['order'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Copies sold on Discogs that are still in the shop's stock. */
	private static function unbooked( string $booked, array $listing, ?array $order ): int {
		if ( 'yes' === $booked || 'not_found' === $booked ) {
			return 0;
		}
		// The order says how many copies; the Sold listing's own number is the next best.
		return null !== $order ? self::copiesIn( $order, (int) ( $listing['id'] ?? 0 ) ) : max( 1, self::copies( $listing ) );
	}

	/** Copies on the listing: Discogs leaves the number out when it is one. */
	private static function copies( array $listing ): int {
		return (int) ( $listing['quantity'] ?? 1 );
	}

	/** How many copies of this listing are in an order (one item per copy). */
	private static function copiesIn( array $order, int $listingId ): int {
		$copies = 0;
		foreach ( is_array( $order['items'] ?? null ) ? $order['items'] : array() as $item ) {
			if ( is_array( $item ) && (int) ( $item['id'] ?? 0 ) === $listingId ) {
				++$copies;
			}
		}
		return $copies;
	}

	/** Every field, always in the same order: the app and the tests count on it. */
	private static function verdict( string $state, array $fields = array() ): array {
		return array_merge(
			array(
				'state'            => $state,
				'status'           => '',
				'copies'           => null,
				'unbooked'         => 0,
				'booked'           => null,
				'order'            => null,
				'order_at'         => null,
				'split'            => false,
				'auto_book'        => false,
				'offline_sold_out' => false,
				'reason'           => '',
				'read_at'          => null,
			),
			$fields
		);
	}
}
