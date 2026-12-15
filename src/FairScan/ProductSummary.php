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
	 *                 formats (string[]), catno, label (0.7.7), description,
	 *                 location (the seller's own Discogs location, 0.7.6). Other
	 *                 keys are ignored. Conditions, catno and label missing from
	 *                 the meta are read from the imported description (most
	 *                 records only have them there).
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
		$label      = self::labelName( (string) ( $p['label'] ?? '' ) );
		if ( '' !== $desc ) {
			// The daily reconciliation fills in the catno of every linked record that misses it (0.7.0):
			// one without has none. Of a record no longer linked it may just not be known (imports before
			// 0.7.0 kept it in the description only).
			$known  = '' !== $catno || '' !== $listing_id ? $catno : null;
			$label  = '' !== $label ? $label : self::labelFromDescription( $desc, $known );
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
			'label'            => $label,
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

	/** Longest label name shown from a description: beyond it, it is a text rather than a name. */
	private const LABEL_MAX = 60;

	/**
	 * The label from RecordToko's own import line "Label: <label>[ (<catno>)]"
	 * (0.7.7): the line without its catno group — or without a placeholder
	 * group ("(-)", "(none)") where the catno would be — and without the
	 * number Discogs adds to label names that share a name ("(5)"); '' when
	 * there is no such line (a text the seller wrote is none), or when what
	 * is left is too long for a name.
	 *
	 * @param string|null $catno the record's catalogue number as Discogs gave
	 *                           it, '' when it is known to have none: exactly
	 *                           that is taken off the line. null, or another
	 *                           one than in the line: the last group is the
	 *                           catno when it looks like one.
	 */
	public static function labelFromDescription( string $html, ?string $catno = null ): string {
		// The start of the line as NotesLine knows it: a paragraph or line of its own.
		if ( ! preg_match( '~(?:(?<=<p>|<P>)|(?<=\n)|^)[ \t]*(?i:<strong>Label:</strong>)[ \t]*([^<\r\n]{1,240})~u', $html, $line ) ) {
			return '';
		}
		$value = trim( html_entity_decode( $line[1], ENT_QUOTES, 'UTF-8' ) );
		$label = self::withoutCatno( $value, (string) $catno );
		if ( null === $label && preg_match( '/^(.*?)\s*(\((?:[^()]++|(?2))*+\))$/u', $value, $m ) ) {
			$group = trim( substr( $m[2], 1, -1 ) );
			if ( ! preg_match( '/[\p{L}\p{N}]/u', $group ) || 0 === strcasecmp( 'none', $group )
				|| ( '' !== $catno && self::looksLikeCatno( $group, $line[0] ) ) ) {
				$label = $m[1];
			}
		}
		$label = self::labelName( $label ?? $value );
		return preg_match( '/^.{1,' . self::LABEL_MAX . '}$/us', $label ) ? $label : '';
	}

	/** "Studio One (SO 1 (A))" without the catno "SO 1 (A)"; null when it does not end with it. A record can have several ("X 9, SO 1 (A)"). */
	private static function withoutCatno( string $value, string $catno ): ?string {
		foreach ( array_merge( array( $catno ), explode( ',', $catno ) ) as $one ) {
			$end = '(' . trim( $one ) . ')';
			if ( '()' !== $end && strlen( $value ) > strlen( $end ) && substr( $value, -strlen( $end ) ) === $end ) {
				return trim( substr( $value, 0, -strlen( $end ) ) );
			}
		}
		return null;
	}

	/** The last group of an import line: the catno as catnoFromDescription() reads it, or one with brackets of its own (no label name ends so, but "Not On Label (X (2) Self-released)"). */
	private static function looksLikeCatno( string $group, string $line ): bool {
		return false !== strpos( $group, '(' ) ? ! preg_match( '/self-released$/i', $group ) : $group === self::catnoFromDescription( $line );
	}

	/** A Discogs label name without the number Discogs adds to names that share one ("Thunderbird (2)" → "Thunderbird"). */
	public static function labelName( string $name ): string {
		return trim( (string) preg_replace( '/\s*\(\d{1,2}\)$/u', '', trim( $name ) ) );
	}

	private static function kind( string $sku, array $formats ): string {
		if ( 0 === strpos( $sku, 'JOBLOT-' ) ) {
			return 'joblot';
		}
		return array() === $formats ? 'other' : 'record';
	}
}
