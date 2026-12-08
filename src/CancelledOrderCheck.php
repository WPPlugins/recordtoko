<?php
namespace RecordToko;

/**
 * The quick way back for a record whose Discogs order was cancelled (0.7.5).
 *
 * The order poll follows new orders by their creation date, so a later
 * cancellation of an order it already handled never reaches it: until 0.7.5
 * only the daily reconciliation brought such a record back. This check runs
 * with every order poll and asks Discogs for the last few cancelled orders
 * (one GET). For a cancellation it has not seen before, it reads each
 * listing of the order; one that is For Sale again goes through
 * ReconcileRunner::readOne(), which restores the shop stock or links a sold
 * listing back to its record. A listing that stays sold is left alone.
 *
 * The first run after the update only takes notice: older cancellations are
 * the daily reconciliation's work. So are cancellations that fall outside
 * the page, and listings that cannot be read.
 *
 * Like the OrderPoller it changes nothing but its own state (cancels_since:
 * the last cancellation handled, as a timestamp; cancels_seen: the order ids
 * handled) and leaves practice mode to readOne(). Nothing is written to
 * Discogs.
 */
class CancelledOrderCheck {
    const PER_PAGE = 10;

    private const SEEN_CAP = 200;

    private DiscogsClient $client;
    private SyncStateStore $state;
    private ChangeLogger $log;
    private ReconcileRunner $reconciler;
    /** @var callable(): int */
    private $now;

    public function __construct( DiscogsClient $client, SyncStateStore $state, ChangeLogger $log, ReconcileRunner $reconciler, ?callable $now = null ) {
        $this->client     = $client;
        $this->state      = $state;
        $this->log        = $log;
        $this->reconciler = $reconciler;
        $this->now        = $now ?? static function (): int { return time(); };
    }

    /**
     * @return int listings read again because their order was cancelled
     * @throws RateLimitedException Discogs asks to wait: the order is tried again next poll.
     */
    public function run(): int {
        $orders = array();
        foreach ( $this->client->getCancelledOrders( self::PER_PAGE ) as $order ) {
            $id = (string) ( $order['id'] ?? '' );
            if ( '' === $id ) {
                continue;
            }
            $at       = strtotime( (string) ( $order['last_activity'] ?? '' ) );
            $orders[] = array( 'id' => $id, 'at' => false === $at ? 0 : (int) $at, 'items' => (array) ( $order['items'] ?? array() ) );
        }

        $since = $this->state->get( 'cancels_since' );
        if ( null === $since || '' === $since ) {
            // First run: what is there now is the daily reconciliation's work.
            $latest = (int) call_user_func( $this->now );
            if ( array() !== $orders ) {
                $latest = max( array_column( $orders, 'at' ) );
            }
            $this->save( (string) $latest, array_column( $orders, 'id' ) );
            return 0;
        }
        $since = (int) $since;
        $seen  = json_decode( (string) $this->state->get( 'cancels_seen' ), true );
        $seen  = is_array( $seen ) ? array_values( array_map( 'strval', $seen ) ) : array();

        usort( $orders, static function ( array $a, array $b ): int { return $a['at'] <=> $b['at']; } );
        $read = 0;
        foreach ( $orders as $order ) {
            if ( in_array( $order['id'], $seen, true ) || $order['at'] < $since ) {
                continue;
            }
            $read += $this->handle( $order ); // a rate limit leaves this order unseen
            $seen[] = $order['id'];
            $since  = max( $since, $order['at'] );
            $this->save( (string) $since, $seen );
        }
        return $read;
    }

    /** Reads every listing of one cancelled order once; returns how many were for sale again. */
    private function handle( array $order ): int {
        $read = 0;
        $done = array();
        foreach ( $order['items'] as $item ) {
            $listingId = is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : 0;
            if ( $listingId <= 0 || isset( $done[ $listingId ] ) ) {
                continue;
            }
            $done[ $listingId ] = true;
            $sku                = 'RTK-' . $listingId;
            try {
                $listing = $this->client->getListing( $listingId );
            } catch ( NotFoundException $e ) {
                continue; // gone from Discogs: nothing comes back
            } catch ( RateLimitedException $e ) {
                throw $e;
            } catch ( \Throwable $e ) {
                $this->log->log( $sku, 'sync-error', sprintf(
                    'Cancelled Discogs order %s: listing %d could not be read (%s) — the daily reconciliation checks it',
                    $order['id'], $listingId, $e->getMessage()
                ) );
                continue;
            }
            if ( 'For Sale' !== (string) ( $listing['status'] ?? '' ) ) {
                continue; // still sold (a cancellation does not always relist)
            }
            $this->log->log( $sku, 'discogs-order-cancelled', sprintf(
                'Discogs order %s was cancelled and listing %d is for sale again — record checked right away',
                $order['id'], $listingId
            ) );
            $this->reconciler->readOne( $listingId, $listing );
            $read++;
        }
        return $read;
    }

    private function save( string $since, array $seen ): void {
        $this->state->set( 'cancels_since', $since );
        $this->state->set( 'cancels_seen', (string) json_encode( array_slice( array_values( $seen ), -self::SEEN_CAP ) ) );
    }
}
