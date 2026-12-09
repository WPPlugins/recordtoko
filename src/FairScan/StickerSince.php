<?php
namespace RecordToko\FairScan;

/**
 * "Print everything since 14:00" (0.7.6): which records of the Stickers list
 * went up since a moment, oldest first, so the stickers come out in the order
 * of the pile they were listed from.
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
		$found = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );
			if ( $id <= 0 || isset( $found[ $id ] ) ) {
				continue;
			}
			$found[ $id ] = self::moment( $row['posted'] ?? null, $row['created'] ?? null );
		}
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
}
