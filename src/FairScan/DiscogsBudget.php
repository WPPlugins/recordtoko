<?php
namespace RecordToko\FairScan;

/**
 * How often the scan app may ask Discogs something (0.7.7). Discogs allows 60
 * requests a minute for everything RecordToko does together, and the order
 * check and the stock pushes go first: the app takes a share, and stops for a
 * while when Discogs is busy or does not answer.
 */
final class DiscogsBudget {
	/** Requests left this minute below which the app leaves the rest to the sync. */
	private const LEAVE = 10;
	/** Seconds of rest when Discogs is busy, and when it does not answer. */
	private const BUSY      = 60;
	private const NO_ANSWER = 20;

	/**
	 * @param int $count        requests sent this minute
	 * @param int $max          requests allowed a minute
	 * @param int $backoffUntil unix time nothing is asked before
	 */
	public static function allow( int $now, int $count, int $max, int $backoffUntil ): bool {
		return $count < $max && $now >= $backoffUntil;
	}

	/**
	 * How long to leave Discogs alone after a request.
	 *
	 * @param string   $kind      how it went: ok, gone, busy (429) or no_answer (a timeout or a server error)
	 * @param int|null $remaining requests Discogs still allows this minute; null: it did not say
	 * @return int unix time nothing is asked before; 0: no rest needed
	 */
	public static function backoffAfter( string $kind, ?int $remaining, int $now ): int {
		if ( 'busy' === $kind || ( null !== $remaining && $remaining <= self::LEAVE ) ) {
			return $now + self::BUSY;
		}
		return 'no_answer' === $kind ? $now + self::NO_ANSWER : 0;
	}
}
