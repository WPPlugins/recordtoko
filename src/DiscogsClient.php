<?php
namespace RecordToko;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages interpolate internally generated values only (integers and URLs this class constructed); display-side output is escaped by the admin layer.
class DiscogsClient {
    private const BASE = 'https://api.discogs.com';
    private const MAX_RETRY_AFTER = 300;
    private HttpTransport $transport;
    private string $token;
    private string $userAgent;
    /** @var callable */
    private $sleeper;
    private bool $mustPause = false;

    public function __construct( HttpTransport $t, string $token, string $userAgent, ?callable $sleeper = null ) {
        $this->transport = $t;
        $this->token     = $token;
        $this->userAgent = $userAgent;
        $this->sleeper   = $sleeper ?: 'sleep';
    }

    public function getRelease( int $id ): array {
        $data = json_decode( $this->get( self::BASE . '/releases/' . $id ), true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Discogs returned an unreadable response for release ' . $id );
        }
        return $data;
    }

    public function requestInventoryExport(): void {
        $this->call( 'POST', self::BASE . '/inventory/export' );
    }

    public function downloadLatestInventoryExport(): string {
        $list = json_decode( $this->get( self::BASE . '/inventory/export' ), true );
        $items = $list['items'] ?? array();
        if ( empty( $items ) || 'success' !== $items[0]['status'] ) {
            throw new \RuntimeException( 'No finished inventory export available yet.' );
        }
        return $this->get( $items[0]['download_url'] );
    }

    private function get( string $url ): string { return $this->call( 'GET', $url ); }

    private function call( string $method, string $url ): string {
        for ( $attempt = 0; $attempt <= 3; $attempt++ ) {
            if ( $this->mustPause ) {
                call_user_func( $this->sleeper, 61 );
                $this->mustPause = false;
            }
            $res = $this->transport->request( $method, $url, array(
                'Authorization' => 'Discogs token=' . $this->token,
                'User-Agent'    => $this->userAgent,
            ), null );
            $remaining = (int) ( $res['headers']['X-Discogs-Ratelimit-Remaining'] ?? 55 );
            if ( $remaining <= 2 ) { $this->mustPause = true; }
            if ( 429 === $res['status'] ) {
                $retryAfter = (int) ( $res['headers']['Retry-After'] ?? 2 );
                if ( $retryAfter > self::MAX_RETRY_AFTER ) {
                    throw new RateLimitedException( sprintf( 'Discogs asks for %d s cooldown — aborting loudly.', $retryAfter ) );
                }
                call_user_func( $this->sleeper, $retryAfter + 1 );
                continue;
            }
            if ( $res['status'] >= 500 && $attempt < 3 ) {
                call_user_func( $this->sleeper, 2 * ( $attempt + 1 ) );
                continue;
            }
            if ( $res['status'] >= 400 ) {
                throw new \RuntimeException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ) );
            }
            return $res['body'];
        }
        throw new \RuntimeException( 'Discogs API kept failing after retries: ' . $url );
    }
}
