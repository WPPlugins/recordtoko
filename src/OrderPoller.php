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
 * This class mutates nothing except its own poll state (cursor + seen list),
 * so it needs no practice-mode switch: bookkeeping must advance even in
 * practice mode, or the poll would re-deliver the same orders forever.
 */
class OrderPoller {
    private const SEEN_CAP = 200;

    private DiscogsClient $client;
    private SyncStateStore $state;
    private ChangeLogger $log;

    public function __construct( DiscogsClient $client, SyncStateStore $state, ChangeLogger $log ) {
        $this->client = $client;
        $this->state  = $state;
        $this->log    = $log;
    }

    /**
     * @return array<int,array{order_id:string,listing_id:int,status:string,created:string}>
     */
    public function run(): array {
        $orders = $this->client->getOrders( $this->state->get( 'orders_cursor' ) );

        $seen = json_decode( $this->state->get( 'orders_seen' ) ?? '[]', true );
        if ( ! is_array( $seen ) ) {
            $seen = array();
        }

        $events       = array();
        $lastCreated  = '';
        $processedAny = false;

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
            foreach ( $items as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $listingId = (int) ( $item['id'] ?? 0 );
                if ( 0 === $firstListingId ) {
                    $firstListingId = $listingId;
                }
                $descriptions[] = (string) ( $item['release']['description'] ?? '' );
                $events[]       = array(
                    'order_id'   => $orderId,
                    'listing_id' => $listingId,
                    'status'     => $status,
                    'created'    => $created,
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

            $seen[]       = $orderId;
            $lastCreated  = $created;
            $processedAny = true;
        }

        if ( $processedAny ) {
            if ( '' !== $lastCreated ) {
                $this->state->set( 'orders_cursor', $lastCreated );
            }
            if ( count( $seen ) > self::SEEN_CAP ) {
                $seen = array_slice( $seen, -self::SEEN_CAP );
            }
            $this->state->set( 'orders_seen', (string) json_encode( array_values( $seen ) ) );
        }

        return $events;
    }
}
