<?php
namespace RecordToko;

/**
 * How RecordToko's own text in a product description is found again
 * (0.8.0, out of NotesLine): the line breaks and paragraph ends an import
 * writes, and a typed text in every spelling WordPress or an editor may have
 * saved it in. Used by NotesLine (the Notes line) and GradeLine (the media
 * and sleeve condition).
 */
final class DescriptionText {
    /** A line break inside the paragraph: a <br> in any spelling, or a newline (classic editor). */
    public const LINE_BREAK = '(?:[ \t]*(?i:<br\s*/?>)[ \t]*(?:\r?\n[ \t]*)?|[ \t]*\r?\n[ \t]*)';
    /**
     * Where RecordToko's paragraph ends: </p>, a blank line, a block element or the end of the text.
     * Line breaks before </p> count as nothing: notes typed with a trailing Enter end in one.
     */
    public const PARAGRAPH_END = '(?=\s*(?i:</p>)|[ \t]*\r?\n[ \t]*\r?\n|\s*(?i:<(?:table|p|div|ul|ol|h[1-6]|blockquote|figure)[\s>])|\s*$)';

    /** $text as it may stand in HTML: each special character in any of its spellings. */
    public static function textPattern( string $text ): string {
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

    public static function squash( string $text ): string {
        return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
    }
}
