<?php
namespace RecordToko;

/**
 * Listing notes ('comments') as the seller typed them. The Discogs API returns
 * the notes HTML-escaped as Discogs stored them ('A: VG -> VG+' comes back as
 * 'A: VG -&gt; VG+', "it's" often as 'it&#39;s'), while Discogs' own export
 * shows the typed text. Location and the seller's own reference come back
 * as typed and need no decoding.
 */
class NotesText {
    /** Decodes the escaping exactly once, so text the seller typed literally (e.g. '&gt;') survives. */
    public static function typed( string $notes ): string {
        return html_entity_decode( $notes, ENT_QUOTES | ENT_HTML401, 'UTF-8' );
    }
}
