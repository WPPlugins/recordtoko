<?php
namespace RecordToko\FairScan;

/**
 * When the shop switched between Fair mode (a scan lowers the stock) and
 * Shop mode (a scan becomes an order), so a scan that reaches the shop
 * later, from a phone without a connection, is booked in the mode the shop
 * was in when it was scanned (0.7.6). Each entry: array( time, shop ) — from
 * that time on, Shop mode (true) or Fair mode (false).
 */
final class ModeLog {
	/** How many switches are kept. */
	const KEEP = 10;

	/**
	 * The log with a switch to $shop at $time added, the latest KEEP.
	 *
	 * @return array<int, array{0: int, 1: bool}>
	 */
	public static function changed( array $log, int $time, bool $shop ): array {
		$log   = self::clean( $log );
		$log[] = array( $time, $shop );
		return array_slice( $log, -self::KEEP );
	}

	/** Shop mode (true) or Fair mode (false) at $time; $current when nothing was switched. */
	public static function at( array $log, int $time, bool $current ): bool {
		$log = self::clean( $log );
		if ( array() === $log ) {
			return $current;
		}
		$mode = ! $log[0][1]; // before the first switch kept: the other mode
		foreach ( $log as $entry ) {
			if ( $entry[0] > $time ) {
				break;
			}
			$mode = $entry[1];
		}
		return $mode;
	}

	/** @return array<int, array{0: int, 1: bool}> well-formed entries only, oldest first */
	private static function clean( array $log ): array {
		$out = array();
		foreach ( $log as $entry ) {
			if ( is_array( $entry ) && isset( $entry[0], $entry[1] ) && is_numeric( $entry[0] ) ) {
				$out[] = array( (int) $entry[0], (bool) $entry[1] );
			}
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return $a[0] <=> $b[0];
			}
		);
		return $out;
	}
}
