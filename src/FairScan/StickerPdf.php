<?php
namespace RecordToko\FairScan;

use RecordToko\Vendor\chillerlan\QRCode\QRCode;
use RecordToko\Vendor\chillerlan\QRCode\QROptions;
use RecordToko_Vendor_FPDF as FPDF; // RecordToko's prefixed copy (modules/fair-scan/vendor-prefixed)

/**
 * QR stickers for a 29 mm continuous label roll (Brother DK-22210): one PDF
 * page of 29 × 26 mm per sticker, printed through the normal print dialog.
 *
 * Content is deliberately minimal: the QR code, a tiny "Artist – Title" so a
 * stack of stickers can be matched to the right sleeves, and the Discogs
 * grading as "media / sleeve". A price only when the shop chose one on the
 * Fair/Shop Scan settings page (0.7.1, see StickerPrice): that sticker gets
 * layout B, with a smaller QR and the price large on a line of its own.
 * Without a price the sticker is exactly as before.
 */
final class StickerPdf {
	public const PAGE_W  = 29.0;  // mm, across the roll
	public const PAGE_H  = 26.0;  // mm, along the roll
	public const QR_SIZE = 15.5;  // mm, without quiet zone
	// The QL-820NWB drops about 1–1.5 mm at a cut edge and reports 3 mm feed
	// margins (proefprint 20-11), so the QR and the text stay clear of both ends.
	public const QR_TOP  = 2.4;   // mm
	public const TEXT_W  = 26.0;  // mm available for a text line
	// Bold only: regular 4.5–5 pt strokes ran shut on the thermal paper.
	public const FONT_STYLE     = 'B';
	public const TITLE_PT       = 5.0;
	public const GRADE_PT       = 5.5;
	public const TITLE_BASELINE = 20.2; // mm from the top
	public const GRADE_BASELINE = 22.4; // mm from the top

	// Layout B, for a sticker with a price (0.7.1; proof print 04-12 approved):
	// title and grade keep their size, the price is set larger underneath.
	public const PRICED_QR_SIZE        = 13.5; // mm, without quiet zone
	public const PRICED_QR_TOP         = 2.0;  // mm
	public const PRICED_TITLE_BASELINE = 17.6; // mm from the top
	public const PRICED_GRADE_BASELINE = 19.8; // mm from the top
	public const PRICE_PT              = 8.5;
	public const PRICE_BASELINE        = 23.0; // mm from the top: 3 mm feed margin left

	/** Windows-1252 bytes for the code points 0x80–0x9F that differ from Latin-1. */
	private const WIN1252 = array(
		0x20AC => "\x80", 0x201A => "\x82", 0x0192 => "\x83", 0x201E => "\x84", 0x2026 => "\x85",
		0x2020 => "\x86", 0x2021 => "\x87", 0x02C6 => "\x88", 0x2030 => "\x89", 0x0160 => "\x8A",
		0x2039 => "\x8B", 0x0152 => "\x8C", 0x017D => "\x8E", 0x2018 => "\x91", 0x2019 => "\x92",
		0x201C => "\x93", 0x201D => "\x94", 0x2022 => "\x95", 0x2013 => "\x96", 0x2014 => "\x97",
		0x02DC => "\x98", 0x2122 => "\x99", 0x0161 => "\x9A", 0x203A => "\x9B", 0x0153 => "\x9C",
		0x017E => "\x9E", 0x0178 => "\x9F",
	);

	/**
	 * @param array<int, array{url: string, title: string, grade?: string, price?: string}> $stickers
	 *        price: the price as plain text ("€ 17,50", see StickerPrice::format()); a
	 *        non-empty price gives that sticker layout B, without one it keeps the old layout
	 * @return string PDF bytes
	 */
	public static function render( array $stickers ): string {
		if ( array() === $stickers ) {
			throw new \InvalidArgumentException( 'No stickers to render.' );
		}
		$pdf = self::newPdf();
		$pdf->SetMargins( 0, 0, 0 );
		$pdf->SetAutoPageBreak( false );
		$pdf->SetCreator( 'RecordToko Fair Scan' );
		$pdf->SetTitle( 'QR stickers' );
		$pdf->SetFillColor( 0, 0, 0 );
		$pdf->SetTextColor( 0, 0, 0 );
		foreach ( $stickers as $s ) {
			$price  = self::toWin1252( trim( (string) ( $s['price'] ?? '' ) ) );
			$priced = '' !== $price;
			$pdf->AddPage();
			self::drawQr( $pdf, (string) $s['url'], $priced ? self::PRICED_QR_SIZE : self::QR_SIZE, $priced ? self::PRICED_QR_TOP : self::QR_TOP );
			$pdf->SetFont( 'Helvetica', self::FONT_STYLE, self::TITLE_PT );
			self::centredText( $pdf, self::fitTitle( (string) $s['title'] ), $priced ? self::PRICED_TITLE_BASELINE : self::TITLE_BASELINE );
			$grade = self::toWin1252( trim( (string) ( $s['grade'] ?? '' ) ) );
			if ( '' !== $grade ) {
				$pdf->SetFont( 'Helvetica', self::FONT_STYLE, self::GRADE_PT );
				self::centredText( $pdf, self::cut( $grade, self::GRADE_PT ), $priced ? self::PRICED_GRADE_BASELINE : self::GRADE_BASELINE );
			}
			if ( $priced ) {
				$pdf->SetFont( 'Helvetica', self::FONT_STYLE, self::PRICE_PT );
				self::centredText( $pdf, self::cut( self::spacedPrice( $price ), self::PRICE_PT ), self::PRICE_BASELINE );
			}
		}
		return $pdf->Output( 'S' );
	}

	/** Modules per side (no quiet zone): 29 = version 3. */
	public static function matrixSize( string $url ): int {
		return self::matrix( $url )->size();
	}

	/** UTF-8 → Windows-1252 for FPDF's core fonts; anything else becomes "?". */
	public static function toWin1252( string $text ): string {
		$out = '';
		$len = preg_match_all( '/./us', $text, $chars );
		if ( false === $len || 0 === $len ) {
			return '' === $text ? '' : '?';
		}
		foreach ( $chars[0] as $ch ) {
			$cp = self::codePoint( $ch );
			if ( $cp < 0x80 ) {
				$out .= $ch;
			} elseif ( $cp >= 0xA0 && $cp <= 0xFF ) {
				$out .= chr( $cp );
			} elseif ( isset( self::WIN1252[ $cp ] ) ) {
				$out .= self::WIN1252[ $cp ];
			} else {
				$out .= '?';
			}
		}
		return $out;
	}

	/**
	 * The price as it is drawn: a currency symbol that touches the amount
	 * ("€17,99", "17,99€", shops whose price format has no space) gets one
	 * space, because bold thermal print runs the two together. Only on the
	 * sticker: the price text itself (StickerPrice::format(), remembered at
	 * printing for the "price changed since" check) stays as the shop shows it.
	 * A symbol may hold dots or spaces itself ("kr.", "B/.", "Bs F"); the amount
	 * always starts and ends with a digit (StickerPrice::format()).
	 */
	public static function spacedPrice( string $win1252 ): string {
		$text = (string) preg_replace( '/^(\D*[^\d\s])(?=\d)/', '$1 ', $win1252 );
		return (string) preg_replace( '/(?<=\d)([^\d\s]\D*)$/', ' $1', $text );
	}

	/** The title as one Windows-1252 line that fits TEXT_W at TITLE_PT. */
	public static function fitTitle( string $title ): string {
		return self::cut( self::toWin1252( trim( preg_replace( '/\s+/u', ' ', $title ) ) ), self::TITLE_PT );
	}

	/** Width in mm of a Windows-1252 string in the sticker font at the given size. */
	public static function textWidthMm( string $win1252, float $pt ): float {
		static $probe = null;
		if ( null === $probe ) {
			$probe = new FPDF( 'L', 'mm', array( self::PAGE_W, self::PAGE_H ) );
			$probe->AddPage();
		}
		$probe->SetFont( 'Helvetica', self::FONT_STYLE, $pt );
		return (float) $probe->GetStringWidth( $win1252 );
	}

	private static function cut( string $win1252, float $pt ): string {
		if ( self::textWidthMm( $win1252, $pt ) <= self::TEXT_W ) {
			return $win1252;
		}
		$ellipsis = "\x85";
		$text     = $win1252;
		while ( '' !== $text && self::textWidthMm( rtrim( $text ) . $ellipsis, $pt ) > self::TEXT_W ) {
			$text = substr( $text, 0, -1 );
		}
		return rtrim( $text ) . $ellipsis;
	}

	private static function centredText( FPDF $pdf, string $text, float $baseline ): void {
		if ( '' === $text ) {
			return;
		}
		$x = ( self::PAGE_W - $pdf->GetStringWidth( $text ) ) / 2;
		$pdf->Text( $x, $baseline, $text );
	}

	/**
	 * Dark modules as one filled path of horizontal runs: a single fill has no
	 * anti-aliasing seams between neighbouring rows, which separate
	 * rectangles show as white hairlines in viewers and on some printers.
	 */
	private static function drawQr( FPDF $pdf, string $url, float $size, float $top ): void {
		$matrix = self::matrix( $url );
		$n      = $matrix->size();
		$module = $size / $n;
		$left   = ( self::PAGE_W - $size ) / 2;
		$rects  = array();
		for ( $y = 0; $y < $n; $y++ ) {
			$x = 0;
			while ( $x < $n ) {
				if ( ! $matrix->check( $x, $y ) ) {
					$x++;
					continue;
				}
				$start = $x;
				while ( $x < $n && $matrix->check( $x, $y ) ) {
					$x++;
				}
				$rects[] = array( $left + $start * $module, $top + $y * $module, ( $x - $start ) * $module, $module );
			}
		}
		$pdf->fillRects( $rects );
	}

	/** FPDF with one extra operation: fill many rectangles as a single path. */
	private static function newPdf(): FPDF {
		return new class( 'L', 'mm', array( self::PAGE_W, self::PAGE_H ) ) extends FPDF {
			/** @param array<int, array{0: float, 1: float, 2: float, 3: float}> $rects x, y, w, h in mm */
			public function fillRects( array $rects ): void {
				if ( array() === $rects ) {
					return;
				}
				$ops = '';
				foreach ( $rects as $r ) {
					$ops .= sprintf( '%.3F %.3F %.3F %.3F re ', $r[0] * $this->k, ( $this->h - $r[1] ) * $this->k, $r[2] * $this->k, -$r[3] * $this->k );
				}
				$this->_out( $ops . 'f' );
			}
		};
	}

	private static function matrix( string $url ): \RecordToko\Vendor\chillerlan\QRCode\Data\QRMatrix {
		$options = new QROptions(
			array(
				'eccLevel'     => QRCode::ECC_M,
				'version'      => QRCode::VERSION_AUTO,
				'addQuietzone' => false,
			)
		);
		return ( new QRCode( $options ) )->getMatrix( $url );
	}

	private static function codePoint( string $ch ): int {
		$b = array_values( unpack( 'C*', $ch ) );
		switch ( count( $b ) ) {
			case 1:
				return $b[0];
			case 2:
				return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
			case 3:
				return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
			default:
				return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
		}
	}
}
