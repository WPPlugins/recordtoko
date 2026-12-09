<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thin wp_remote_request() adapter for \RecordToko\HttpTransport.
 */
class RecordToko_WP_Transport implements \RecordToko\HttpTransport {
    /** @var int seconds to wait for Discogs; a page load uses a shorter one than the background jobs (0.7.6) */
    private $timeout;

    public function __construct( int $timeout = 20 ) {
        $this->timeout = max( 1, $timeout );
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    public function request( string $method, string $url, array $headers, ?string $body ): array {
        $args = array(
            'method'  => $method,
            'headers' => $headers,
            'timeout' => $this->timeout,
        );
        if ( null !== $body ) {
            $args['body'] = $body;
        }
        $response = wp_remote_request( $url, $args );
        if ( is_wp_error( $response ) ) {
            // Mapped to 599 (not 0) so DiscogsClient's 5xx retry/backoff logic picks it up.
            return array(
                'status'  => 599,
                'headers' => array(),
                'body'    => $response->get_error_message(),
            );
        }
        return array(
            'status'  => (int) wp_remote_retrieve_response_code( $response ),
            'headers' => $this->normalize_headers( wp_remote_retrieve_headers( $response ) ),
            'body'    => (string) wp_remote_retrieve_body( $response ),
        );
    }

    /**
     * wp_remote_retrieve_headers() returns a CaseInsensitiveDictionary object
     * (or a plain array on very old WP) whose keys are lowercased at write
     * time. Normalize to a plain string map and re-surface the canonical-case
     * keys DiscogsClient reads exactly ('X-Discogs-Ratelimit-Remaining',
     * 'Retry-After'), otherwise the core rate-limit guard never engages.
     *
     * @return array<string,string>
     */
    private function normalize_headers( $headers ): array {
        if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
            $raw = $headers->getAll();
        } else {
            $raw = (array) $headers;
        }
        // Duplicate headers arrive as arrays; keep the last value.
        foreach ( $raw as $key => $value ) {
            if ( is_array( $value ) ) {
                $raw[ $key ] = (string) end( $value );
            }
        }
        $headers = array_change_key_case( $raw, CASE_LOWER );
        if ( isset( $headers['x-discogs-ratelimit-remaining'] ) ) {
            $headers['X-Discogs-Ratelimit-Remaining'] = $headers['x-discogs-ratelimit-remaining'];
        }
        if ( isset( $headers['retry-after'] ) ) {
            $headers['Retry-After'] = $headers['retry-after'];
        }
        return $headers;
    }
}
