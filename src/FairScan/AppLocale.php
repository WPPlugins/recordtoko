<?php
namespace RecordToko\FairScan;

/**
 * Language of the app, chosen with the NL/EN button: the app's own choice,
 * independent of the site and the admin language. English is the source
 * language and always available; other languages are RecordToko's
 * translation files (.mo or .l10n.php) that the site has.
 */
final class AppLocale {
	public const SOURCE = 'en_US';

	/**
	 * @param string[] $files translation file paths (glob results)
	 * @return string[] sorted locales, English included
	 */
	public static function available( array $files ): array {
		$out = array( self::SOURCE );
		foreach ( $files as $f ) {
			if ( preg_match( '#(?:^|/)recordtoko-([a-z]{2,3}_[A-Z]{2})\.(?:mo|l10n\.php)$#', (string) $f, $m ) ) {
				$out[] = $m[1];
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * The saved choice if it is available; else the site language, or a
	 * shipped locale of the same language ("nl_BE" → "nl_NL"); else English.
	 *
	 * @param string[] $available
	 */
	public static function pick( string $saved, string $site, array $available ): string {
		if ( '' !== $saved && in_array( $saved, $available, true ) ) {
			return $saved;
		}
		if ( in_array( $site, $available, true ) ) {
			return $site;
		}
		$lang = strtolower( (string) strtok( $site, '_' ) );
		foreach ( $available as $loc ) {
			if ( '' !== $lang && 0 === strpos( $loc, $lang . '_' ) ) {
				return $loc;
			}
		}
		return self::SOURCE;
	}

	/** Button label: the language part in capitals ("nl_NL" → "NL"). */
	public static function label( string $locale ): string {
		return strtoupper( (string) strtok( $locale, '_' ) );
	}
}
