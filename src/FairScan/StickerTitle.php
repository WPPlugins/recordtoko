<?php
namespace RecordToko\FairScan;

use RecordToko\FormatTerm;

/**
 * The title line of a sticker (0.8.2): the product title without the
 * "(format, year)" the import puts after it (ProductMapper:
 * 'Artist – Title (Vinyl 7" 45 RPM Single, 1975)'), with that format in short
 * and that year for a line of their own. Only a last bracket the import
 * could have written comes off: one part that starts with a Discogs format
 * name, with or without ", year", or the year alone (the import writes that
 * when the format is empty). A bracket the seller wrote ("(Dub)",
 * "(Part 2)", "(12\")") stays.
 */
final class StickerTitle {
	/** Discogs format names an import suffix starts with, matched without regard to case. */
	private const FORMAT_NAMES = array(
		'Vinyl', 'Acetate', 'Flexi-disc', 'Lathe Cut', 'Shellac', 'Pathé Disc', 'Edison Disc', 'Box Set',
		'CD', 'CDr', 'CDV', 'SACD', 'DVD', 'DVDr', 'Blu-ray', 'Cassette', 'Microcassette',
		'8-Track Cartridge', 'Reel-To-Reel', 'MiniDisc', 'DAT', 'Laserdisc', 'VHS',
	);

	/** Shop term slugs (FormatTerm) as they are written on a sticker. */
	private const SHORT = array(
		'lp'      => 'LP',
		'7-inch'  => '7"',
		'10-inch' => '10"',
		'12-inch' => '12"',
	);

	/**
	 * @return array{title: string, format: string, year: string} format and
	 *         year '' when the title has no import suffix, or it names none
	 */
	public static function split( string $title ): array {
		$title = trim( $title );
		$none  = array(
			'title'  => $title,
			'format' => '',
			'year'   => '',
		);
		if ( ! preg_match( '/^(.*?)\s*\(([^()]*)\)$/su', $title, $m ) ) {
			return $none;
		}
		$inner = trim( $m[2] );
		if ( preg_match( '/^\d{4}$/', $inner ) ) {
			return array(
				'title'  => $m[1],
				'format' => '',
				'year'   => $inner,
			);
		}
		$year = '';
		if ( preg_match( '/^([^,]+),\s*(\d{4})$/u', $inner, $y ) ) {
			$inner = trim( $y[1] );
			$year  = $y[2];
		} elseif ( false !== strpos( $inner, ',' ) ) {
			return $none;
		}
		if ( ! self::startsWithFormatName( $inner ) ) {
			return $none;
		}
		return array(
			'title'  => $m[1],
			'format' => self::short( $inner ),
			'year'   => $year,
		);
	}

	private static function startsWithFormatName( string $part ): bool {
		foreach ( self::FORMAT_NAMES as $name ) {
			if ( preg_match( '/^' . preg_quote( $name, '/' ) . '(?=$|[\s"])/iu', $part ) ) {
				return true;
			}
		}
		return false;
	}

	/** 7", 10", 12" or LP when the format names one (FormatTerm), else its first word ("CD", "Cassette"). */
	private static function short( string $format ): string {
		$slug = FormatTerm::slug( $format );
		if ( null !== $slug && isset( self::SHORT[ $slug ] ) ) {
			return self::SHORT[ $slug ];
		}
		$words = preg_split( '/\s+/u', $format );
		return false === $words ? '' : (string) $words[0];
	}
}
