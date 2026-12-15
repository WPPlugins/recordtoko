<?php
namespace RecordToko;

/**
 * Automatic import of new Discogs listings (setting "auto_import", off by
 * default).
 *
 * The daily reconcile reads the whole Discogs inventory anyway; the For Sale
 * listings no product knows (ReconcileRunner::newListings()) come here. One
 * is added to the shop when it is newer than everything the seller's imports
 * have covered (the high-water mark: the highest listing id an import has
 * seen) and it is not on the skip list: products the seller deleted from the
 * shop, links archived after a sale, and listings created from the shop (a
 * record listed from the shop whose product is gone was deleted on purpose).
 * An older unknown listing was part of an earlier import and was deleted from
 * the shop on purpose, so it is never brought back — unless a manual import
 * failed on it (the retry list). A listing a shop product claims through
 * its external_id while not linked to it is not added either (0.7.6): the
 * one copy would be offered twice; it is named in the log instead. A hard
 * Discogs rate limit stops the run; the rest follows next time, and so do
 * two failures in a row (a Discogs
 * hiccup is not worth a blocked queue). Each candidate is read again with
 * getListing() right before it is created, so a record that sold between
 * the inventory read and now is never put in the shop, and listings that
 * failed before go to the back of the queue so they cannot block new ones.
 *
 * Adding goes through the ImportRunner, so a new record gets exactly what an
 * import gives it: price rules, photo, track list, the Discogs quantity as
 * stock. At most DAILY_CAP per daily run and QUICK_CAP per quick check
 * (NewListingScout, with every order poll), oldest first — each one costs a
 * release lookup from the shared budget of 60 Discogs requests a minute; the
 * rest follow on the next run.
 *
 * Practice mode for the shop: nothing is created and nothing is fetched; one
 * line per listing says what would have been added.
 * No import yet (high-water mark 0): nothing happens. The first import stays
 * a deliberate step with a preview, on the Import tab.
 */
final class NewListingImporter {
    /** Seconds Discogs may take to list an order after the sale: a listing posted this long before the orders were read may still be a remainder. */
    private const ORDER_LAG = 120;

    public const DAILY_CAP = 25;
    /** Per quick check (every poll): small batches keep each run short on shared hosting. */
    public const QUICK_CAP = 10;

    private ImportRunner $runner;
    private ChangeLogger $log;
    private ?DiscogsClient $client;

    public function __construct( ImportRunner $runner, ChangeLogger $log, ?DiscogsClient $client = null ) {
        $this->runner = $runner;
        $this->log    = $log;
        $this->client = $client;
    }

    /**
     * @param array<int,array> $listings  raw inventory listings (ReconcileRunner::newListings())
     * @param int              $highWater highest listing id an import has covered; 0 = never imported
     * @param int[]            $skip      listing ids never to add: products the seller deleted from the
     *                                    shop, archived links, listings created from the shop
     * @param bool             $practice  practice mode for the shop: log only
     * @param array            $opts      retry: listing ids below the mark that a manual import failed
     *                                    on (still candidates); failed_before: listing ids that failed
     *                                    on earlier runs (tried after the others); seller: the Discogs
     *                                    username the listings must belong to ('' = no check);
     *                                    cap: most listings added this run (default DAILY_CAP);
     *                                    quick: true for the quick check with the order poll (0.6.2);
     *                                    claimed: callable receiving the candidate listings and
     *                                    returning listing id → shop product for the ones a
     *                                    product claims through the listing's external_id while
     *                                    not linked to it (0.7.6): never added, named instead;
     *                                    held: release ids of Discogs sales still waiting for the
     *                                    listing with their copies left (0.7.7, ListingSplitFollower):
     *                                    their new listings are left for a later run;
     *                                    orders_read_at: when the Discogs orders were last read in
     *                                    full (0.7.7): a listing posted after that (less ORDER_LAG)
     *                                    may be the remainder of a sale not seen yet, and waits;
     *                                    stop: callable():bool (0.7.7, "Fetch now"), asked before
     *                                    each listing but the first: true = the run's time is up,
     *                                    the rest waits
     * @return array{candidates:int,added:int,failed:int,waiting:int,stopped:bool,failures:array<int,string>,stop_reason:string,settling?:int,too_new?:int}
     *   candidates new listings found; added created (or, in practice mode, would be);
     *   failed could not be imported now (tried again next run); waiting over the daily cap;
     *   stopped: Discogs asked for a long pause, the rest follows next run;
     *   failures: listing id → reason; settling and too_new (0.7.7, only when there are
     *   any): new listings left for a later run because of held, and of orders_read_at
     */
    public function run( array $listings, int $highWater, array $skip, bool $practice, array $opts = array() ): array {
        $sum     = array( 'candidates' => 0, 'added' => 0, 'failed' => 0, 'waiting' => 0, 'stopped' => false, 'failures' => array(), 'stop_reason' => '' );
        $retried = array_flip( array_map( 'intval', (array) ( $opts['retry'] ?? array() ) ) );
        $failed  = array_flip( array_map( 'intval', (array) ( $opts['failed_before'] ?? array() ) ) );
        $seller  = strtolower( (string) ( $opts['seller'] ?? '' ) );
        $cap     = max( 1, (int) ( $opts['cap'] ?? self::DAILY_CAP ) );
        $quick   = ! empty( $opts['quick'] );
        $held    = array_flip( array_map( 'intval', (array) ( $opts['held'] ?? array() ) ) );
        $readAt  = (int) ( $opts['orders_read_at'] ?? 0 );
        $stop    = isset( $opts['stop'] ) && is_callable( $opts['stop'] ) ? $opts['stop'] : null;
        if ( $highWater <= 0 && empty( $retried ) ) {
            if ( ! empty( $listings ) ) {
                $this->log->log( '-', 'auto-import', 'no import has run yet — new Discogs listings are added automatically once a first import is done on the Import tab' );
            }
            return $sum;
        }
        $skipped    = array_flip( array_map( 'intval', $skip ) );
        $candidates = array();
        foreach ( $listings as $listing ) {
            $id = (int) ( $listing['id'] ?? 0 );
            if ( $id <= 0 || isset( $skipped[ $id ] ) || 'For Sale' !== ( $listing['status'] ?? '' ) ) {
                continue;
            }
            $owner = strtolower( (string) ( $listing['seller']['username'] ?? '' ) );
            if ( '' !== $seller && '' !== $owner && $owner !== $seller ) {
                continue; // someone else's listing: never ours to sell
            }
            if ( ! ( $highWater > 0 && $id > $highWater ) && ! isset( $retried[ $id ] ) ) {
                continue;
            }
            if ( isset( $held[ (int) ( $listing['release']['id'] ?? 0 ) ] ) ) {
                $sum['settling'] = ( $sum['settling'] ?? 0 ) + 1;
                continue; // may hold the copies left of a split listing (0.7.7): a later run, once settled
            }
            if ( $readAt > 0 && self::postedFrom( $listing, $readAt - self::ORDER_LAG ) ) {
                $sum['too_new'] = ( $sum['too_new'] ?? 0 ) + 1;
                continue; // may hold the copies left of a sale the order check has not seen yet (0.7.7)
            }
            $candidates[ $id ] = $listing;
        }
        // A listing made from a shop product that no longer knows it (a database restored to a
        // point before the listing was made, say): adding it would offer the one copy twice.
        // A product without a release id also holds a listing whose own reference equals its
        // id by chance; the manual import does not look at the skip list, so the seller can
        // still add that one on the Import tab (after a live For Sale check).
        if ( ! empty( $candidates ) && isset( $opts['claimed'] ) && is_callable( $opts['claimed'] ) ) {
            foreach ( (array) call_user_func( $opts['claimed'], array_values( $candidates ) ) as $id => $product ) {
                if ( ! isset( $candidates[ (int) $id ] ) ) {
                    continue;
                }
                unset( $candidates[ (int) $id ] );
                $this->log->log( 'RTK-' . (int) $id, 'sync-attention', sprintf(
                    'Discogs listing %d carries the id of shop product %s as its reference, so it looks made from that product, which is not linked to it (after a database restore, for example) — not added to the shop, so the record is not offered twice. Sell it in one place: take the listing offline on Discogs and list the product again from the List tab, or delete the product and import the listing on the Import tab. If that reference is your own number and only happens to equal the product id, import the listing on the Import tab and keep the product',
                    (int) $id,
                    (string) $product
                ) );
            }
        }
        if ( empty( $candidates ) ) {
            return $sum;
        }
        // Oldest first, but listings that failed on earlier runs after the fresh ones.
        uksort( $candidates, static function ( $a, $b ) use ( $failed ) {
            $fa = isset( $failed[ $a ] ) ? 1 : 0;
            $fb = isset( $failed[ $b ] ) ? 1 : 0;
            return $fa !== $fb ? $fa - $fb : $a - $b;
        } );
        $batch             = array_slice( $candidates, 0, $cap, true );
        $sum['candidates'] = count( $candidates );
        $sum['waiting']    = count( $candidates ) - count( $batch );

        if ( $practice ) {
            foreach ( $batch as $id => $listing ) {
                $this->log->log( 'RTK-' . $id, 'would-create', sprintf(
                    'new Discogs listing %d would be added to the shop (%s) — practice mode',
                    $id, (string) ( $listing['release']['description'] ?? 'release ' . (int) ( $listing['release']['id'] ?? 0 ) )
                ) );
            }
            $sum['added'] = count( $batch );
            $this->log->log( '-', 'auto-import (practice mode)', $this->summary( $sum, true, $cap, $quick ) );
            return $sum;
        }

        $done     = 0;
        $inARow   = 0;
        foreach ( $batch as $id => $listing ) {
            if ( $done > 0 && null !== $stop && call_user_func( $stop ) ) {
                break; // the run's time is up (0.7.7)
            }
            try {
                $fresh = $this->fresh( $id, $listing );
                if ( null === $fresh ) {
                    $done++; // sold or gone since the inventory was read: nothing to add
                    continue;
                }
                $result = $this->runner->run( array( self::toRow( $fresh ) ), false, true );
            } catch ( RateLimitedException $e ) {
                $sum['stopped']     = true;
                $sum['stop_reason'] = 'rate_limited';
                break;
            } catch ( \RuntimeException $e ) {
                $result = array( 'create' => 0, 'update' => 0, 'errors' => array( 'RTK-' . $id => $e->getMessage() ) );
            }
            $done++;
            if ( (int) $result['create'] + (int) $result['update'] > 0 ) {
                $sum['added']++;
                $inARow = 0;
                continue;
            }
            $sum['failed']++;
            $sum['failures'][ $id ] = (string) ( reset( $result['errors'] ) ?: 'skipped' );
            if ( ++$inARow >= 2 ) {
                $sum['stopped']     = true; // Discogs is struggling: do not block the queue for hours
                $sum['stop_reason'] = 'failing';
                break;
            }
        }
        $sum['waiting'] += count( $batch ) - $done;
        $this->log->log( '-', 'auto-import', $this->summary( $sum, false, $cap, $quick ) );
        return $sum;
    }

    /**
     * The candidate as Discogs has it right now, or null when it is no longer
     * for sale (sold, drafted or deleted since the inventory was read).
     * Without a client (tests, practice) the inventory copy is used.
     */
    private function fresh( int $id, array $listing ): ?array {
        if ( null === $this->client ) {
            return $listing;
        }
        try {
            $fresh = $this->client->getListing( $id );
        } catch ( NotFoundException $e ) {
            return null;
        }
        if ( 'For Sale' !== ( $fresh['status'] ?? '' ) ) {
            return null;
        }
        return array( 'id' => $id ) + $fresh;
    }

    /** The one summary line per run, readable in the Sync tab's activity list. */
    private function summary( array $sum, bool $practice, int $cap, bool $quick ): string {
        $plural = 1 === $sum['added'] ? '' : 's';
        if ( $practice ) {
            $line = sprintf( '%d new Discogs listing%s would be added to the shop', $sum['added'], $plural );
        } else {
            $line = sprintf( '%d new Discogs listing%s added to the shop, %d failed (tried again next run)', $sum['added'], $plural, $sum['failed'] );
            $shown = array();
            foreach ( array_slice( $sum['failures'], 0, 3, true ) as $id => $reason ) {
                $shown[] = sprintf( 'listing %d: %s', $id, $reason );
            }
            if ( ! empty( $shown ) ) {
                $line .= ' — ' . implode( '; ', $shown );
            }
        }
        if ( $quick ) {
            $line .= ' (quick check)';
        }
        if ( $sum['stopped'] ) {
            $line .= 'rate_limited' === $sum['stop_reason']
                ? '; stopped early: Discogs asked for a pause, the rest follows next run'
                : '; stopped early after two failures in a row, the rest follows next run';
        }
        if ( $sum['waiting'] > 0 ) {
            $line .= $quick
                ? sprintf( '; %d more waiting for the next check (at most %d per check)', $sum['waiting'], $cap )
                : sprintf( '; %d more waiting for the next run (at most %d a day)', $sum['waiting'], $cap );
        }
        return $line;
    }

    /**
     * An inventory listing as the Discogs API returns it, in the row shape
     * InventoryCsvParser produces, so the import treats both the same.
     * original_price is the price in the seller's own currency (what the
     * export holds); price may be converted, so it is only the fallback.
     */
    public static function toRow( array $listing ): array {
        $price    = $listing['original_price']['value'] ?? ( $listing['price']['value'] ?? null );
        $currency = $listing['original_price']['curr_abbr'] ?? ( $listing['price']['currency'] ?? null );
        return array(
            'listing_id'       => (string) (int) ( $listing['id'] ?? 0 ),
            'release_id'       => (int) ( $listing['release']['id'] ?? 0 ),
            'price'            => is_numeric( $price ) ? round( (float) $price, 2 ) : null,
            'currency'         => null === $currency ? null : (string) $currency,
            'condition'        => (string) ( $listing['condition'] ?? '' ),
            'sleeve_condition' => (string) ( $listing['sleeve_condition'] ?? '' ),
            'status'           => (string) ( $listing['status'] ?? '' ),
            'comments'         => NotesText::typed( (string) ( $listing['comments'] ?? '' ) ), // the API escapes notes; the CSV path gets them as typed
            'location'         => (string) ( $listing['location'] ?? '' ),
            'weight'           => isset( $listing['weight'] ) && is_numeric( $listing['weight'] ) ? (float) $listing['weight'] : null,
            'format_quantity'  => isset( $listing['format_quantity'] ) && is_numeric( $listing['format_quantity'] ) ? (int) $listing['format_quantity'] : null,
            'quantity'         => isset( $listing['quantity'] ) ? max( 0, (int) $listing['quantity'] ) : 1,
            // When the listing was posted, as Discogs gives it (0.7.6; checked by ProductMapper).
            'posted'           => isset( $listing['posted'] ) && is_scalar( $listing['posted'] ) ? (string) $listing['posted'] : '',
        );
    }

    /** Whether the listing was posted at or after $from; a listing without a readable time is not. */
    private static function postedFrom( array $listing, int $from ): bool {
        $posted = strtotime( (string) ( $listing['posted'] ?? '' ) );
        return false !== $posted && $posted >= $from;
    }
}
