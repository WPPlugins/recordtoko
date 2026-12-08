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

    /**
     * All orders created after the cursor, oldest first, all pages merged.
     *
     * @return array<int,array> raw order objects from the API
     */
    public function getOrders( ?string $createdAfter ): array {
        $query = array( 'sort' => 'created', 'sort_order' => 'asc', 'per_page' => '100' );
        if ( null !== $createdAfter && '' !== $createdAfter ) {
            $query['created_after'] = $createdAfter;
        }
        return $this->collectPages( self::BASE . '/marketplace/orders', $query, 'orders' );
    }

    /**
     * The most recently cancelled orders, every kind of cancellation, newest
     * activity first: one page of $perPage (0.7.5, CancelledOrderCheck).
     * last_activity is the moment of cancelling.
     *
     * @return array<int,array> raw order objects from the API
     */
    public function getCancelledOrders( int $perPage ): array {
        $query = array( 'status' => 'Cancelled', 'sort' => 'last_activity', 'sort_order' => 'desc', 'per_page' => (string) $perPage );
        $data  = $this->getJson( self::BASE . '/marketplace/orders?' . http_build_query( $query ), 'cancelled orders' );
        return array_values( array_filter( (array) ( $data['orders'] ?? array() ), 'is_array' ) );
    }

    /** Creates a marketplace listing; returns the new listing id. */
    public function createListing( array $fields ): int {
        $body = $this->call( 'POST', self::BASE . '/marketplace/listings', (string) json_encode( $fields ) );
        $data = json_decode( $body, true );
        $id   = (int) ( $data['listing_id'] ?? 0 );
        if ( $id <= 0 ) {
            throw new \RuntimeException( 'Discogs did not return a listing id for the new listing.' );
        }
        return $id;
    }

    /** Per-condition price suggestions for a release (requires seller auth). */
    public function getPriceSuggestions( int $releaseId ): array {
        return $this->getJson( self::BASE . '/marketplace/price_suggestions/' . $releaseId, 'price suggestions ' . $releaseId );
    }

    /**
     * Release search for the listing flow; first page only, small on purpose.
     *
     * @return array<int,array> raw result objects
     */
    public function searchReleases( string $query ): array {
        $data = $this->getJson(
            self::BASE . '/database/search?' . http_build_query( array( 'q' => $query, 'type' => 'release', 'per_page' => '8', 'page' => '1' ) ),
            'release search'
        );
        return (array) ( $data['results'] ?? array() );
    }

    /**
     * The newest orders only — one page, newest first (dashboard use).
     *
     * @return array<int,array> raw order objects
     */
    public function getRecentOrders( int $perPage ): array {
        $data = $this->getJson(
            self::BASE . '/marketplace/orders?' . http_build_query( array(
                'sort'       => 'created',
                'sort_order' => 'desc',
                'per_page'   => (string) max( 1, min( 100, $perPage ) ),
                'page'       => '1',
            ) ),
            'recent orders'
        );
        return (array) ( $data['orders'] ?? array() );
    }

    public function getIdentity(): array {
        return $this->getJson( self::BASE . '/oauth/identity', 'identity' );
    }

    public function getListing( int $listingId ): array {
        return $this->getJson( self::BASE . '/marketplace/listings/' . $listingId, 'listing ' . $listingId );
    }

    public function editListing( int $listingId, array $fields ): void {
        $this->call( 'POST', self::BASE . '/marketplace/listings/' . $listingId, (string) json_encode( $fields ) );
    }

    public function deleteListing( int $listingId ): void {
        $this->call( 'DELETE', self::BASE . '/marketplace/listings/' . $listingId );
    }

    /**
     * The user's complete inventory (every status), all pages merged.
     *
     * @return array<int,array> raw listing objects from the API
     */
    public function getUserInventory( string $username ): array {
        return $this->collectPages(
            self::BASE . '/users/' . rawurlencode( $username ) . '/inventory',
            array( 'status' => 'All', 'per_page' => '100' ),
            'listings'
        );
    }

    /**
     * One page of the user's For Sale listings, most recently listed first —
     * the cheap way to see whether anything new was put up for sale.
     *
     * @return array{listings:array<int,array>,pages:int} raw listing objects, and the page count
     */
    public function getNewestForSale( string $username, int $page = 1, int $perPage = 100 ): array {
        $data = $this->getJson(
            self::BASE . '/users/' . rawurlencode( $username ) . '/inventory?' . http_build_query( array(
                'status'     => 'For Sale',
                'sort'       => 'listed',
                'sort_order' => 'desc',
                'per_page'   => (string) max( 1, min( 100, $perPage ) ),
                'page'       => (string) max( 1, $page ),
            ) ),
            'newest listings'
        );
        return array(
            'listings' => array_values( (array) ( $data['listings'] ?? array() ) ),
            'pages'    => max( 1, (int) ( $data['pagination']['pages'] ?? 1 ) ),
        );
    }

    /** Pages through a paginated endpoint; hard cap guards against a runaway loop. */
    private function collectPages( string $baseUrl, array $query, string $itemsKey ): array {
        $items = array();
        for ( $page = 1; $page <= 100; $page++ ) {
            $query['page'] = (string) $page;
            $data          = $this->getJson( $baseUrl . '?' . http_build_query( $query ), $itemsKey );
            foreach ( (array) ( $data[ $itemsKey ] ?? array() ) as $item ) {
                $items[] = $item;
            }
            $pages = (int) ( $data['pagination']['pages'] ?? 1 );
            if ( $page >= $pages ) {
                break;
            }
        }
        return $items;
    }

    private function get( string $url ): string { return $this->call( 'GET', $url ); }

    private function getJson( string $url, string $what ): array {
        $data = json_decode( $this->get( $url ), true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Discogs returned an unreadable response for ' . $what );
        }
        return $data;
    }

    private function call( string $method, string $url, ?string $body = null ): string {
        for ( $attempt = 0; $attempt <= 3; $attempt++ ) {
            if ( $this->mustPause ) {
                call_user_func( $this->sleeper, 61 );
                $this->mustPause = false;
            }
            $headers = array(
                'Authorization' => 'Discogs token=' . $this->token,
                'User-Agent'    => $this->userAgent,
            );
            if ( null !== $body ) {
                $headers['Content-Type'] = 'application/json';
            }
            $res = $this->transport->request( $method, $url, $headers, $body );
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
            if ( 404 === $res['status'] ) {
                throw new NotFoundException( sprintf( 'Discogs API error HTTP 404 on %s', $url ) );
            }
            if ( $res['status'] >= 400 ) {
                throw new \RuntimeException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ) );
            }
            return $res['body'];
        }
        throw new \RuntimeException( 'Discogs API kept failing after retries: ' . $url );
    }
}
