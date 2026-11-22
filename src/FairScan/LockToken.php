<?php
namespace RecordToko\FairScan;

/**
 * Value of the global sell/undo lock row: "<unix time>:<random>". The time
 * tells when a lock counts as abandoned; the random part makes it ours, so a
 * request only ever removes its own lock (review minor 20-11: after a TTL
 * takeover the slow first request removed the newcomer's lock).
 */
final class LockToken {
	public static function make( int $now, string $random ): string {
		return $now . ':' . $random;
	}

	/** Time the lock was taken; also reads a plain timestamp (0.1.7 rows); 0 if unreadable. */
	public static function since( string $value ): int {
		return preg_match( '/^(\d{9,12})(?::|$)/', $value, $m ) ? (int) $m[1] : 0;
	}
}
