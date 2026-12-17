<?php
namespace RecordToko\FairScan;

/**
 * What is on a QR sticker and where (0.8.2): the shop's switches for its
 * lines, and the layout worked out once as drawing operations, which
 * StickerPdf prints and StickerSvg shows as the preview.
 *
 * Top to bottom: the QR code, the title (one or two lines), label · catno,
 * format · year, the grading, the location (white on a black bar) and,
 * when the shop chose one, the price. Each line that is on has its place,
 * also when a record has nothing for it, so a stack of stickers lines up.
 * The sticker grows per line (the QR keeps its size), never below 26 mm; the
 * measures are those of the proof prints of 16/17-12. Its length follows
 * from the switches alone, with a price or without, so one print job has one
 * length.
 */
final class StickerLayout {
	/** mm a text line takes, and the location bar (its own descenders and the bar clear of the line above). */
	private const ROW     = 2.2;
	private const BAR_ROW = 2.7;
	/** Baseline of the first line under the QR: without a price (layout A), with one (layout B). */
	private const A_FIRST = 20.2;
	private const B_FIRST = 17.6;
	/** From the last line of layout A to the end of the sticker; from the price to the end in layout B. */
	private const A_TAIL     = 3.6;
	private const PRICE_TAIL = 3.0;
	/** The location bar: from 1.75 mm above its baseline, 2.3 mm high, 1.2 mm wider than its text each side. */
	private const BAR_UP  = 1.75;
	private const BAR_H   = 2.3;
	private const BAR_PAD = 1.2;
	/** A bar that is the first line under the QR sits this much lower, as clear of the QR as a first text line's capitals (the length stays 26 mm). */
	private const BAR_DROP = 0.5;
	private const MIN_LEN = 26.0;
	/** A DK-22210 roll: 30.48 m of 29 mm continuous paper. */
	private const ROLL_MM = 30480;

	private const LINE_PT = 5.0; // title, label · catno, format · year
	private const MARK_PT = 5.5; // grading, location

	private const DEFAULTS = array(
		'title'       => true,
		'title_lines' => 1,
		'label'       => false,
		'format'      => false,
		'grade'       => true,
		'location'    => false,
	);
	private const SWITCHES = array( 'title', 'label', 'format', 'grade', 'location' );

	/** @var array{title: bool, title_lines: int, label: bool, format: bool, grade: bool, location: bool} */
	private $set;

	private function __construct( array $set ) {
		$this->set = $set;
	}

	/** The sticker of before 0.8.2: title on one line and the grading. */
	public static function defaults(): self {
		return new self( self::DEFAULTS );
	}

	/**
	 * The stored option (or a REST request): anything that is not there, or
	 * not an array at all (get_option() gives false before the option exists),
	 * is the sticker of before.
	 */
	public static function fromArray( $value ): self {
		$set = self::DEFAULTS;
		if ( is_array( $value ) ) {
			foreach ( self::SWITCHES as $key ) {
				if ( array_key_exists( $key, $value ) ) {
					$set[ $key ] = self::isOn( $value[ $key ] );
				}
			}
			$set['title_lines'] = self::lines( $value['title_lines'] ?? 1 );
		}
		return new self( $set );
	}

	/** The wp-admin form: a checkbox that is off is not posted, so a switch that is missing is off. */
	public static function fromForm( $posted ): self {
		$posted = is_array( $posted ) ? $posted : array();
		$set    = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$set[ $key ] = 'title_lines' === $key ? self::lines( $posted[ $key ] ?? 1 ) : self::isOn( $posted[ $key ] ?? false );
		}
		return new self( $set );
	}

	/** @return array{title: bool, title_lines: int, label: bool, format: bool, grade: bool, location: bool} */
	public function toArray(): array {
		return $this->set;
	}

	/** The length of every sticker in mm, one decimal. */
	public function lengthMm(): float {
		$texts = $this->textRows();
		$last  = self::A_FIRST;
		if ( $texts > 0 ) {
			$last += self::ROW * ( $texts - 1 ) + ( $this->set['location'] ? self::BAR_ROW : 0.0 );
		}
		$length = 0 === $texts && ! $this->set['location'] ? self::MIN_LEN : $last + self::A_TAIL;
		return round( max( self::MIN_LEN, $length ), 1 );
	}

	/** About how many stickers one roll gives. */
	public function perRoll(): int {
		return (int) floor( self::ROLL_MM / $this->lengthMm() );
	}

	/** Does the sticker carry anything a read of Discogs right before printing brings up to date? */
	public function needsDiscogsRead( string $priceMode ): bool {
		return StickerPrice::NONE !== StickerPrice::mode( $priceMode ) || $this->set['grade'] || $this->set['location'];
	}

	/**
	 * The sticker's drawing operations, in mm from the top left of a page
	 * 29 mm wide and lengthMm() long. Text is Windows-1252, centred and cut
	 * to fit; y of a text is its baseline, w its width.
	 *
	 * @param array $sticker url, title, label, catno, format, year, grade, location, price (missing: '')
	 * @return array{w: float, h: float, ops: array<int, array>}
	 */
	public function draw( array $sticker ): array {
		$get    = static function ( string $key ) use ( $sticker ): string {
			return trim( (string) ( $sticker[ $key ] ?? '' ) );
		};
		$price  = StickerPdf::toWin1252( $get( 'price' ) );
		$priced = '' !== $price;
		$size   = $priced ? StickerPdf::PRICED_QR_SIZE : StickerPdf::QR_SIZE;
		$length = $this->lengthMm();
		$ops    = array(
			array(
				'op'   => 'qr',
				'url'  => $get( 'url' ),
				'x'    => round( ( StickerPdf::PAGE_W - $size ) / 2, 4 ),
				'y'    => $priced ? StickerPdf::PRICED_QR_TOP : StickerPdf::QR_TOP,
				'size' => $size,
			),
		);
		$y      = null;
		foreach ( $this->rows( $get ) as $row ) {
			$y = null === $y ? ( $priced ? self::B_FIRST : self::A_FIRST ) + ( 'bar' === $row['kind'] ? self::BAR_DROP : 0.0 ) : $y + ( 'bar' === $row['kind'] ? self::BAR_ROW : self::ROW );
			if ( '' === $row['text'] ) {
				continue;
			}
			if ( 'bar' === $row['kind'] ) {
				$text  = StickerPdf::cut( $row['text'], self::MARK_PT, StickerPdf::TEXT_W - 2 * self::BAR_PAD );
				$width = StickerPdf::textWidthMm( $text, self::MARK_PT ) + 2 * self::BAR_PAD;
				$ops[] = array(
					'op' => 'bar',
					'x'  => round( ( StickerPdf::PAGE_W - $width ) / 2, 4 ),
					'y'  => round( $y - self::BAR_UP, 4 ),
					'w'  => round( $width, 4 ),
					'h'  => self::BAR_H,
				);
				$ops[] = self::text( $text, self::MARK_PT, $y, true );
				continue;
			}
			$ops[] = self::text( StickerPdf::cut( $row['text'], $row['pt'] ), $row['pt'], $y, false );
		}
		if ( $priced ) {
			$ops[] = self::text( StickerPdf::cut( StickerPdf::spacedPrice( $price ), StickerPdf::PRICE_PT ), StickerPdf::PRICE_PT, $length - self::PRICE_TAIL, false );
		}
		return array(
			'w'   => StickerPdf::PAGE_W,
			'h'   => $length,
			'ops' => $ops,
		);
	}

	/** The lines that are on, top to bottom: kind (text|bar), Windows-1252 text ('' for an empty line) and size. */
	private function rows( callable $get ): array {
		$rows = array();
		$add  = static function ( string $text, float $pt, string $kind = 'text' ) use ( &$rows ): void {
			$rows[] = array(
				'kind' => $kind,
				'text' => $text,
				'pt'   => $pt,
			);
		};
		if ( $this->set['title'] ) {
			$title = StickerPdf::toWin1252( trim( (string) preg_replace( '/\s+/u', ' ', $get( 'title' ) ) ) );
			$lines = 2 === $this->set['title_lines'] ? self::wrap( $title, self::LINE_PT ) : array( $title );
			foreach ( $lines as $line ) {
				$add( $line, self::LINE_PT );
			}
		}
		if ( $this->set['label'] ) {
			$add( self::joined( $get( 'label' ), $get( 'catno' ) ), self::LINE_PT );
		}
		if ( $this->set['format'] ) {
			$add( self::joined( $get( 'format' ), $get( 'year' ) ), self::LINE_PT );
		}
		if ( $this->set['grade'] ) {
			$add( StickerPdf::toWin1252( $get( 'grade' ) ), self::MARK_PT );
		}
		if ( $this->set['location'] ) {
			$add( StickerPdf::toWin1252( $get( 'location' ) ), self::MARK_PT, 'bar' );
		}
		return $rows;
	}

	private function textRows(): int {
		$n = $this->set['title'] ? $this->set['title_lines'] : 0;
		foreach ( array( 'label', 'format', 'grade' ) as $key ) {
			$n += $this->set[ $key ] ? 1 : 0;
		}
		return $n;
	}

	/**
	 * A Windows-1252 title over two lines, word by word: the first as full as
	 * fits, the rest on the second, cut there when it is still too long. A
	 * first word that does not fit on a line alone is cut on the first line,
	 * with the second left empty.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function wrap( string $title, float $pt ): array {
		if ( StickerPdf::textWidthMm( $title, $pt ) <= StickerPdf::TEXT_W ) {
			return array( $title, '' );
		}
		$words = explode( ' ', $title );
		$first = '';
		while ( array() !== $words ) {
			$try = '' === $first ? $words[0] : $first . ' ' . $words[0];
			if ( StickerPdf::textWidthMm( $try, $pt ) > StickerPdf::TEXT_W ) {
				break;
			}
			$first = $try;
			array_shift( $words );
		}
		if ( '' === $first ) {
			return array( $title, '' ); // cut when drawn
		}
		return array( $first, implode( ' ', $words ) );
	}

	/** "a · b", or the one of them that is there, in Windows-1252. */
	private static function joined( string $a, string $b ): string {
		$parts = array_filter(
			array( $a, $b ),
			static function ( string $s ): bool {
				return '' !== $s;
			}
		);
		return StickerPdf::toWin1252( implode( ' · ', $parts ) ); // a middle dot, \xB7 in Windows-1252
	}

	private static function text( string $win1252, float $pt, float $baseline, bool $white ): array {
		$width = StickerPdf::textWidthMm( $win1252, $pt );
		return array(
			'op'    => 'text',
			'text'  => $win1252,
			'pt'    => $pt,
			'x'     => round( ( StickerPdf::PAGE_W - $width ) / 2, 4 ),
			'y'     => round( $baseline, 4 ),
			'w'     => round( $width, 4 ),
			'white' => $white,
		);
	}

	private static function isOn( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true', 'on', 'yes' ), true );
	}

	private static function lines( $value ): int {
		return 2 === (int) $value ? 2 : 1;
	}
}
