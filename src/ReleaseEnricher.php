<?php
namespace RecordToko;

class ReleaseEnricher {
    private const TTL = 21600; // 6 uur — harde ToS-grens, nooit verhogen.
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
            'artist'      => preg_replace( '/\s*\(\d+\)$/', '', $r['artists'][0]['name'] ?? '' ),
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
        );
        $this->cache->set( $key, $data, self::TTL );
        return $data;
    }
}
