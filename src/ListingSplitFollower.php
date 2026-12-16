<?php
namespace RecordToko;

/**
 * Follows a record when Discogs splits its listing at a sale (0.7.7).
 *
 * When a copy of a listing with more copies sells, Discogs marks that
 * listing Sold and moves the copies left to a NEW listing: a new id, posted
 * at the moment of the order, with the same release, condition, sleeve,
 * location, notes and price. Seen on 08-12-2026 and 09-12-2026. Before
 * 0.7.7 the order check lowered the record's stock, the automatic import
 * then added the new listing as a second product with the same copies (the
 * shop offered them twice), and the daily reconciliation only set the first
 * record to 0 at night. A shop sale of the first record meanwhile tried to
 * lower a Sold listing, so Discogs kept that copy for sale.
 *
 * This class makes the record follow the new listing instead: right after
 * the sales of an order are applied (afterOrder()), for each listing whose
 * record still holds copies or shop sales open on Discogs, and by its own
 * count expects copies left on that listing (0.7.8), it reads the listing.
 * Sold there: it looks for the remainder among the newest listings (every
 * status, newest first: a remainder that sold in its turn still counts) —
 * the same release, condition, sleeve and location, posted from shortly
 * before the order to shortly after it (0.7.8), unknown to the shop; the
 * one posted closest to the order wins. The store then moves the record's link to it (ListingSplitStore):
 * same SKU, same stock and counters. Still For Sale: Discogs lowered the
 * quantity of the listing itself, nothing to follow.
 *
 * A sale that could not be settled (Discogs not answering, the remainder
 * not there yet) waits in the poll state and is looked at again before the
 * next orders are applied (retry()); while it waits, the quick import leaves
 * new listings of its release alone (heldReleases()), so the remainder does
 * not become a second product. Given up after CHECKS reads without a
 * remainder, or after MAX_AGE; the daily reconciliation looks once more
 * before it archives the link of a Sold listing (beforeDetach()).
 *
 * Nothing here ever throws into the order check: an order whose sales are
 * applied must count as seen. Only reads Discogs; practice mode for the
 * shop only logs what would happen.
 */
final class ListingSplitFollower {
    /** Poll-state key of the sales waiting for their remainder. */
    private const KEY = 'splits_waiting';
    /**
     * Seconds a remainder may be posted before the order's own time (0.7.8: was
     * MARGIN). Discogs posts it in the second of the order.
     */
    private const BEFORE = 60;
    /** Seconds a remainder that was Sold itself may wait from before its own posting. */
    private const MARGIN = 300;
    /**
     * Seconds a remainder may be posted after the order's own time (0.7.8). Discogs
     * posts it in the second of the order (seen 08-12 and 09-12-2026); a copy of the
     * release listed minutes later is the seller's own listing.
     */
    private const AFTER = 120;
    /**
     * Seconds either side of the order's own time when the record's count of
     * copies left is not known (0.7.8): its listing was never read, e.g. listed
     * from the shop with more copies in the shop than on Discogs.
     */
    private const NEAR = 30;
    /** Pages of the newest listings read at most per sale. */
    private const PAGES = 3;
    /** Reads of a Sold listing without finding its remainder before giving up. */
    private const CHECKS = 3;
    /** Seconds a sale waits at most. */
    private const MAX_AGE = 86400;
    /** Waiting sales kept at most. */
    private const CAP = 50;
    /** Poll-state key of the Sold listings the daily run left for the order check (listing id → first seen). */
    private const UNBOOKED = 'splits_unbooked';
    /** Seconds the daily run leaves such a listing for the order check at most. */
    private const UNBOOKED_FOR = 72000;
    /** Seconds such a mark is kept: a week, so daily runs days apart still see it run out. */
    private const UNBOOKED_KEEP = 604800;
    /** beforeDetach(): leave the link for now, the order check books the sale and follows. */
    public const LATER = 'later';

    private DiscogsClient $client;
    private ProductStore $store;
    private SyncStateStore $state;
    private ChangeLogger $log;
    private bool $practice;
    /** @var callable(): int */
    private $now;
    /** @var array|null the remainder the last attempt() followed, when it was Sold itself */
    private ?array $followedSold = null;

    public function __construct( DiscogsClient $client, ProductStore $store, SyncStateStore $state, ChangeLogger $log, bool $practice, ?callable $now = null ) {
        $this->client   = $client;
        $this->store    = $store;
        $this->state    = $state;
        $this->log      = $log;
        $this->practice = $practice;
        $this->now      = $now ?? static function (): int { return time(); };
    }

    /**
     * After the sales of one order are applied: each listing sold in it whose
     * record still holds copies, or shop sales open on Discogs, is followed
     * to its remainder, or waits for the next check.
     *
     * @param array<int,array> $events the order's events the shop applied (OrderPoller shape)
     */
    public function afterOrder( array $events, string $username ): void {
        if ( ! $this->store instanceof ListingSplitStore ) {
            return;
        }
        $waiting = $this->waiting();
        $fresh   = array();
        foreach ( $events as $event ) {
            if ( ! is_array( $event ) || 0 === strpos( (string) ( $event['status'] ?? '' ), 'Cancelled' ) ) {
                continue;
            }
            $listingId = (int) ( $event['listing_id'] ?? 0 );
            if ( $listingId <= 0 || isset( $fresh[ $listingId ] ) || null === $this->record( $listingId ) ) {
                continue;
            }
            $at                  = strtotime( (string) ( $event['created'] ?? '' ) );
            $fresh[ $listingId ] = array(
                'listing' => $listingId,
                'order'   => (string) ( $event['order_id'] ?? '' ),
                'since'   => false === $at ? (int) call_user_func( $this->now ) : (int) $at,
                'release' => max( 0, (int) ( $event['release_id'] ?? 0 ) ),
                'noted'   => (int) call_user_func( $this->now ),
                'checks'  => 0,
            );
        }
        if ( array() === $fresh ) {
            return;
        }
        foreach ( $fresh as $listingId => $entry ) {
            $waiting[ $listingId ] = $entry;
        }
        $this->settle( $waiting, array_keys( $fresh ), $username );
    }

    /**
     * Whether the order check should hold back these sales of one order for
     * its next check (they go to its retry list): one is on a listing no
     * product knows, of a release whose split still waits. That listing may
     * be the remainder, sold in its turn before the record followed it; once
     * it has, the sale finds the record. No request, no check counted.
     *
     * @param array<int,array> $events the sales of one listing of an order (OrderPoller shape)
     */
    public function holds( array $events ): bool {
        if ( ! $this->store instanceof ListingSplitStore ) {
            return false;
        }
        $releases = array();
        foreach ( $this->waiting() as $entry ) {
            if ( (int) $entry['release'] > 0 ) {
                $releases[ (int) $entry['release'] ] = true;
            }
        }
        if ( array() === $releases ) {
            return false;
        }
        foreach ( $events as $event ) {
            $listingId = is_array( $event ) ? (int) ( $event['listing_id'] ?? 0 ) : 0;
            $release   = is_array( $event ) ? (int) ( $event['release_id'] ?? 0 ) : 0;
            if ( $listingId > 0 && isset( $releases[ $release ] ) && null === $this->store->findBySku( 'RTK-' . $listingId ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Before new orders are applied: the sales still waiting are looked at
     * again — a remainder that was Sold itself only once the orders were read
     * in full after it was followed, and its own sale is applied (see ready()).
     */
    public function retry( string $username ): void {
        if ( ! $this->store instanceof ListingSplitStore ) {
            return;
        }
        $waiting = $this->waiting();
        $ids     = array_keys( array_filter( $waiting, array( $this, 'ready' ) ) );
        if ( array() === $ids ) {
            return;
        }
        $this->settle( $waiting, $ids, $username );
    }

    /**
     * A waiting sale of an order (always), or a remainder that was Sold when
     * the record followed it (no order of its own, 'order' ''): that one only
     * after the orders were read in full since — its own order may not have
     * been read yet, and once the record moved on, that order would find no
     * product and its sale would never be booked. Read is not yet applied
     * either: while a sale of the listing itself waits to be tried again (its
     * product save failed), the record stays (Fable 0.7.7, split3-2).
     */
    private function ready( array $entry ): bool {
        if ( $this->saleToApply( (int) $entry['listing'] ) ) {
            return false;
        }
        return '' !== (string) $entry['order'] || (int) $entry['noted'] < (int) $this->state->get( 'orders_read_at' );
    }

    /**
     * A sale of $listingId waits in the order check's retry list, and a
     * product knows that listing: it is tried again there a few times at
     * most. Without a product nothing is gained by waiting for it (and the
     * sale may be held for this very wait, see holds()).
     */
    private function saleToApply( int $listingId ): bool {
        foreach ( $this->unapplied() as $event ) {
            if ( (int) ( $event['listing_id'] ?? 0 ) === $listingId ) {
                return null !== $this->store->findBySku( 'RTK-' . $listingId );
            }
        }
        return false;
    }

    /** @return array<int,array> the sales the shop could not apply yet (OrderPoller's retry list) */
    private function unapplied(): array {
        $retry = json_decode( (string) $this->state->get( 'orders_retry' ), true );
        return is_array( $retry ) ? array_values( array_filter( $retry, 'is_array' ) ) : array();
    }

    /**
     * The releases of the sales waiting for their remainder: the quick
     * import leaves new listings of these releases for a later check.
     *
     * @return int[]
     */
    public function heldReleases(): array {
        $held = array();
        foreach ( $this->waiting() as $entry ) {
            if ( (int) $entry['release'] > 0 ) {
                $held[ (int) $entry['release'] ] = true;
            }
        }
        // A sale the shop could not apply yet (OrderPoller's retry list) is not followed
        // until it is applied: its remainder must not be added meanwhile either.
        foreach ( $this->unapplied() as $event ) {
            if ( (int) ( $event['release_id'] ?? 0 ) > 0 ) {
                $held[ (int) $event['release_id'] ] = true;
            }
        }
        return array_keys( $held );
    }

    /**
     * The daily reconciliation found $listingId Sold while its record still
     * links to it. When a sale of it waits for its remainder: one more look
     * (with the listing as the inventory gave it); the wait is over either
     * way. When none waits but the record expects more copies on Discogs than
     * the one sold (read before minus the Discogs sales booked since): the
     * sale came in after the last order check, and its copies moved to a
     * remainder — the link stays for the order check to book the sale and
     * follow (LATER), for UNBOOKED_FOR at most.
     *
     * @return int|string|null the listing the record follows now; LATER: leave
     *         the record as it is this time; null: archive the link as before
     */
    public function beforeDetach( int $listingId, array $soldListing, string $username ) {
        if ( ! $this->store instanceof ListingSplitStore || '' === $username ) {
            return null;
        }
        $waiting = $this->waiting();
        if ( ! isset( $waiting[ $listingId ] ) ) {
            return $this->unbooked( $listingId ) ? self::LATER : null;
        }
        $entry = $waiting[ $listingId ];
        if ( ! $this->ready( $entry ) ) {
            return self::LATER; // the order check books its own sale first, then follows
        }
        unset( $waiting[ $listingId ] );
        $this->store( $waiting );
        try {
            $outcome = $this->attempt( $entry, $username, $soldListing );
        } catch ( \Throwable $e ) {
            return null;
        }
        if ( is_int( $outcome ) ) {
            $this->chain( $outcome );
            return $outcome;
        }
        return null;
    }

    /**
     * A Sold listing whose record expects more copies than the one sold, and
     * no Discogs sale of it waits: true while the order check may still book
     * it (first seen less than UNBOOKED_FOR ago).
     */
    private function unbooked( int $listingId ): bool {
        $record = $this->record( $listingId );
        if ( null === $record || (int) ( $record['last_qty'] ?? 0 ) - (int) ( $record['sales_since'] ?? 0 ) <= 1 ) {
            return false;
        }
        $now  = (int) call_user_func( $this->now );
        $seen = $this->unbookedSeen();
        if ( ! isset( $seen[ $listingId ] ) ) {
            $seen[ $listingId ] = $now;
            $this->storeUnbooked( $seen );
            return true;
        }
        // Kept after that (pruned after UNBOOKED_KEEP): archived now, not left again.
        return $now - $seen[ $listingId ] < self::UNBOOKED_FOR;
    }

    /**
     * A wait given up (no remainder found, or too old): the daily run
     * archives the link as before, not left for the order check (the mark
     * is set as run out).
     */
    private function givenUp( int $listingId ): void {
        $seen               = $this->unbookedSeen();
        $seen[ $listingId ] = (int) call_user_func( $this->now ) - self::UNBOOKED_FOR;
        $this->storeUnbooked( $seen );
    }

    /**
     * @return array<int,int> listing id → first seen; kept for UNBOOKED_KEEP,
     *         well past the daily runs that look at it (a mark pruned before a
     *         run saw it run out would leave the link once more)
     */
    private function unbookedSeen(): array {
        $list = json_decode( (string) $this->state->get( self::UNBOOKED ), true );
        $now  = (int) call_user_func( $this->now );
        $out  = array();
        foreach ( is_array( $list ) ? $list : array() as $listingId => $at ) {
            if ( (int) $listingId > 0 && $now - (int) $at < self::UNBOOKED_KEEP ) {
                $out[ (int) $listingId ] = (int) $at;
            }
        }
        return $out;
    }

    private function storeUnbooked( array $seen ): void {
        $seen = array_slice( $seen, -self::CAP, null, true );
        $this->state->set( self::UNBOOKED, (string) json_encode( array() === $seen ? new \stdClass() : $seen ) );
    }

    /**
     * The remainder just followed sold in its turn (Sold, quantity left on a
     * newer listing): the record waits on it for the next remainder, from
     * the moment it was posted, and its release stays held.
     */
    private function chain( int $restId ): void {
        if ( null === $this->followedSold || (int) $this->followedSold['id'] !== $restId ) {
            return;
        }
        $waiting            = $this->waiting();
        $waiting[ $restId ] = $this->chainEntry( $this->followedSold );
        $this->followedSold = null;
        $this->store( $waiting );
    }

    /** The wait on a remainder that was Sold itself, from the moment it was posted. */
    private function chainEntry( array $rest ): array {
        $now    = (int) call_user_func( $this->now );
        $posted = strtotime( (string) ( $rest['posted'] ?? '' ) );
        return array(
            'listing' => (int) $rest['id'],
            'order'   => '',
            'since'   => false === $posted ? $now : (int) $posted,
            'release' => (int) ( $rest['release']['id'] ?? 0 ),
            'noted'   => $now,
            'checks'  => 0,
        );
    }

    /**
     * Tries the sales in $ids, keeps the ones that still wait and stores the
     * list. A rate limit ends the round: the rest wait as they are.
     *
     * @param array<int,array> $waiting listing id → entry
     * @param int[]            $ids     the entries to try now
     */
    private function settle( array $waiting, array $ids, string $username ): void {
        $now = (int) call_user_func( $this->now );
        foreach ( $ids as $listingId ) {
            $entry = $waiting[ $listingId ];
            if ( $now - (int) $entry['noted'] > self::MAX_AGE ) {
                unset( $waiting[ $listingId ] );
                $this->givenUp( $listingId );
                continue;
            }
            try {
                $outcome = $this->attempt( $entry, $username );
            } catch ( RateLimitedException $e ) {
                break;
            } catch ( \Throwable $e ) {
                $this->log->log( 'RTK-' . $listingId, 'sync-error', sprintf(
                    'listing %d sold on Discogs: the listing with the copies left could not be looked for (%s) — tried again with the next order check',
                    $listingId,
                    $e->getMessage()
                ) );
                continue;
            }
            if ( 'wait' !== $outcome ) {
                unset( $waiting[ $listingId ] );
                if ( is_int( $outcome ) && null !== $this->followedSold && (int) $this->followedSold['id'] === $outcome ) {
                    $waiting[ $outcome ] = $this->chainEntry( $this->followedSold );
                    $this->followedSold  = null;
                }
                continue;
            }
            $waiting[ $listingId ]['checks'] = (int) $entry['checks'] + 1;
            if ( $waiting[ $listingId ]['checks'] >= self::CHECKS ) {
                unset( $waiting[ $listingId ] );
                $this->givenUp( $listingId );
                $this->log->log( 'RTK-' . $listingId, 'sync-attention', sprintf(
                    'listing %d sold on Discogs, but no new listing with the copies left turned up — the record stays linked to it and the daily reconciliation sets its stock',
                    $listingId
                ) );
            }
        }
        $this->store( $waiting );
    }

    /**
     * One look for the remainder of the sale in $entry.
     *
     * @param array|null $sold the sold listing as already read; null: read it now
     * @return int|string the listing the record follows now (in practice mode
     *         too, logged only), 'wait' (Sold, no remainder found yet) or
     *         'done' (nothing to follow: no record, no copies, not split)
     * @throws RateLimitedException|\RuntimeException when Discogs cannot be read
     */
    private function attempt( array $entry, string $username, ?array $sold = null ) {
        $listingId = (int) $entry['listing'];
        $record    = $this->record( $listingId );
        if ( null === $record ) {
            return 'done';
        }
        if ( null === $sold ) {
            try {
                $sold = $this->client->getListing( $listingId );
            } catch ( NotFoundException $e ) {
                return 'done'; // deleted: the reconcile's missing pass deals with it
            }
        }
        if ( 'Sold' !== (string) ( $sold['status'] ?? '' ) ) {
            return 'done'; // still For Sale: Discogs lowered this listing's own quantity
        }
        $release = (int) $entry['release'] > 0 ? (int) $entry['release'] : (int) ( $sold['release']['id'] ?? 0 );
        $since   = (int) $entry['since'];
        if ( '' === (string) $entry['order'] ) {
            // A remainder that was Sold itself (chain()): its sale's moment is not known,
            // but that sale, and the remainder Discogs posted for it, came before the
            // record saw it Sold ('noted').
            $window = array( $since - self::MARGIN, (int) $entry['noted'] + self::AFTER );
        } elseif ( (int) ( $record['last_qty'] ?? 0 ) <= 0 ) {
            // No count of copies left: only a listing posted right at the order.
            $window = array( $since - self::NEAR, $since + self::NEAR );
        } else {
            $window = array( $since - self::BEFORE, $since + self::AFTER );
        }
        $rest    = $this->remainder( $listingId, $sold, $release, $since, $window, $username );
        if ( null === $rest ) {
            return 'wait';
        }
        $restId             = (int) $rest['id'];
        $copies             = max( 0, (int) ( $rest['quantity'] ?? 0 ) );
        $this->followedSold = 'Sold' === (string) ( $rest['status'] ?? '' ) ? $rest : null;
        $detail = sprintf(
            'Discogs moved the %d %s left of listing %d to a new listing %d after order %s — the record follows it and keeps its SKU',
            $copies,
            1 === $copies ? 'copy' : 'copies',
            $listingId,
            $restId,
            (string) $entry['order']
        );
        if ( $this->practice ) {
            $this->log->log( 'RTK-' . $listingId, 'listing-followed (practice mode)', $detail );
            return $restId;
        }
        $this->store->followSplit( (int) $record['id'], $listingId, $restId );
        $this->log->log( 'RTK-' . $listingId, 'listing-followed', $detail );
        $seen = $this->unbookedSeen();
        if ( isset( $seen[ $listingId ] ) ) {
            unset( $seen[ $listingId ] );
            $this->storeUnbooked( $seen );
        }
        return $restId;
    }

    /**
     * The listing Discogs made for the copies left of $listingId: among the
     * newest listings posted within $window (from, to), with the sold
     * listing's release, condition, sleeve and location, that no product
     * knows — the one posted closest to $since: the order's time (Discogs
     * posts the remainder in the same second), or for a remainder that was
     * Sold itself its own posting. A copy the seller listed by hand minutes
     * before or after the sale falls outside the window (0.7.8). Pages are
     * read while they reach back that far.
     *
     * @param array{0:int,1:int} $window
     */
    private function remainder( int $listingId, array $sold, int $release, int $since, array $window, string $username ): ?array {
        if ( '' === $username || $release <= 0 ) {
            return null;
        }
        list( $from, $to ) = $window;
        $best = null;
        for ( $page = 1; $page <= self::PAGES; $page++ ) {
            $result = $this->client->getNewestListings( $username, $page );
            $older  = false;
            foreach ( (array) $result['listings'] as $listing ) {
                if ( ! is_array( $listing ) ) {
                    continue;
                }
                $posted = strtotime( (string) ( $listing['posted'] ?? '' ) );
                if ( false === $posted || $posted < $from ) {
                    $older = true;
                    continue;
                }
                if ( $posted > $to ) {
                    continue; // listed after the sale: the seller's own listing, not Discogs' remainder
                }
                $id = (int) ( $listing['id'] ?? 0 );
                if ( $id <= $listingId || ! in_array( (string) ( $listing['status'] ?? '' ), array( 'For Sale', 'Sold' ), true )
                    || (int) ( $listing['release']['id'] ?? 0 ) !== $release
                    || ! $this->same( $listing, $sold, 'condition' )
                    || ! $this->same( $listing, $sold, 'sleeve_condition' )
                    || ! $this->same( $listing, $sold, 'location' ) ) {
                    continue;
                }
                $gap = abs( $posted - $since );
                if ( null !== $best && ( $gap > $best[0] || ( $gap === $best[0] && $id > (int) $best[1]['id'] ) ) ) {
                    continue;
                }
                if ( null !== $this->store->findBySku( 'RTK-' . $id ) ) {
                    continue; // a product knows it already
                }
                $best = array( $gap, $listing );
            }
            if ( $older || $page >= (int) $result['pages'] ) {
                break;
            }
        }
        return null === $best ? null : $best[1];
    }

    private function same( array $a, array $b, string $key ): bool {
        return trim( (string) ( $a[ $key ] ?? '' ) ) === trim( (string) ( $b[ $key ] ?? '' ) );
    }

    /**
     * The record linked to $listingId that has something to follow: its own
     * product (not a foreign SKU), stock managed, linked to this listing,
     * holding copies or shop sales still open on Discogs, and expecting
     * copies left on the listing. null otherwise.
     */
    private function record( int $listingId ): ?array {
        $product = $this->store->findBySku( 'RTK-' . $listingId );
        if ( null === $product || ( array_key_exists( 'owned', $product ) && ! $product['owned'] ) ) {
            return null;
        }
        if ( (int) ( $product['listing_id'] ?? 0 ) !== $listingId || false === ( $product['managed'] ?? true ) ) {
            return null;
        }
        if ( (int) ( $product['stock'] ?? 0 ) <= 0 && (int) ( $product['pending'] ?? 0 ) <= 0 ) {
            return null;
        }
        // Discogs only splits a listing that held more copies than its sales took. By the
        // record's own count (the Discogs quantity read before, minus the Discogs sales
        // booked since) none is left: the listing sold out, and a copy of the release
        // listed after it is the seller's own listing — e.g. a shop sale still open (0.7.8).
        // A listing never read has no count (0): attempt() then only takes a listing
        // posted right at the order.
        $read = (int) ( $product['last_qty'] ?? 0 );
        if ( $read > 0 && $read - (int) ( $product['sales_since'] ?? 0 ) <= 0 ) {
            return null;
        }
        return $product;
    }

    /** @return array<int,array> listing id → entry */
    private function waiting(): array {
        $list = json_decode( (string) $this->state->get( self::KEY ), true );
        $out  = array();
        foreach ( is_array( $list ) ? $list : array() as $entry ) {
            if ( is_array( $entry ) && (int) ( $entry['listing'] ?? 0 ) > 0 ) {
                $out[ (int) $entry['listing'] ] = array(
                    'listing' => (int) $entry['listing'],
                    'order'   => (string) ( $entry['order'] ?? '' ),
                    'since'   => (int) ( $entry['since'] ?? 0 ),
                    'release' => (int) ( $entry['release'] ?? 0 ),
                    'noted'   => (int) ( $entry['noted'] ?? 0 ),
                    'checks'  => (int) ( $entry['checks'] ?? 0 ),
                );
            }
        }
        return $out;
    }

    private function store( array $waiting ): void {
        $list = array_slice( array_values( $waiting ), -self::CAP );
        if ( array() === $list && null === $this->state->get( self::KEY ) ) {
            return; // nothing waited, nothing waits: no write
        }
        $this->state->set( self::KEY, (string) json_encode( $list ) );
    }
}
