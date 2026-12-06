<?php
namespace RecordToko\FairScan;

/**
 * The price on a QR sticker (0.7.1). One choice for the whole shop, on the
 * Fair/Shop Scan settings page:
 *   none     no price: the sticker as before (the default)
 *   shop     the shop price as the shop shows it
 *   discogs  the price of the Discogs listing, which is what a customer sees
 *            after scanning the sticker; the shop price when no Discogs
 *            price is known (the app says so)
 * Built from plain values so it needs no WordPress: RTFS_Products hands in
 * the prices and WooCommerce's price settings.
 */
final class StickerPrice {
	public const NONE    = 'none';
	public const SHOP    = 'shop';
	public const DISCOGS = 'discogs';

	/** The setting as stored: one of the three choices; anything else is "no price". */
	public static function mode( $value ): string {
		return is_string( $value ) && in_array( $value, array( self::SHOP, self::DISCOGS ), true ) ? $value : self::NONE;
	}

	/**
	 * Which amount goes on the sticker.
	 *
	 * @param float|null $shop    the shop price as the shop displays it (wc_get_price_to_display)
	 * @param array|null $discogs the Discogs price, array{amount: float, currency: string}
	 *                            as RecordToko_WC_Product_Store::discogs_price() returns it; a
	 *                            currency of '' (unknown) counts as the shop currency, because
	 *                            RecordToko copies Discogs amounts without converting them
	 * @return array{amount: float, currency: string, fallback: bool}|null null: no price on the
	 *         sticker. fallback: the Discogs price was chosen but is not known, so the shop price is used.
	 */
	public static function choose( string $mode, ?float $shop, ?array $discogs, string $shopCurrency ): ?array {
		$mode = self::mode( $mode );
		if ( self::NONE === $mode ) {
			return null;
		}
		if ( self::DISCOGS === $mode && null !== $discogs && (float) ( $discogs['amount'] ?? 0 ) > 0 ) {
			$currency = (string) ( $discogs['currency'] ?? '' );
			return array(
				'amount'   => (float) $discogs['amount'],
				'currency' => '' !== $currency ? $currency : $shopCurrency,
				'fallback' => false,
			);
		}
		if ( null === $shop || $shop <= 0 ) {
			return null;
		}
		return array(
			'amount'   => $shop,
			'currency' => $shopCurrency,
			'fallback' => self::DISCOGS === $mode,
		);
	}

	/**
	 * The amount as plain text, the way WooCommerce's wc_price() shows it:
	 * symbol and its position, separators, number of decimals, trimmed
	 * zeros. No HTML, and normal spaces only. A symbol the sticker font
	 * cannot print (Windows-1252, see StickerPdf::toWin1252()), or no symbol
	 * at all, gives the ISO code set apart by a space: "PLN 12.50".
	 *
	 * @param array $style WooCommerce's price settings as its functions return them
	 *                     (HTML entities allowed): symbol, code (ISO), format ('%1$s' is
	 *                     the symbol, '%2$s' the amount), decimals, decimal_separator,
	 *                     thousand_separator, trim_zeros (bool)
	 */
	public static function format( float $amount, array $style ): string {
		$decimals = max( 0, (int) ( $style['decimals'] ?? 2 ) );
		$decimal  = self::plain( (string) ( $style['decimal_separator'] ?? '.' ) );
		$number   = number_format( $amount, $decimals, $decimal, self::plain( (string) ( $style['thousand_separator'] ?? '' ) ) );
		if ( ! empty( $style['trim_zeros'] ) && $decimals > 0 && '' !== $decimal ) {
			// Like wc_trim_zeros(): "17,00" becomes "17".
			$number = (string) preg_replace( '/' . preg_quote( $decimal, '/' ) . '0++$/', '', $number );
		}
		$format = self::plain( (string) ( $style['format'] ?? '' ) );
		if ( false === strpos( $format, '%2$s' ) ) {
			$format = '%1$s%2$s'; // WooCommerce's own default
		}
		$symbol = self::plain( (string) ( $style['symbol'] ?? '' ) );
		if ( '' === $symbol || ! self::printable( $symbol ) ) {
			// A code is a word: always a space, on the side where the symbol would be.
			$code   = strtoupper( trim( (string) ( $style['code'] ?? '' ) ) );
			$at     = strpos( $format, '%1$s' );
			$before = false === $at || $at < strpos( $format, '%2$s' );
			$text   = '' === $code ? $number : ( $before ? $code . ' ' . $number : $number . ' ' . $code );
			return self::spaces( $text );
		}
		return self::spaces( str_replace( array( '%1$s', '%2$s' ), array( $symbol, $number ), $format ) );
	}

	/**
	 * Did the price change since the sticker was printed? Only for a sticker
	 * that was printed with a price (remembered since 0.7.1) and that would
	 * get a price now.
	 */
	public static function changed( ?string $now, string $printed ): bool {
		return null !== $now && '' !== $printed && $now !== $printed;
	}

	/** Text without HTML tags or entities (this class runs without WordPress, so no wp_strip_all_tags()). */
	private static function plain( string $text ): string {
		return html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** Non-breaking, narrow and other Unicode spaces become one normal space. */
	private static function spaces( string $text ): string {
		return trim( (string) preg_replace( '/[\s\p{Zs}]+/u', ' ', $text ) );
	}

	/** Can the sticker font (Windows-1252) print every character? */
	private static function printable( string $text ): bool {
		return substr_count( StickerPdf::toWin1252( $text ), '?' ) === substr_count( $text, '?' );
	}
}
