<?php
namespace RecordToko\FairScan;

/**
 * The preview of a sticker in the app (0.8.2): the same drawing operations
 * as the PDF (StickerLayout::draw()), as SVG in mm. Each text is stretched
 * to the width the PDF font measures, so a line that is cut on paper is cut
 * the same way here, whatever font the phone has.
 */
final class StickerSvg {
	private const PT_MM = 0.3528; // 1 pt in mm
	private const FONT  = 'Helvetica, Arial, sans-serif';

	public static function render( array $sticker, StickerLayout $layout ): string {
		$drawn = $layout->draw( $sticker );
		$w     = self::num( $drawn['w'] );
		$h     = self::num( $drawn['h'] );
		$out   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . 'mm" height="' . $h . 'mm">';
		$out  .= '<rect width="' . $w . '" height="' . $h . '" fill="#fff"/>';
		foreach ( $drawn['ops'] as $op ) {
			if ( 'qr' === $op['op'] ) {
				$d = '';
				foreach ( StickerPdf::qrRects( $op['url'], $op['size'], $op['x'], $op['y'] ) as $r ) {
					$d .= 'M' . self::num( $r[0] ) . ' ' . self::num( $r[1] ) . 'h' . self::num( $r[2] ) . 'v' . self::num( $r[3] ) . 'h-' . self::num( $r[2] ) . 'z';
				}
				$out .= '<path d="' . $d . '" fill="#000"/>';
			} elseif ( 'bar' === $op['op'] ) {
				$out .= '<rect x="' . self::num( $op['x'] ) . '" y="' . self::num( $op['y'] ) . '" width="' . self::num( $op['w'] ) . '" height="' . self::num( $op['h'] ) . '" fill="#000"/>';
			} elseif ( 'text' === $op['op'] && '' !== $op['text'] ) {
				$out .= '<text x="' . self::num( $op['x'] ) . '" y="' . self::num( $op['y'] ) . '" font-family="' . self::FONT . '" font-weight="700"'
					. ' font-size="' . self::num( $op['pt'] * self::PT_MM ) . '" textLength="' . self::num( $op['w'] ) . '" lengthAdjust="spacingAndGlyphs"'
					. ' fill="' . ( $op['white'] ? '#fff' : '#000' ) . '">'
					. htmlspecialchars( StickerPdf::toUtf8( $op['text'] ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) . '</text>';
			}
		}
		return $out . '</svg>';
	}

	/** A number in mm as short as it can be written, at most 4 decimals. */
	private static function num( float $mm ): string {
		$text = rtrim( rtrim( sprintf( '%.4F', $mm ), '0' ), '.' );
		return '-0' === $text ? '0' : $text;
	}
}
