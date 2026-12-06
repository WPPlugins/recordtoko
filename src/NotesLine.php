<?php
namespace RecordToko;

/**
 * The Notes line RecordToko writes into a product description (0.7.1).
 *
 * An import puts the listing's notes ('comments', as typed: see NotesText)
 * at the end of the first paragraph of the description, after the label and
 * the two conditions:
 *
 *   <p><strong>Label:</strong> …<br><strong>Media condition:</strong> …
 *   <br><strong>Sleeve condition:</strong> …<br><strong>Notes:</strong> …</p>
 *
 * The daily reconcile lets that line follow Discogs. follow() changes only
 * the Notes segment, and only while the description still holds exactly
 * what RecordToko wrote; everything else in the description stays the
 * seller's. Harmless rewriting by WordPress or an editor is tolerated: <br>,
 * <br/> and <br />; character references such as &#039;, &#39; or a plain
 * apostrophe, &quot;, &amp;, &gt;; and the classic editor's way of saving
 * (no <p>, line breaks instead of <br>).
 */
final class NotesLine {
    private const LABEL = '<strong>Notes:</strong> ';
    /** A line break inside the paragraph: a <br> in any spelling, or a newline (classic editor). */
    private const LINE_BREAK = '(?:[ \t]*(?i:<br\s*/?>)[ \t]*(?:\r?\n[ \t]*)?|[ \t]*\r?\n[ \t]*)';
    /**
     * Where RecordToko's paragraph ends: </p>, a blank line, a block element or the end of the text.
     * Line breaks before </p> count as nothing: notes typed with a trailing Enter end in one.
     */
    private const PARAGRAPH_END = '(?=\s*(?i:</p>)|[ \t]*\r?\n[ \t]*\r?\n|\s*(?i:<(?:table|p|div|ul|ol|h[1-6]|blockquote|figure)[\s>])|\s*$)';

    /** The Notes segment as an import writes it ('' for no notes). */
    public static function render( string $notes ): string {
        return '' !== $notes ? '<br>' . self::LABEL . htmlspecialchars( $notes ) : '';
    }

    /** Two notes texts that read the same in a description (whitespace does not count). */
    public static function same( string $a, string $b ): bool {
        return self::squash( $a ) === self::squash( $b );
    }

    /**
     * The description with the Notes segment following the notes on
     * Discogs: replaced ($old and $new set), added ($old empty) or removed
     * ($new empty). Null when the description no longer holds exactly what
     * RecordToko wrote: the segment of $old (or, to add one, RecordToko's
     * first paragraph without a Notes line) is not there exactly once.
     *
     * @param string $old the notes RecordToko last adopted, as typed
     * @param string $new the notes on Discogs now, as typed
     */
    public static function follow( string $description, string $old, string $new ): ?string {
        if ( self::same( $old, $new ) ) {
            return $description;
        }
        if ( '' === self::squash( $old ) ) {
            if ( 1 !== preg_match_all( self::paragraphPattern(), $description, $m, PREG_OFFSET_CAPTURE ) ) {
                return null;
            }
            // Added with the paragraph's own line break, right before its end.
            $at = $m[0][0][1] + strlen( $m[0][0][0] );
            return substr_replace( $description, $m['sep'][0][0] . self::LABEL . htmlspecialchars( $new ), $at, 0 );
        }
        if ( 1 !== preg_match_all( self::segmentPattern( $old ), $description, $m, PREG_OFFSET_CAPTURE ) ) {
            return null;
        }
        if ( '' === self::squash( $new ) ) {
            return substr_replace( $description, '', $m[0][0][1], strlen( $m[0][0][0] ) );
        }
        return substr_replace( $description, htmlspecialchars( $new ), $m['text'][0][1], strlen( $m['text'][0][0] ) );
    }

    /** RecordToko's first paragraph without a Notes line: label, media condition, sleeve condition. */
    private static function paragraphPattern(): string {
        return '~(?:(?<=<p>|<P>)|(?<=\n)|^)[ \t]*(?i:<strong>Label:</strong>)[^<\r\n]*' . self::LINE_BREAK
            . '(?i:<strong>Media condition:</strong>)[^<\r\n]*(?<sep>' . self::LINE_BREAK . ')'
            . '(?i:<strong>Sleeve condition:</strong>)[^<\r\n]*?' . self::PARAGRAPH_END . '~';
    }

    /** The Notes segment of $notes, up to the end of the paragraph (a leading line break in the notes counts as nothing). */
    private static function segmentPattern( string $notes ): string {
        return '~' . self::LINE_BREAK . '(?i:<strong>Notes:</strong>)\s*(?<text>' . self::textPattern( $notes ) . ')' . self::PARAGRAPH_END . '~';
    }

    /** $text as it may stand in HTML: each special character in any of its spellings. */
    private static function textPattern( string $text ): string {
        $spellings = array(
            '&'  => '(?:(?i:&amp;|&#0*38;|&#x0*26;)|&)',
            '<'  => '(?i:&lt;|&#0*60;|&#x0*3c;)',
            '>'  => '(?:(?i:&gt;|&#0*62;|&#x0*3e;)|>)',
            '"'  => '(?:(?i:&quot;|&#0*34;|&#x0*22;)|")',
            "'"  => '(?:(?i:&#0*39;|&#x0*27;|&apos;)|\')',
        );
        $pattern = '';
        foreach ( preg_split( '/(\s+|[&<>"\'])/', trim( $text ), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $piece ) {
            if ( isset( $spellings[ $piece ] ) ) {
                $pattern .= $spellings[ $piece ];
            } elseif ( '' === trim( $piece ) ) {
                $pattern .= '(?:\s|(?i:&nbsp;|&#0*160;|&#x0*a0;|<br\s*/?>)|\xc2\xa0)+';
            } else {
                $pattern .= preg_quote( $piece, '~' );
            }
        }
        return $pattern;
    }

    private static function squash( string $text ): string {
        return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
    }
}
