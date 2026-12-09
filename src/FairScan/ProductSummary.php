<?php
namespace RecordToko\FairScan;

/**
 * What the app shows about a product. Built from plain values so it needs no
 * WordPress; never carries a price (fair prices are the seller's own call).
 */
final class ProductSummary {
	/**
	 * @param array $p keys: id, name, sku, stock, manage_stock, image, permalink,
	 *                 listing_id, release_id, media_condition, sleeve_condition,
	 *                 formats (string[]), catno, description, location (the
	 *                 seller's own Discogs location, 0.7.6). Other keys are ignored.
	 *                 Conditions and catno missing from the meta are read from the
	 *                 imported description (most records only have them there).
	 */
	public static function from( array $p ): array {
		$id         = (int) ( $p['id'] ?? 0 );
		$name       = trim( (string) ( $p['name'] ?? '' ) );
		$sku        = (string) ( $p['sku'] ?? '' );
		$formats    = array_values( array_map( 'strval', (array) ( $p['formats'] ?? array() ) ) );
		$listing_id = (string) ( $p['listing_id'] ?? '' );
		$parts      = explode( ' – ', $name, 2 );
		$manage     = (bool) ( $p['manage_stock'] ?? false );
		$desc       = (string) ( $p['description'] ?? '' );
		$media      = trim( (string) ( $p['media_condition'] ?? '' ) );
		$sleeve     = trim( (string) ( $p['sleeve_condition'] ?? '' ) );
		$catno      = trim( (string) ( $p['catno'] ?? '' ) );
		if ( '' !== $desc ) {
			$media  = '' !== $media ? $media : self::conditionFromDescription( $desc, 'Media' );
			$sleeve = '' !== $sleeve ? $sleeve : self::conditionFromDescription( $desc, 'Sleeve' );
			$catno  = '' !== $catno ? $catno : self::catnoFromDescription( $desc );
		}

		return array(
			'id'               => $id,
			'code'             => $id > 0 ? Code::fromProductId( $id ) : '',
			'name'             => $name,
			'artist'           => 2 === count( $parts ) ? trim( $parts[0] ) : '',
			'title'            => 2 === count( $parts ) ? trim( $parts[1] ) : $name,
			'sku'              => $sku,
			'stock'            => $manage && null !== ( $p['stock'] ?? null ) ? (int) $p['stock'] : null,
			'manage_stock'     => $manage,
			'image'            => (string) ( $p['image'] ?? '' ),
			'permalink'        => (string) ( $p['permalink'] ?? '' ),
			'listing_id'       => $listing_id,
			'release_id'       => self::releaseId( (string) ( $p['release_id'] ?? '' ), $desc ),
			'media_condition'  => $media,
			'sleeve_condition' => $sleeve,
			'grade'            => self::gradeLine( $media, $sleeve ),
			'formats'          => $formats,
			'catno'            => $catno,
			'location'         => trim( (string) ( $p['location'] ?? '' ) ),
			'on_discogs'       => '' !== $listing_id,
			'kind'             => self::kind( $sku, $formats ),
		);
	}

	/**
	 * Discogs release id: the meta, else the "Data provided by Discogs" link
	 * RecordToko puts under every imported description; '' when neither.
	 */
	public static function releaseId( string $meta, string $html ): string {
		$meta = trim( $meta );
		if ( preg_match( '/^\d{1,12}$/', $meta ) ) {
			return $meta;
		}
		return preg_match( '#discogs\.com/release/(\d{1,12})(?!\d)#', $html, $m ) ? $m[1] : '';
	}

	/** "Media condition: …" / "Sleeve condition: …" from the import lines; '' when absent. */
	public static function conditionFromDescription( string $html, string $which ): string {
		$re = '/' . preg_quote( $which, '/' ) . ' condition:\s*(?:<\/(?:strong|b)>)?\s*([^<\r\n]{1,80})/u';
		if ( ! preg_match( $re, $html, $m ) ) {
			return '';
		}
		return trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
	}

	/** Discogs grade in short: "Very Good Plus (VG+)" → "VG+", "Near Mint (NM or M-)" → "NM", "Generic" stays. */
	public static function gradeShort( string $condition ): string {
		$condition = trim( $condition );
		if ( preg_match( '/\(([^()]+)\)\s*$/u', $condition, $m ) ) {
			$parts = preg_split( '/\s+or\s+/i', trim( $m[1] ) );
			return trim( (string) $parts[0] );
		}
		return $condition;
	}

	/** "media / sleeve" in short ("NM / Generic"); only the media grade without a sleeve; '' without a media grade. */
	public static function gradeLine( string $media, string $sleeve ): string {
		$m = self::gradeShort( $media );
		if ( '' === $m ) {
			return '';
		}
		$s = self::gradeShort( $sleeve );
		return '' === $s ? $m : $m . ' / ' . $s;
	}

	/**
	 * Catalogue number from RecordToko's import line
	 * "Label: <first label name>[ (<catno>)]", which ends at the next tag
	 * or line break. Discogs label names can end in a group of their own
	 * ("Woodland Records (5)", "Not On Label (X Self-released)"), so the catno
	 * is the last group; a single group that looks like such a name part
	 * gives '' — better no catno on the sticker than a wrong one.
	 */
	public static function catnoFromDescription( string $html ): string {
		if ( ! preg_match( '/Label:\s*(?:<\/(?:strong|b)>)?\s*([^<\r\n]{1,240})/u', $html, $line ) ) {
			return '';
		}
		$value = trim( html_entity_decode( $line[1], ENT_QUOTES, 'UTF-8' ) );
		if ( ! preg_match( '/((?:\s*\([^()]{1,60}\))+)$/u', $value, $tail ) ) {
			return '';
		}
		preg_match_all( '/\(([^()]{1,60})\)/u', $tail[1], $groups );
		$all   = $groups[1];
		$catno = trim( (string) end( $all ) );
		// A lone 1–2 digit number is Discogs' label suffix ("Thunderbird (2)");
		// 3 digits or a leading zero are real catnos ("Wild Flower (330)", "Attack (001)").
		if ( 1 === count( $all ) && ( preg_match( '/^[1-9]\d?$/', $catno ) || preg_match( '/self-released$/i', $catno ) ) ) {
			return '';
		}
		if ( ! preg_match( '/[\p{L}\p{N}]/u', $catno ) || 0 === strcasecmp( 'none', $catno ) ) {
			return ''; // "-", "?", "none"
		}
		return $catno;
	}

	private static function kind( string $sku, array $formats ): string {
		if ( 0 === strpos( $sku, 'JOBLOT-' ) ) {
			return 'joblot';
		}
		return array() === $formats ? 'other' : 'record';
	}
}
