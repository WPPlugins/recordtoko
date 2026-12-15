<?php
namespace RecordToko;

/**
 * One poll round over the Discogs orders feed.
 *
 * Reads the cursor from state, fetches every order created after it, skips
 * orders already seen (created_after is inclusive on the edge, so the last
 * order of the previous round can come back), and emits one event per order
 * item. The SyncEngine decides what to do with the events — cancelled orders
 * are passed through untouched.
 *
 * The first run (no cursor yet, 0.7.6) does not read the whole order
 * history: Discogs would return every order the account ever had, and each
 * would be booked as a fresh sale. It starts FIRST_RUN_LOOKBACK back and
 * stores that moment as the cursor before it asks, so a failed first run
 * starts from the same moment next time. Older sales are the import's and
 * the daily reconciliation's work.
 *
 * This class mutates nothing except its own poll state (cursor + seen list),
 * so it needs no practice-mode switch: bookkeeping must advance even in
 * practice mode, or the poll would re-deliver the same orders forever.
 */
class OrderPoller {
    private const SEEN_CAP = 200;
    /**
     * How far back the first run starts, in seconds: longer than the longest
     * check interval (an hour), so an update from a version that polled
     * without a cursor (an account without orders so far) does not skip an
     * order placed since its last check, and a server clock running a little
     * ahead of Discogs does not skip one either.
     */
    private const FIRST_RUN_LOOKBACK = 7200;
    /** Attempts in all for a sale that could not be applied in the shop (0.7.6). */
    private const MAX_TRIES = 3;

    private DiscogsClient $client;
    private SyncStateStore $state;
    private ChangeLogger $log;
    /** @var callable(): int */
    private $now;

    public function __construct( DiscogsClient $client, SyncStateStore $state, ChangeLogger $log, ?callable $now = null ) {
        $this->client = $client;
        $this->state  = $state;
        $this->log    = $log;
        $this->now    = $now ?? static function (): int { return time(); };
    }

    /**
     * @param callable|null $apply applies the sales of one order: it gets the
     *        events of that order (one per item, see SyncEngine::applyAll())
     *        and returns the events it could not apply. An order counts as
     *        seen, and the cursor moves past it, only once that returned
     *        (0.7.6): a request that dies halfway leaves the rest of the
     *        orders for the next check. The events it could not apply wait in
     *        the poll state and go to it again first thing at the next checks,
     *        MAX_TRIES attempts in all; then they are given up with a log line.
     *        An event returned with 'held' => true was not tried at all (0.7.7:
     *        its listing may be the remainder of a split that still waits): it
     *        waits along without an attempt counted, until the caller stops
     *        holding it. null: the events are only returned, for the caller to apply.
     * @return array<int,array{order_id:string,listing_id:int,status:string,created:string,release_id:int}>
     *         the events of the new orders, oldest first (retries not included)
     */
    public function run( ?callable $apply = null ): array {
        if ( null !== $apply ) {
            $this->retry( $apply );
        }
        $orders = $this->client->getOrders( $this->cursor() );

        $seen = json_decode( $this->state->get( 'orders_seen' ) ?? '[]', true );
        if ( ! is_array( $seen ) ) {
            $seen = array();
        }

        $events = array();
        foreach ( $orders as $order ) {
            if ( ! is_array( $order ) ) {
                continue;
            }
            $orderId = (string) ( $order['id'] ?? '' );
            if ( '' === $orderId || in_array( $orderId, $seen, true ) ) {
                continue;
            }
            $status  = (string) ( $order['status'] ?? '' );
            $created = (string) ( $order['created'] ?? '' );
            $items   = (array) ( $order['items'] ?? array() );

            $firstListingId = 0;
            $descriptions   = array();
            $orderEvents    = array();
            foreach ( $items as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $listingId = (int) ( $item['id'] ?? 0 );
                if ( 0 === $firstListingId ) {
                    $firstListingId = $listingId;
                }
                $descriptions[] = (string) ( $item['release']['description'] ?? '' );
                $orderEvents[]  = array(
                    'order_id'   => $orderId,
                    'listing_id' => $listingId,
                    'status'     => $status,
                    'created'    => $created,
                    // The release of the copy sold (0.7.7): its remainder listing is found by it.
                    'release_id' => (int) ( $item['release']['id'] ?? 0 ),
                );
            }

            $this->log->log(
                'RTK-' . $firstListingId,
                'discogs-order',
                sprintf(
                    'Order %s (%s), %d item(s): %s',
                    $orderId,
                    $status,
                    count( $descriptions ),
                    implode( ', ', array_filter( $descriptions ) )
                )
            );

            $failed = null !== $apply && array() !== $orderEvents ? (array) call_user_func( $apply, $orderEvents ) : array();
            $events = array_merge( $events, $orderEvents );

            // Applied: seen, and the cursor moves on, before the next order is touched.
            $seen[] = $orderId;
            if ( count( $seen ) > self::SEEN_CAP ) {
                $seen = array_slice( $seen, -self::SEEN_CAP );
            }
            if ( '' !== $created ) {
                $this->state->set( 'orders_cursor', $created );
            }
            $this->state->set( 'orders_seen', (string) json_encode( array_values( $seen ) ) );
            if ( array() !== $failed ) {
                $this->saveRetries( array_merge( $this->retries(), $this->triedOnce( $failed ) ) );
            }
        }

        return $events;
    }

    /**
     * Hands the sales that could not be applied before to $apply again; keeps
     * those that fail once more, until MAX_TRIES attempts.
     */
    private function retry( callable $apply ): void {
        $queue = $this->retries();
        if ( array() === $queue ) {
            return;
        }
        $failed = (array) call_user_func( $apply, $queue );
        $this->saveRetries( $this->triedOnce( $failed ) );
    }

    /**
     * Counts one more attempt on each failed event; an event that has had
     * MAX_TRIES is given up with a log line instead of kept. An event that
     * was held back (0.7.7) had no attempt: kept as it is.
     *
     * @return array<int,array> the events to try again
     */
    private function triedOnce( array $failed ): array {
        $keep = array();
        foreach ( $failed as $event ) {
            if ( ! is_array( $event ) ) {
                continue;
            }
            if ( ! empty( $event['held'] ) ) {
                unset( $event['held'] ); // asked anew with the next check
                $keep[] = $event;
                continue;
            }
            $event['tries'] = (int) ( $event['tries'] ?? 0 ) + 1;
            if ( $event['tries'] < self::MAX_TRIES ) {
                $keep[] = $event;
                continue;
            }
            $this->log->log( 'RTK-' . (int) ( $event['listing_id'] ?? 0 ), 'sync-error', sprintf(
                'Discogs order %s: the sale could not be applied in the shop after %d tries — check the stock of this record by hand; the daily reconciliation follows the listing',
                (string) ( $event['order_id'] ?? '' ),
                $event['tries']
            ) );
        }
        return $keep;
    }

    /** @return array<int,array> the sales waiting to be applied again, with their attempts so far ('tries') */
    private function retries(): array {
        $queue = json_decode( (string) $this->state->get( 'orders_retry' ), true );
        return is_array( $queue ) ? array_values( array_filter( $queue, 'is_array' ) ) : array();
    }

    private function saveRetries( array $queue ): void {
        if ( array() === $queue && array() === $this->retries() ) {
            return; // nothing waited, nothing waits: no write
        }
        $this->state->set( 'orders_retry', (string) json_encode( array_slice( array_values( $queue ), -self::SEEN_CAP ) ) );
    }

    /** The stored cursor; on the first run the moment it starts from, stored and logged. */
    private function cursor(): string {
        $cursor = (string) $this->state->get( 'orders_cursor' );
        if ( '' !== $cursor ) {
            return $cursor;
        }
        $start  = (int) call_user_func( $this->now ) - self::FIRST_RUN_LOOKBACK;
        $cursor = gmdate( 'c', $start );
        $this->state->set( 'orders_cursor', $cursor );
        $this->log->log( '-', 'discogs-order', sprintf(
            'First order check: Discogs orders placed since %s UTC are followed from now on; older orders are covered by the import and the daily reconciliation',
            gmdate( 'Y-m-d H:i', $start )
        ) );
        return $cursor;
    }
}
