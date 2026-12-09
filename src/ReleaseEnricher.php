<?php
namespace RecordToko;

class ReleaseEnricher {
    private const TTL = 21600; // 6 uur — harde ToS-grens, nooit verhogen.

    /**
     * Anchored on the end of the host so lookalikes (e.g. a query param or
     * subdomain trick like "youtube.com.attacker.tld") never match — only an
     * exact "youtube.com"/"youtu.be" host or subdomain thereof does. Shared
     * by isYoutubeHost() and parseYoutubeId() so both layers of the plugin
     * (this pure-PHP core and the WordPress-side video tab, via the latter
     * method) apply identical, strict host validation.
     */
    private const HOST_PATTERN = '/(^|\.)(youtube\.com|youtu\.be)$/i';
    private DiscogsClient $client;
    private CacheStore $cache;

    public function __construct( DiscogsClient $client, CacheStore $cache ) {
        $this->client = $client;
        $this->cache  = $cache;
    }

    public function enrich( int $releaseId ): array {
        $key = 'recordtoko_release_' . $releaseId;
        $hit = $this->cache->get( $key );
        if ( null !== $hit ) { return $hit; }
        $r = $this->client->getRelease( $releaseId );
        $primary = null;
        foreach ( (array) ( $r['images'] ?? array() ) as $img ) {
            if ( 'primary' === ( $img['type'] ?? '' ) ) { $primary = $img['resource_url']; break; }
            $primary = $primary ?? ( $img['resource_url'] ?? null );
        }
        $format = '';
        if ( ! empty( $r['formats'][0] ) ) {
            $f = $r['formats'][0];
            $format = trim( $f['name'] . ' ' . implode( ' ', $f['descriptions'] ?? array() ) );
        }
        $data = array(
            'title'       => $r['title'] ?? '',
            'artist'      => self::artistCredit( (array) ( $r['artists'] ?? array() ) ),
            'year'        => $r['year'] ?? null,
            'label'       => $r['labels'][0]['name'] ?? '',
            'catno'       => $r['labels'][0]['catno'] ?? '',
            'format'      => $format,
            'genres'      => (array) ( $r['genres'] ?? array() ),
            'styles'      => (array) ( $r['styles'] ?? array() ),
            'tracklist'   => array_map(
                static fn( $t ) => array( 'position' => $t['position'] ?? '', 'title' => $t['title'] ?? '', 'duration' => $t['duration'] ?? '' ),
                (array) ( $r['tracklist'] ?? array() )
            ),
            'image_url'   => $primary,
            'discogs_url' => $r['uri'] ?? ( 'https://www.discogs.com/release/' . $releaseId ),
            'videos'      => $this->mapVideos( (array) ( $r['videos'] ?? array() ) ),
        );
        $this->cache->set( $key, $data, self::TTL );
        return $data;
    }

    /**
     * Every credited artist, joined the way Discogs shows them (0.7.6): "A & B",
     * "A / B", "A Feat. B", "A, B & C". The "(2)" Discogs adds to tell namesakes
     * apart is dropped from each name. Two artists without a join value get a
     * comma, so none is lost.
     *
     * @param array $artists raw `artists` entries from the Discogs release JSON.
     */
    private static function artistCredit( array $artists ): string {
        $names = array();
        foreach ( $artists as $a ) {
            $name = is_array( $a ) ? trim( (string) preg_replace( '/\s*\(\d+\)$/', '', (string) ( $a['name'] ?? '' ) ) ) : '';
            if ( '' !== $name ) {
                $names[] = array( $name, is_array( $a ) ? trim( (string) ( $a['join'] ?? '' ) ) : '' );
            }
        }
        $out  = '';
        $last = count( $names ) - 1;
        foreach ( $names as $i => $pair ) {
            $out .= $pair[0];
            if ( $i < $last ) {
                $out .= ( '' === $pair[1] || ',' === $pair[1] ) ? ', ' : ' ' . $pair[1] . ' ';
            }
        }
        return $out;
    }

    /**
     * Keeps only uri + title, and only for youtube.com/youtu.be links — the
     * front-end video tab only knows how to embed YouTube IDs.
     *
     * @param array $videos raw `videos` entries from the Discogs release JSON.
     * @return array<int,array{uri:string,title:string}>
     */
    private function mapVideos( array $videos ): array {
        $out = array();
        foreach ( $videos as $v ) {
            if ( ! is_array( $v ) ) {
                continue;
            }
            $uri = (string) ( $v['uri'] ?? '' );
            if ( '' === $uri || ! self::isYoutubeHost( $uri ) ) {
                continue;
            }
            $out[] = array( 'uri' => $uri, 'title' => (string) ( $v['title'] ?? '' ) );
        }
        return $out;
    }

    /**
     * True only for youtube.com / youtu.be links — everything else (Vimeo,
     * SoundCloud, etc.) is dropped, since the front-end tab only knows how
     * to embed YouTube video IDs.
     */
    private static function isYoutubeHost( string $uri ): bool {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- src/ has no WordPress runtime; PHP core parse_url() is the only option here.
        $host = parse_url( $uri, PHP_URL_HOST );
        return is_string( $host ) && (bool) preg_match( self::HOST_PATTERN, $host );
    }

    /**
     * Parses a YouTube video ID out of either the `watch?v=` or the
     * `youtu.be/` link form. Returns '' if the URI isn't recognisable as
     * either (e.g. a playlist link with no single video ID, or a host that
     * isn't youtube.com/youtu.be at all).
     *
     * Shared with the WordPress-side video tab (includes/class-video-tab.php)
     * so both layers apply the exact same anchored-host validation instead of
     * each maintaining their own — a loose substring check here would let
     * lookalike hosts (e.g. "evil-youtube.com.attacker.tld") slip through.
     */
    public static function parseYoutubeId( string $uri ): string {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- src/ has no WordPress runtime; PHP core parse_url() is the only option here.
        $parts = parse_url( $uri );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return '';
        }
        $host = strtolower( $parts['host'] );
        if ( ! preg_match( self::HOST_PATTERN, $host, $m ) ) {
            return '';
        }

        if ( 'youtu.be' === $m[2] ) {
            return trim( (string) ( $parts['path'] ?? '' ), '/' );
        }

        parse_str( (string) ( $parts['query'] ?? '' ), $query );
        return isset( $query['v'] ) ? (string) $query['v'] : '';
    }
}
