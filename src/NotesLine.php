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
    /** The Notes segment as an import writes it ('' for no notes). */
    public static function render( string $notes ): string {
        return '' !== $notes ? '<br>' . self::LABEL . htmlspecialchars( $notes ) : '';
    }

    /** Two notes texts that read the same in a description (whitespace does not count). */
    public static function same( string $a, string $b ): bool {
        return DescriptionText::squash( $a ) === DescriptionText::squash( $b );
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
        if ( '' === DescriptionText::squash( $old ) ) {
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
        if ( '' === DescriptionText::squash( $new ) ) {
            return substr_replace( $description, '', $m[0][0][1], strlen( $m[0][0][0] ) );
        }
        return substr_replace( $description, htmlspecialchars( $new ), $m['text'][0][1], strlen( $m['text'][0][0] ) );
    }

    /** RecordToko's first paragraph without a Notes line: label, media condition, sleeve condition. */
    private static function paragraphPattern(): string {
        return '~(?:(?<=<p>|<P>)|(?<=\n)|^)[ \t]*(?i:<strong>Label:</strong>)[^<\r\n]*' . DescriptionText::LINE_BREAK
            . '(?i:<strong>Media condition:</strong>)[^<\r\n]*(?<sep>' . DescriptionText::LINE_BREAK . ')'
            . '(?i:<strong>Sleeve condition:</strong>)[^<\r\n]*?' . DescriptionText::PARAGRAPH_END . '~';
    }

    /** The Notes segment of $notes, up to the end of the paragraph (a leading line break in the notes counts as nothing). */
    private static function segmentPattern( string $notes ): string {
        return '~' . DescriptionText::LINE_BREAK . '(?i:<strong>Notes:</strong>)\s*(?<text>' . DescriptionText::textPattern( $notes ) . ')' . DescriptionText::PARAGRAPH_END . '~';
    }
}
