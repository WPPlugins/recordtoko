<?php
namespace RecordToko\FairScan;

/**
 * "Print everything since 14:00" (0.7.6): which records of the Stickers list
 * went up since a moment (order(): oldest first). Since 0.7.7 also the order
 * of the list itself, the record added last on top (newest()), and since
 * 0.7.9 the order stickers print in: the printer lays each sticker under the
 * one before, so the record added last prints first and its sticker ends on
 * top of the pile, as the record lies on top of the stack.
 *
 * The moment of a record is its Discogs listing's 'posted' as RecordToko's
 * import keeps it (meta _recordtoko_posted, ISO 8601 with the offset Discogs
 * gives it, e.g. "2026-12-08T05:03:12-08:00"); records without one (imported
 * before 0.7.6, or made in the shop) count from their creation in the shop
 * (post_date_gmt). Plain values only, so it needs no WordPress.
 */
final class StickerSince {
	private const ISO = '/^(\d{4})-(\d{2})-(\d{2})[Tt ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?([Zz]|[+-]\d{2}:?\d{2})?$/';

	/**
	 * An ISO 8601 moment as a Unix time: date and time, seconds and fraction
	 * optional, an offset or Z (none: UTC). Null for anything else, a date
	 * alone or a relative word ("yesterday") included.
	 *
	 * @param mixed $value
	 */
	public static function parse( $value ): ?int {
		if ( ! is_string( $value ) || ! preg_match( self::ISO, trim( $value ), $m ) ) {
			return null;
		}
		list( , $y, $mo, $d, $h, $i ) = array_map( 'intval', array_slice( $m, 0, 6 ) );
		$s = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		if ( ! checkdate( $mo, $d, $y ) || $h > 23 || $i > 59 || $s > 59 ) {
			return null;
		}
		$offset = 0;
		$zone   = $m[7] ?? '';
		if ( '' !== $zone && 'Z' !== strtoupper( $zone ) ) {
			$digits = str_replace( ':', '', substr( $zone, 1 ) );
			$offset = ( '-' === $zone[0] ? -1 : 1 ) * ( (int) substr( $digits, 0, 2 ) * 3600 + (int) substr( $digits, 2, 2 ) * 60 );
		}
		return gmmktime( $h, $i, $s, $mo, $d, $y ) - $offset;
	}

	/**
	 * When the record went up: its Discogs posted moment, else its creation
	 * in the shop (a MySQL GMT datetime). Null when neither is known.
	 */
	public static function moment( ?string $posted, ?string $created_gmt ): ?int {
		$moment = self::parse( (string) $posted );
		if ( null !== $moment ) {
			return $moment;
		}
		$created = (string) $created_gmt;
		return 0 === strpos( $created, '0000-00-00' ) ? null : self::parse( $created );
	}

	/**
	 * The earliest date a posted value of a listing since $since can start
	 * with, for a text comparison in SQL: a value carries its own offset (up
	 * to 14 hours from UTC), so its date part can be a day before the UTC date.
	 */
	public static function earliest_day( int $since ): string {
		return gmdate( 'Y-m-d', $since - 86400 );
	}

	/**
	 * The records since $since, oldest first (the same moment: lowest id
	 * first), as id => moment. A record found twice counts once, with the
	 * first row.
	 *
	 * @param array<int, array{ID: int|string, posted: ?string, created: ?string}> $rows
	 * @return array<int, int>
	 */
	public static function order( array $rows, int $since ): array {
		$found = self::moments( $rows );
		$keep = array();
		foreach ( $found as $id => $moment ) {
			if ( null !== $moment && $moment >= $since ) {
				$keep[] = array( $id, $moment );
			}
		}
		usort(
			$keep,
			static function ( $a, $b ) {
				return $a[1] === $b[1] ? $a[0] <=> $b[0] : $a[1] <=> $b[1];
			}
		);
		$out = array();
		foreach ( $keep as $pair ) {
			$out[ $pair[0] ] = $pair[1];
		}
		return $out;
	}

	/**
	 * The records with the one that went up last first (the same moment:
	 * highest id first; no moment known: at the end), as id => moment, the
	 * order of the Stickers list on screen (0.7.7) and, since 0.7.9, how
	 * their stickers print. The exact reverse of order().
	 *
	 * @param array<int, array{ID: int|string, posted: ?string, created: ?string}> $rows
	 * @return array<int, int> 0 for a record whose moment is not known
	 */
	public static function newest( array $rows ): array {
		$list = array();
		foreach ( self::moments( $rows ) as $id => $moment ) {
			$list[] = array( $id, (int) $moment );
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return $a[1] === $b[1] ? $b[0] <=> $a[0] : $b[1] <=> $a[1];
			}
		);
		return array_column( $list, 1, 0 );
	}

	/**
	 * The records below record $id in a newest() list, for "Load more"
	 * (0.7.7): a record that came in on top since then does not push one
	 * from the page shown onto the next. $moment: when $id went up, for when
	 * it left the list meanwhile (sold, or it got its sticker). Null when
	 * neither tells where $id stood.
	 *
	 * @param array<int, int> $order
	 * @return array<int, int>|null
	 */
	public static function after( array $order, int $id, ?int $moment ): ?array {
		$moment = $order[ $id ] ?? $moment;
		if ( null === $moment ) {
			return null;
		}
		return array_filter(
			$order,
			static function ( $at, $other ) use ( $moment, $id ) {
				return $at === $moment ? $other < $id : $at < $moment;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The moment of each record; one found twice counts once, with its first row.
	 *
	 * @return array<int, ?int>
	 */
	private static function moments( array $rows ): array {
		$found = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );
			if ( $id <= 0 || array_key_exists( $id, $found ) ) {
				continue;
			}
			$found[ $id ] = self::moment( $row['posted'] ?? null, $row['created'] ?? null );
		}
		return $found;
	}
}
