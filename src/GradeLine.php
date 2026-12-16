<?php
namespace RecordToko;

/**
 * The media and sleeve condition in the text an import writes (0.8.0): the
 * line in the description,
 *
 *   <strong>Media condition:</strong> …<br><strong>Sleeve condition:</strong> …
 *
 * and the short description "media / sleeve". The daily reconcile lets both
 * follow a grade changed on Discogs. Like NotesLine, only text that still
 * reads exactly as RecordToko wrote it is changed; anything the seller
 * edited stays theirs (null comes back).
 */
final class GradeLine {
    public const MEDIA  = 'Media condition';
    public const SLEEVE = 'Sleeve condition';

    /** The short description an import writes: "media / sleeve", only the media grade without a sleeve grade, '' without a media grade. */
    public static function short( string $media, string $sleeve ): string {
        $media  = trim( $media );
        $sleeve = trim( $sleeve );
        if ( '' === $media ) {
            return '';
        }
        return htmlspecialchars( $media ) . ( '' !== $sleeve ? ' / ' . htmlspecialchars( $sleeve ) : '' );
    }

    /**
     * The description with the grade after $label ("Media condition" or
     * "Sleeve condition") changed from $old to $new; the description itself
     * when the two read the same. An empty $old: the line shows no grade, as
     * an import without that grade wrote it (see hasEmptyLine()), and gets
     * $new. Null when the line with exactly $old is not there exactly once
     * (edited, removed, or written twice).
     */
    public static function follow( string $description, string $label, string $old, string $new ): ?string {
        if ( DescriptionText::squash( $old ) === DescriptionText::squash( $new ) ) {
            return $description;
        }
        if ( '' === DescriptionText::squash( $old ) ) {
            if ( 1 !== preg_match_all( self::emptyLinePattern( $label ), $description, $m, PREG_OFFSET_CAPTURE ) ) {
                return null;
            }
            return substr_replace( $description, ' ' . htmlspecialchars( trim( $new ) ), $m['gap'][0][1], strlen( $m['gap'][0][0] ) );
        }
        if ( 1 !== preg_match_all( self::linePattern( $label, $old ), $description, $m, PREG_OFFSET_CAPTURE ) ) {
            return null;
        }
        return substr_replace( $description, htmlspecialchars( trim( $new ) ), $m['text'][0][1], strlen( $m['text'][0][0] ) );
    }

    /** Whether the line after $label reads exactly $grade, once: then it needs no change (the shop field was what changed). */
    public static function reads( string $description, string $label, string $grade ): bool {
        return '' !== DescriptionText::squash( $grade ) && 1 === preg_match_all( self::linePattern( $label, $grade ), $description );
    }

    /**
     * Whether the description shows the line after $label empty, once, as an
     * import without that grade writes it: nothing up to the next label or
     * the end of the paragraph. Words of the seller on the next line do not
     * count as empty.
     */
    public static function hasEmptyLine( string $description, string $label ): bool {
        return 1 === preg_match_all( self::emptyLinePattern( $label ), $description );
    }

    /** Whether the description shows a "<strong>{label}:</strong>" line at all; without one there is no grade in it to keep current. */
    public static function hasLine( string $description, string $label ): bool {
        return 1 === preg_match( '~(?i:<strong>' . preg_quote( $label, '~' ) . ':</strong>)~', $description );
    }

    /** "<strong>{label}:</strong> {grade}" up to the end of its line, the grade in any spelling (group "text"). */
    private static function linePattern( string $label, string $grade ): string {
        return '~(?i:<strong>' . preg_quote( $label, '~' ) . ':</strong>)[ \t]*(?<text>' . DescriptionText::textPattern( $grade ) . ')'
            . '[ \t]*(?:(?=' . DescriptionText::LINE_BREAK . ')|' . DescriptionText::PARAGRAPH_END . ')~';
    }

    /** "<strong>{label}:</strong>" with nothing after it up to the next label or the paragraph end (group "gap": the spaces). */
    private static function emptyLinePattern( string $label ): string {
        return '~(?i:<strong>' . preg_quote( $label, '~' ) . ':</strong>)(?<gap>[ \t]*)'
            . '(?:(?=' . DescriptionText::LINE_BREAK . '(?i:<strong>))|' . DescriptionText::PARAGRAPH_END . ')~';
    }

    /**
     * The short description for the new grades, when it still reads as an
     * import wrote it for the old ones (also the old form with a dangling
     * slash, from before 0.8.0, when there was no sleeve grade); itself when
     * nothing changed; null when the seller changed or emptied it. For an
     * import without a sleeve grade whose field was filled later, pass an
     * empty $oldSleeve: then the media grade alone reads as RecordToko's.
     */
    public static function followShort( string $short, string $oldMedia, string $oldSleeve, string $newMedia, string $newSleeve ): ?string {
        if ( DescriptionText::squash( $oldMedia ) === DescriptionText::squash( $newMedia ) && DescriptionText::squash( $oldSleeve ) === DescriptionText::squash( $newSleeve ) ) {
            return $short;
        }
        if ( ! self::readsShort( $short, $oldMedia, $oldSleeve ) ) {
            return null;
        }
        $new = self::short( $newMedia, $newSleeve );
        return '' !== $new ? $new : null;
    }

    /** Whether $short is the short description an import writes for these grades (also the old form with a dangling slash). */
    public static function readsShort( string $short, string $media, string $sleeve ): bool {
        $was = array( self::short( $media, $sleeve ) );
        if ( '' === trim( $sleeve ) && '' !== trim( $media ) ) {
            $was[] = htmlspecialchars( trim( $media ) ) . ' /';
        }
        $reads = self::plain( $short );
        foreach ( $was as $text ) {
            $text = self::plain( $text );
            if ( '' !== $text && $text === $reads ) {
                return true;
            }
        }
        return false;
    }

    /** A short description as it reads: entities decoded, whitespace squashed. */
    private static function plain( string $text ): string {
        return DescriptionText::squash( str_replace( "\xc2\xa0", ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
    }
}
