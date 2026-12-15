<?php
namespace RecordToko\FairScan;

/**
 * Which copies of a record webshop customers already have a claim on while
 * the stock does not show it yet (0.7.7): somebody is paying for it, or paid
 * and WooCommerce has not lowered the stock, or it waits in an unpaid order.
 *
 * Built from plain values so it needs no WordPress: RTFS_Webshop reads the
 * orders. One line per order: order (id), number, status (without "wc-"),
 * fair (bool, one of the shop's own scan sales), created and paid (unix, paid
 * null when it is not paid), qty, reduced (copies the order already took off
 * the stock) and held (copies WooCommerce holds for it, "Hold stock").
 */
final class WebshopClaims {
	/** Minutes a pending order without a hold counts as being paid for: WooCommerce's usual hour is too long at a stall. */
	private const PAYING_MINUTES = 30;
	/** Days an order can hold a record back; older ones were dropped or forgotten. */
	private const UNPAID_DAYS = 7;
	/** Seconds back the latest sale is looked for. */
	private const LAST_SALE = 172800;
	/** Weakest first. */
	private const KINDS = array( 'unpaid', 'paying', 'paid' );

	/**
	 * @param int   $heldTotal copies WooCommerce holds in all: the least that is claimed
	 * @param array $opt       paying_minutes, unpaid_days
	 * @return array{stock: int, claimed: int, available: int, state: string, kind: ?string, order: ?string, since: ?int}
	 *         state: sold (no stock), free, shared (claims, and copies left), or the strongest
	 *         claim on the last copy: paid, paying or unpaid. kind is the strongest claim
	 *         whatever the stock; order and since are that claim's.
	 */
	public static function assess( int $stock, array $lines, int $heldTotal, int $now, array $opt = array() ): array {
		$claimed   = 0;
		$heldKnown = 0;
		$strongest = null;
		foreach ( $lines as $line ) {
			$kind = self::kind( $line, $now, $opt );
			if ( null === $kind ) {
				continue;
			}
			$claimed   += self::open( $line );
			$heldKnown += (int) ( $line['held'] ?? 0 );
			$claim      = array(
				'rank'  => array_search( $kind, self::KINDS, true ),
				'order' => (string) ( $line['number'] ?? '' ),
				'since' => 'paid' === $kind ? self::paidAt( $line ) : (int) ( $line['created'] ?? 0 ),
			);
			if ( null === $strongest || $claim['rank'] > $strongest['rank'] || ( $claim['rank'] === $strongest['rank'] && $claim['since'] < $strongest['since'] ) ) {
				$strongest = $claim; // of two of a kind, the customer who came first
			}
		}
		// Copies held for an order that is not among the lines: somebody is paying, whoever it is.
		$paying = array_search( 'paying', self::KINDS, true );
		if ( $heldTotal > $heldKnown && ( null === $strongest || $strongest['rank'] < $paying ) ) {
			$strongest = array(
				'rank'  => $paying,
				'order' => null,
				'since' => null,
			);
		}
		$claimed   = max( $claimed, $heldTotal );
		$available = $stock - $claimed;
		if ( $stock <= 0 ) {
			$state = 'sold';
		} elseif ( 0 === $claimed || null === $strongest ) {
			$state = 'free';
		} else {
			$state = $available >= 1 ? 'shared' : self::KINDS[ $strongest['rank'] ];
		}
		return array(
			'stock'     => $stock,
			'claimed'   => $claimed,
			'available' => $available,
			'state'     => $state,
			'kind'      => null === $strongest ? null : self::KINDS[ $strongest['rank'] ],
			'order'     => $strongest['order'] ?? null,
			'since'     => $strongest['since'] ?? null,
		);
	}

	/**
	 * The newest order that took a copy off the stock, two days back at most.
	 *
	 * @param int|null $scannedAt when the record was scanned; null: not asked
	 * @return array{source: string, order: ?string, at: int, after_scan: ?bool}|null
	 */
	public static function lastSale( array $lines, ?int $scannedAt, int $now ): ?array {
		$sale = null;
		foreach ( $lines as $line ) {
			$at = self::paidAt( $line );
			if ( ! empty( $line['fair'] ) || (int) ( $line['reduced'] ?? 0 ) <= 0 || $at < $now - self::LAST_SALE || ( null !== $sale && $at <= $sale['at'] ) ) {
				continue;
			}
			$sale = array(
				'source'     => 'webshop',
				'order'      => (string) ( $line['number'] ?? '' ),
				'at'         => $at,
				'after_scan' => null === $scannedAt ? null : $at > $scannedAt,
			);
		}
		return $sale;
	}

	/** Which claim an order has on the record: paid, paying, unpaid; null: none. */
	private static function kind( array $line, int $now, array $opt ): ?string {
		if ( ! empty( $line['fair'] ) || self::open( $line ) <= 0 ) {
			return null;
		}
		$status = (string) ( $line['status'] ?? '' );
		if ( (int) ( $line['held'] ?? 0 ) > 0 ) {
			return in_array( $status, array( 'processing', 'completed', 'on-hold' ), true ) ? 'paid' : 'paying';
		}
		$age = $now - (int) ( $line['created'] ?? 0 );
		if ( $age >= (int) ( $opt['unpaid_days'] ?? self::UNPAID_DAYS ) * 86400 ) {
			return null;
		}
		switch ( $status ) {
			case 'processing':
			case 'completed':
				return 'paid';
			case 'pending':
				return $age < (int) ( $opt['paying_minutes'] ?? self::PAYING_MINUTES ) * 60 ? 'paying' : 'unpaid';
			case 'on-hold':
				return 'unpaid';
		}
		return null; // failed, or on the checkout page: WooCommerce does not count these either
	}

	/** Copies in the order that are still in the stock. */
	private static function open( array $line ): int {
		return max( 0, (int) ( $line['qty'] ?? 0 ) - (int) ( $line['reduced'] ?? 0 ) );
	}

	/** When the order was paid, or else placed. */
	private static function paidAt( array $line ): int {
		return isset( $line['paid'] ) ? (int) $line['paid'] : (int) ( $line['created'] ?? 0 );
	}
}
