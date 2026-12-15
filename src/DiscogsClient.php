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
    private string $accountPause = '';
    /** How many listings Discogs has when the last inventory read stopped at the page cap; 0 = read in full. */
    private int $inventoryCapped = 0;
    /** Pages collectPages() reads at most (100 per page): a guard against a runaway loop. */
    private const MAX_PAGES = 100;
    /** Requests Discogs still allowed this minute after the last once() read; null when it did not say (0.7.7). */
    private ?int $remaining = null;

    public function __construct( HttpTransport $t, string $token, string $userAgent, ?callable $sleeper = null ) {
        $this->transport = $t;
        $this->token     = $token;
        $this->userAgent = $userAgent;
        $this->sleeper   = $sleeper ?: 'sleep';
    }

    /**
     * From now on, every call that touches a seller's account (orders,
     * listings, inventory, export, price suggestions, every write) throws a
     * RuntimeException with $reason without being sent; the identity and the
     * public database (releases, search) still answer. For a token of another
     * Discogs account that the seller has not confirmed yet (0.7.6).
     */
    public function pauseAccountCalls( string $reason ): void {
        $this->accountPause = $reason;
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

    /**
     * Downloads the newest inventory export (0.7.6: by creation time, else by
     * id, whatever order Discogs lists them in). While the newest one is still
     * being prepared, an older finished one is never used instead: it would
     * create records that sold on Discogs since.
     */
    public function downloadLatestInventoryExport(): string {
        $list   = json_decode( $this->get( self::BASE . '/inventory/export' ), true );
        $newest = null;
        foreach ( (array) ( $list['items'] ?? array() ) as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            if ( null === $newest || self::exportKey( $item ) > self::exportKey( $newest ) ) {
                $newest = $item;
            }
        }
        if ( null === $newest || 'success' !== ( $newest['status'] ?? '' ) || '' === (string) ( $newest['download_url'] ?? '' ) ) {
            throw new \RuntimeException( 'No finished inventory export available yet.' );
        }
        return $this->get( (string) $newest['download_url'] );
    }

    /** Sort key of an export list item: creation time (ISO 8601 sorts as text), then id. */
    private static function exportKey( array $item ): string {
        return sprintf( '%s|%020d', (string) ( $item['created_ts'] ?? '' ), max( 0, (int) ( $item['id'] ?? 0 ) ) );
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

    /**
     * Creates a marketplace listing; returns the new listing id. Never sent
     * twice: after a 5xx or a timeout Discogs may have made the listing
     * anyway, so that ends in an UnconfirmedWriteException (a 429 is retried:
     * Discogs did not process that request).
     */
    public function createListing( array $fields ): int {
        $body = $this->call( 'POST', self::BASE . '/marketplace/listings', (string) json_encode( $fields ), false );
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

    /**
     * Checks this client's token with one identity request (Settings tab, on
     * save): no retries and no waiting, so a slow Discogs never holds up the
     * page. AuthException (code = HTTP status) when Discogs refuses the
     * token; any other failure is a RuntimeException that says what happened.
     *
     * @return array the identity, with 'username'
     */
    public function checkToken(): array {
        $url = self::BASE . '/oauth/identity';
        $res = $this->transport->request( 'GET', $url, $this->headers( null ), null );
        if ( 401 === $res['status'] || 403 === $res['status'] ) {
            throw new AuthException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ), $res['status'] );
        }
        if ( 599 === $res['status'] ) {
            throw new \RuntimeException( 'No answer from Discogs: ' . $res['body'] ); // the transport's own error message
        }
        if ( $res['status'] >= 400 ) {
            throw new \RuntimeException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ) );
        }
        $data = json_decode( $res['body'], true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Discogs returned an unreadable response for identity' );
        }
        return $data;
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
        $capped = 0;
        $items  = $this->collectPages(
            self::BASE . '/users/' . rawurlencode( $username ) . '/inventory',
            array( 'status' => 'All', 'per_page' => '100' ),
            'listings',
            $capped
        );
        $this->inventoryCapped = $capped;
        return $items;
    }

    /**
     * After getUserInventory(): how many listings Discogs has (every status,
     * sold ones included) when the read stopped at MAX_PAGES pages, so the
     * inventory it returned is not complete (0.7.6); 0 when it was read in full.
     */
    public function inventoryCapped(): int {
        return $this->inventoryCapped;
    }

    /**
     * One page of the user's complete inventory (every status, 100 a page,
     * the order getUserInventory() reads them in). The daily reconciliation
     * reads it page by page (0.7.6), so a big shop never holds every listing
     * in memory at once.
     *
     * @return array{listings:array<int,array>,pages:int,items:int} raw listing objects, the page count and the number of listings
     */
    public function getUserInventoryPage( string $username, int $page ): array {
        $data = $this->getJson(
            self::BASE . '/users/' . rawurlencode( $username ) . '/inventory?' . http_build_query( array(
                'status'   => 'All',
                'per_page' => '100',
                'page'     => (string) max( 1, $page ),
            ) ),
            'listings'
        );
        return array(
            'listings' => array_values( (array) ( $data['listings'] ?? array() ) ),
            'pages'    => max( 1, (int) ( $data['pagination']['pages'] ?? 1 ) ),
            'items'    => max( 0, (int) ( $data['pagination']['items'] ?? 0 ) ),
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

    /**
     * One page of the user's listings of every status, most recently listed
     * first (0.7.7): where the listing Discogs makes for the copies left of a
     * listing that sold shows up, also once it sold in its turn.
     *
     * @return array{listings:array<int,array>,pages:int} raw listing objects, and the page count
     */
    public function getNewestListings( string $username, int $page = 1 ): array {
        $data = $this->getJson(
            self::BASE . '/users/' . rawurlencode( $username ) . '/inventory?' . http_build_query( array(
                'status'     => 'All',
                'sort'       => 'listed',
                'sort_order' => 'desc',
                'per_page'   => '100',
                'page'       => (string) max( 1, $page ),
            ) ),
            'newest listings'
        );
        return array(
            'listings' => array_values( (array) ( $data['listings'] ?? array() ) ),
            'pages'    => max( 1, (int) ( $data['pagination']['pages'] ?? 1 ) ),
        );
    }

    /**
     * Pages through a paginated endpoint; hard cap (MAX_PAGES) guards against a runaway loop.
     *
     * @param int $capped set to how many items the endpoint says it has when the cap left
     *                    pages unread (from its item count, else its page count); 0 otherwise
     */
    private function collectPages( string $baseUrl, array $query, string $itemsKey, int &$capped = 0 ): array {
        $items  = array();
        $capped = 0;
        for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
            $query['page'] = (string) $page;
            $data          = $this->getJson( $baseUrl . '?' . http_build_query( $query ), $itemsKey );
            foreach ( (array) ( $data[ $itemsKey ] ?? array() ) as $item ) {
                $items[] = $item;
            }
            $pages = (int) ( $data['pagination']['pages'] ?? 1 );
            if ( $page >= $pages ) {
                break;
            }
            if ( self::MAX_PAGES === $page ) {
                $reported = (int) ( $data['pagination']['items'] ?? 0 );
                $capped   = $reported > 0 ? $reported : $pages * max( 1, (int) ( $query['per_page'] ?? 50 ) );
            }
        }
        return $items;
    }

    /**
     * One listing, asked for once (0.7.7, the scan app's check): no retries,
     * no waiting, so a slow or busy Discogs never holds up a sale.
     * NotFoundException when the listing is gone, AuthException when the
     * token is refused, RateLimitedException when Discogs is too busy; any
     * other failure is a RuntimeException whose code is the HTTP status (599
     * = no answer).
     */
    public function getListingOnce( int $listingId ): array {
        return $this->once( self::BASE . '/marketplace/listings/' . $listingId, 'listing ' . $listingId );
    }

    /**
     * The newest orders, newest first, asked for once (0.7.7): one page, and
     * the same exceptions as getListingOnce().
     *
     * @return array<int,array> raw order objects
     */
    public function getRecentOrdersOnce( int $perPage ): array {
        $data = $this->once(
            self::BASE . '/marketplace/orders?' . http_build_query( array(
                'sort'       => 'created',
                'sort_order' => 'desc',
                'per_page'   => (string) max( 1, min( 100, $perPage ) ),
                'page'       => '1',
            ) ),
            'recent orders'
        );
        return array_values( array_filter( (array) ( $data['orders'] ?? array() ), 'is_array' ) );
    }

    /** How many requests Discogs still allowed this minute after the last once-read; null when it did not say. */
    public function lastRemaining(): ?int {
        return $this->remaining;
    }

    /**
     * One GET, sent exactly once and never waited for: not for a 429, a 5xx
     * or a timeout, nor for the minute an earlier call asked for.
     */
    private function once( string $url, string $what ): array {
        if ( '' !== $this->accountPause ) {
            throw new \RuntimeException( $this->accountPause );
        }
        $res             = $this->transport->request( 'GET', $url, $this->headers( null ), null );
        $status          = (int) $res['status'];
        $this->remaining = isset( $res['headers']['X-Discogs-Ratelimit-Remaining'] ) ? (int) $res['headers']['X-Discogs-Ratelimit-Remaining'] : null;
        if ( 404 === $status ) {
            throw new NotFoundException( sprintf( 'Discogs API error HTTP 404 on %s', $url ) );
        }
        if ( 401 === $status || 403 === $status ) {
            throw new AuthException( sprintf( 'Discogs API error HTTP %d on %s', $status, $url ), $status );
        }
        if ( 429 === $status ) {
            throw new RateLimitedException( sprintf( 'Discogs API error HTTP 429 on %s', $url ) );
        }
        if ( 599 === $status ) {
            throw new \RuntimeException( 'No answer from Discogs: ' . $res['body'], 599 ); // the transport's own error message
        }
        if ( $status >= 400 ) {
            throw new \RuntimeException( sprintf( 'Discogs API error HTTP %d on %s', $status, $url ), $status );
        }
        $data = json_decode( (string) $res['body'], true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Discogs returned an unreadable response for ' . $what );
        }
        return $data;
    }

    private function get( string $url ): string { return $this->call( 'GET', $url ); }

    private function getJson( string $url, string $what ): array {
        $data = json_decode( $this->get( $url ), true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Discogs returned an unreadable response for ' . $what );
        }
        return $data;
    }

    /** A read that touches no seller's account: the identity, releases, the database search. */
    private function isPublic( string $method, string $url ): bool {
        if ( 'GET' !== $method ) {
            return false;
        }
        foreach ( array( '/oauth/identity', '/releases/', '/database/search?' ) as $path ) {
            if ( 0 === strpos( $url, self::BASE . $path ) ) {
                return true;
            }
        }
        return false;
    }

    private function headers( ?string $body ): array {
        $headers = array(
            'Authorization' => 'Discogs token=' . $this->token,
            'User-Agent'    => $this->userAgent,
        );
        if ( null !== $body ) {
            $headers['Content-Type'] = 'application/json';
        }
        return $headers;
    }

    /**
     * @param bool $repeatable false for a request that must not be sent twice:
     *        a 5xx or a timeout (599) then throws UnconfirmedWriteException
     */
    private function call( string $method, string $url, ?string $body = null, bool $repeatable = true ): string {
        if ( '' !== $this->accountPause && ! $this->isPublic( $method, $url ) ) {
            throw new \RuntimeException( $this->accountPause );
        }
        for ( $attempt = 0; $attempt <= 3; $attempt++ ) {
            if ( $this->mustPause ) {
                call_user_func( $this->sleeper, 61 );
                $this->mustPause = false;
            }
            $res = $this->transport->request( $method, $url, $this->headers( $body ), $body );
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
            if ( $res['status'] >= 500 && ! $repeatable ) {
                throw new UnconfirmedWriteException( sprintf( 'Discogs gave no clear answer (HTTP %d) on %s', $res['status'], $url ) );
            }
            if ( $res['status'] >= 500 && $attempt < 3 ) {
                call_user_func( $this->sleeper, 2 * ( $attempt + 1 ) );
                continue;
            }
            if ( 404 === $res['status'] ) {
                throw new NotFoundException( sprintf( 'Discogs API error HTTP 404 on %s', $url ) );
            }
            if ( 401 === $res['status'] || 403 === $res['status'] ) {
                throw new AuthException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ), $res['status'] );
            }
            if ( $res['status'] >= 400 ) {
                throw new \RuntimeException( sprintf( 'Discogs API error HTTP %d on %s', $res['status'], $url ) );
            }
            return $res['body'];
        }
        // Only a 429 on the last attempt gets here (a last 5xx throws above): Discogs
        // keeps asking to slow down, so every batch loop must stop, not move on.
        throw new RateLimitedException( 'Discogs kept answering HTTP 429 (too many requests) on ' . $url . ' — stopped, try again in a few minutes.' );
    }
}
