<?php
namespace RecordToko;

/**
 * Daily full reconciliation between the Discogs inventory and the shop,
 * on the copies model.
 *
 * A listing carries N copies (Discogs "quantity"). Per product the plugin
 * keeps: stock (shop), pending (shop-side removals — sales, manual
 * reductions — not yet reflected on Discogs), last_qty (N as last read,
 * 0 = never read) and sales_since (Discogs sales applied since the last
 * reconcile). Target stock = max(0, N − pending).
 *
 * Hard rule "sold is sold": stock only ever goes UP when Discogs shows more
 * copies than the shop plus its pending removals account for — never on
 * status alone.
 *
 *   Sold      → definitive: stock to 0, listing link archived (detach),
 *               counters reset. A record listed from the shop whose listing
 *               was never read keeps its stock: those copies were never on
 *               Discogs (0.7.3, see soldWithOwnCopies()).
 *   For Sale  → first read (last_qty 0, e.g. a record imported before
 *               0.5.0): pending is built from evidence only — removals
 *               already booked, copies in shop orders never booked, and an
 *               empty shop without such a reason (versions up to 0.4 always
 *               put one copy in the shop, so 0 means that copy was taken out
 *               by hand). Then the stock follows Discogs: N − pending.
 *               A record listed from the shop holding more copies than its
 *               listing keeps its stock and stays unread until the seller
 *               raises the quantity on Discogs; its shop-side removals come
 *               from those extra copies first and are kept apart (extra_sold),
 *               so a raise past the shop later does not bring them back
 *               (0.7.1).
 *               Otherwise: drops in N not explained by Discogs sales mean
 *               the seller processed shop sales by hand → reduce pending;
 *               then fix stock to the target when it differs.
 *   Draft /   → with the "offline listings count as sold out" setting on:
 *   Expired     stock to 0, link kept (the listing still exists), N kept as
 *               last_qty so a later For Sale restores the copies through
 *               the normal target rule. Exception: a Draft the seller created
 *               FROM the shop and has not published yet (in_review) was never
 *               for sale on Discogs, so it stays for sale in the shop and is
 *               handled as "other". Setting off: see "other".
 *   other     → flag for a human when the shop still holds stock; never
 *               touch it. Bookkeeping (last_qty) is kept current, except
 *               for a record listed from the shop whose listing holds fewer
 *               copies than the shop: it stays unread, like For Sale above.
 *
 * Back for sale (0.7.5): when a Discogs order is cancelled, Discogs puts the
 * same listing up for sale again. If this run had already archived the link
 * as sold, no product owns the listing any more. A store that can relink
 * (ListingRelinkStore) gives the link back to the one product it was archived
 * on — only when that record has no other link, the listing is its most
 * recent archived one, its stock is managed and at 0 — with the shop-side
 * removals that were still open then. The For Sale rule above then brings the
 * copies back. Anything less clear is flagged for a human and left alone.
 * Only Discogs to shop: nothing is written to Discogs.
 *
 * Missing pass: a listing the seller DELETED on Discogs never shows up in
 * the inventory, so the loop above would never see it. After the loop every
 * linked product whose listing was not returned is checked one by one with
 * getListing(): 404 → the listing is gone → stock 0 and detach
 * ('listing-gone'); a listing that does exist (pagination missed it) goes
 * through the same rules as the main loop; any other error is logged and
 * retried tomorrow. Safety brake: when more than 25 linked records — or
 * more than 5% of them — are missing, that smells like an API problem, but
 * a seller who deletes a box of listings at once (sold at a fair) looks the
 * same. A small sample of the missing listings is checked one by one first
 * (0.7.6): only when Discogs answers "not found" for every one of them are
 * the deletions real, and then at most that many records (the same limit)
 * are processed per run; the next runs carry on until none is left. A
 * sample listing that is still there, or that cannot be checked, keeps the
 * brake on: nothing is processed. Before 0.7.6 the brake never let go, as
 * the same records were missing every night.
 *
 * Practice mode: no stock writes, no detach; bookkeeping IS updated so the
 * counters stay right. Practice log rows carry " (practice mode)".
 *
 * Discogs price (0.7.1): the price of every listing processed here is kept
 * on its product (DiscogsPriceStore, see DiscogsPrice) where it changed.
 * That is invisible bookkeeping, so practice mode keeps it current too; a
 * run that hit the safety brake writes none (an inventory that looks wrong
 * is no source), and a Sold listing's price is left out: its link is
 * archived, and that removes the price. A listing read live in between
 * gets the same treatment (0.7.7, followListingPrice()).
 *
 * Notes (0.7.1): the Notes line an import wrote into the description follows
 * the listing's notes on Discogs (NotesStore, NotesLine): only that line is
 * replaced, added or removed, and only while it is exactly as RecordToko
 * left it; a line the seller edited is left alone and logged once. A product
 * whose notes RecordToko never adopted (imported before 0.7.1) first only
 * gets the current notes recorded, so the update brings no wave of changes.
 * Records listed from the shop are left out: their description is the
 * seller's own. Only Discogs to shop: nothing is ever written to Discogs.
 * Practice mode: no description writes, the log says what would happen.
 *
 * Portions (0.7.1): the per-product follow-up after the run (record details,
 * Notes lines) writes to at most PORTION products per run, so on a big
 * shop the catching up after an update stays a bounded piece of work per
 * run instead of risking max_execution_time. The rest follows in the next
 * run, which reads the inventory anyway; what is still to do is counted
 * without writing and named in the summary line. The Discogs price and the
 * first recording of the notes are plain meta values and are kept for every
 * product in every run.
 *
 * A run in portions (0.7.6): the inventory is read one page at a time, and
 * the scheduler can split a big shop's run over several background jobs
 * (begin(), carryOn()), each of bounded time and memory. The outcome is the
 * same as a run in one go (run()); see carryOn().
 */
class ReconcileRunner {
    /** Statuses that mean "not for sale right now" while the listing still exists. */
    private const OFFLINE_STATUSES = array( 'Draft', 'Expired' );
    /** Missing pass brake: more than max(BRAKE_MIN_COUNT, BRAKE_FRACTION × linked) missing = do nothing. */
    private const BRAKE_MIN_COUNT = 25;
    private const BRAKE_FRACTION  = 0.05;
    /** Over that limit: this many missing listings are checked one by one before anything is processed (0.7.6). */
    private const BRAKE_SAMPLE = 5;
    /** At most this many products get a follow-up write (record details, Notes line) per run. */
    public const PORTION = 300;
    /** Inventory pages read at most (100 listings each), as DiscogsClient reads any paged list. */
    private const INVENTORY_PAGES = 100;

    private DiscogsClient $client;
    private ProductStore $store;
    private ChangeLogger $log;
    private bool $practice;
    private bool $offlineMeansSoldOut;
    /** @var array<int,array> For Sale listings of the last run that no product knows (raw inventory objects). */
    private array $newListings = array();
    /**
     * @var array<int,array{sku:string,details:array,price:?array,notes:?string}> product id => what its
     *      listing says, for the follow-up after a run without brake: record details, the Discogs price
     *      (null: none to keep) and the notes as typed (null: not to follow)
     */
    private array $toFollowUp = array();
    /**
     * True while run() walks the inventory (0.7.6): rows downloaded minutes
     * before; a raise of the shop stock is then confirmed with a fresh read.
     */
    private bool $confirmRaises = false;
    /**
     * Sold listings back for sale that this run left for a human (0.7.6, see
     * RelinkFlagStore); $knownFlags: the last run's, null without the store.
     *
     * @var array<int,array{products:int[],why:string}>
     */
    private array $flags = array();
    private ?array $knownFlags = null;
    /** The price rule when the shop price follows a changed Discogs price (0.7.6, opt-in); null: it does not. */
    private ?PriceEngine $priceFollow;
    /** Follows a record to the listing Discogs split its copies to (0.7.7); null: a Sold listing is archived as before. */
    private ?ListingSplitFollower $splits = null;
    /** The Discogs user of the run in progress ('' outside a run). */
    private string $user = '';
    /** @var int[] remainder listings a record followed during this run: not new listings for the import */
    private array $followed = array();

    public function __construct( DiscogsClient $client, ProductStore $store, ChangeLogger $log, bool $practice, bool $offlineMeansSoldOut = false, ?PriceEngine $priceFollow = null ) {
        $this->client              = $client;
        $this->store               = $store;
        $this->log                 = $log;
        $this->practice            = $practice;
        $this->offlineMeansSoldOut = $offlineMeansSoldOut;
        $this->priceFollow         = $priceFollow;
    }

    /**
     * The daily run looks once more for the remainder of a split that the
     * order check could not settle, before it archives the link of a Sold
     * listing (0.7.7, see ListingSplitFollower::beforeDetach()).
     */
    public function setSplitFollower( ListingSplitFollower $splits ): void {
        $this->splits = $splits;
    }

    /**
     * @return array{checked:int,fixed:int,attention:int,unknown:int,detached:int,shop_sold_open:int,missing:int,gone:int,error:int,brake:bool}
     *   checked  listings looked at (inventory rows plus missing ones fetched one by one)
     *   missing  linked records the inventory did not return
     *   gone     of those: deleted on Discogs (404) → stock 0, link archived
     *   error    of those: could not be checked today, left untouched
     *   brake    true when the missing pass was skipped as a precaution
     *   missing_left  of those: confirmed deletions past this run's portion,
     *            left for the next runs (0.7.6)
     *   relinked sold listings back for sale on Discogs whose archived link was
     *            restored (0.7.5; in practice mode: would have been)
     *   details  products that got missing record details filled in (0.7.0)
     *   prices   products whose Discogs price was stored because it changed (0.7.1)
     *   details_left  products still waiting for details, past this run's
     *            portion (0.7.1)
     *   notes    products whose Notes line followed Discogs (in practice mode:
     *            would have); notes_by_hand: left alone, edited by the seller;
     *            notes_new: notes recorded for the first time; notes_left:
     *            waiting past this run's portion (0.7.1)
     *   grades   products whose media/sleeve condition followed Discogs (0.8.0;
     *            in practice mode: would have); grades_by_hand: of those, the
     *            ones with shop text that did not read the previous grade,
     *            left alone (the field still followed); grades_left: waiting
     *            past this run's portion
     *   shared   listings linked to more than one product (0.7.6, see sharedLinks())
     *   capped   how many listings Discogs has when the inventory read stopped at
     *            its page cap (0.7.6); 0 = read in full
     *
     * @param int[] $leaveAlone listings whose new Discogs sale the order poll
     *        could not apply just before (0.7.6): left as they are this run,
     *        with an attention line
     */
    public function run( string $username, array $leaveAlone = array() ): array {
        // In one go: the whole run in one portion, its place kept in memory only.
        $cursors = new class() implements ReconcileCursorStore {
            private ?array $cursor = null;
            private array $parts   = array();
            public function cursor(): ?array {
                return $this->cursor;
            }
            public function storeCursor( ?array $cursor ): void {
                $this->cursor = $cursor;
                if ( null === $cursor ) {
                    $this->parts = array();
                }
            }
            public function part( int $n ): array {
                return $this->parts[ $n ] ?? array();
            }
            public function storePart( int $n, array $part ): void {
                $this->parts[ $n ] = $part;
            }
        };
        $this->begin( $username, $leaveAlone, $cursors );
        return (array) $this->carryOn( $cursors, static function (): bool {
            return false;
        } );
    }

    /**
     * Starts a daily run that carryOn() does in portions (0.7.6): any run
     * still in progress is forgotten, the new one starts at the first
     * inventory page. Nothing is read or written yet.
     *
     * @param int[] $leaveAlone see run()
     */
    public function begin( string $username, array $leaveAlone, ReconcileCursorStore $cursors ): void {
        $cursors->storeCursor( null );
        $cursors->storeCursor( array(
            'user'    => $username,
            'started' => time(),
            'phase'   => 'inventory', // then 'missing', 'follow' (not after a brake) and 'finish'
            'page'    => 1,           // the inventory page to read next
            'pages'   => 1,           // as Discogs said with the last page read
            'leave'   => array_values( array_unique( array_map( 'intval', $leaveAlone ) ) ),
            'seen'    => array(),     // listing ids the inventory returned so far
            'flags'   => array(),     // RelinkFlagStore flags of this run so far
            'followed' => array(),    // remainder listings followed so far (0.7.7)
            'parts'   => 0,           // parts kept so far (one per inventory page, see keepPart())
            'part'    => 0,           // the part the follow-up does next
            'budget'  => self::PORTION,
            'missing' => null,        // the missing pass's records, once planned
            'at'      => 0,           // the next of those
            'sum'     => array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'relinked' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false, 'missing_left' => 0, 'details' => 0, 'prices' => 0, 'details_left' => 0, 'notes' => 0, 'notes_by_hand' => 0, 'notes_new' => 0, 'notes_left' => 0, 'grades' => 0, 'grades_by_hand' => 0, 'grades_left' => 0, 'shared' => 0, 'capped' => 0 ),
        ) );
    }

    /**
     * The next portion of the run begin() started (0.7.6). A big shop's run
     * does not fit in one background job: past a few minutes Action
     * Scheduler lets other jobs run beside it, and the whole inventory in
     * memory at once can exhaust PHP's memory. So the run goes one piece of
     * work at a time — an inventory page (read and processed before the next
     * is read), the plan of the missing pass, one missing listing, the
     * follow-up of one page — and asks $stop after each piece whether this
     * portion should end there. Every portion does at least one piece. The
     * run's place and what each page leaves for the end of the run (the
     * follow-up, the new listings) are kept in $cursors, so the next portion,
     * in another request, carries on where this one stopped. The rules and
     * their order are those of a run in one go, so the outcome is the same
     * however the run is split: the follow-up still waits for the missing
     * pass and is still skipped after a safety brake, the write budget of the
     * follow-up (PORTION) holds for the whole run, and the summary line is
     * written once, at the end.
     *
     * @param callable():bool $stop true: end this portion after the piece just done
     * @return array|null the summary (see run()) once the run is done, its place forgotten;
     *         null while there is more to do (the place is kept) or when no run is in progress
     */
    public function carryOn( ReconcileCursorStore $cursors, callable $stop ): ?array {
        $cursor = $cursors->cursor();
        if ( null === $cursor ) {
            return null;
        }
        $sum               = (array) $cursor['sum'];
        $this->flags       = (array) $cursor['flags'];
        $this->user        = (string) $cursor['user'];
        $this->followed    = array_map( 'intval', (array) ( $cursor['followed'] ?? array() ) );
        $this->knownFlags  = 'inventory' === $cursor['phase'] && $this->store instanceof RelinkFlagStore ? $this->store->relinkFlags() : null;
        $this->toFollowUp  = array();
        $this->newListings = array();
        do {
            if ( 'finish' === $cursor['phase'] ) {
                return $this->finish( $cursor, $cursors, $sum );
            }
            if ( 'inventory' === $cursor['phase'] ) {
                $this->inventoryPage( $cursor, $cursors, $sum );
            } elseif ( 'missing' === $cursor['phase'] ) {
                $this->missingStep( $cursor, $cursors, $sum );
            } else {
                $this->followStep( $cursor, $cursors, $sum );
            }
        } while ( ! $stop() );
        $this->keepPart( $cursor, $cursors );
        $this->knownFlags   = null;
        $cursor['sum']      = $sum;
        $cursor['flags']    = $this->flags;
        $cursor['followed'] = $this->followed;
        $this->user         = '';
        $cursors->storeCursor( $cursor );
        return null;
    }

    /**
     * Reads one inventory page and applies the rules to its listings; what
     * they leave for the end of the run is kept as a part. After the last
     * page, the flags of this run replace the last run's.
     */
    private function inventoryPage( array &$cursor, ReconcileCursorStore $cursors, array &$sum ): void {
        try {
            $page = $this->client->getUserInventoryPage( (string) $cursor['user'], (int) $cursor['page'] );
        } catch ( NotFoundException $e ) {
            if ( 1 === (int) $cursor['page'] ) {
                throw $e;
            }
            // Listings deleted since the last portion took the last page away: the inventory
            // ends here, and the missing pass reads each linked record that was on it.
            $page = array( 'listings' => array(), 'pages' => (int) $cursor['page'] - 1 );
        }
        $leave = array_flip( (array) $cursor['leave'] );
        $this->confirmRaises = true;
        try {
            foreach ( (array) $page['listings'] as $listing ) {
                $listingId        = (int) ( $listing['id'] ?? 0 );
                $cursor['seen'][] = $listingId;
                if ( isset( $leave[ $listingId ] ) ) {
                    // Its new Discogs sale is not in sales_since: the drop in quantity would
                    // read as open shop sales settled by hand (0.7.6, see the scheduler).
                    $sum['checked']++;
                    $sum['attention']++;
                    $this->log->log( 'RTK-' . $listingId, 'reconcile-attention', sprintf(
                        'a Discogs sale of listing %d could not be applied in the shop first — left as it is until the next run',
                        $listingId
                    ) );
                    continue;
                }
                $this->processListing( $listingId, $listing, $sum );
            }
        } finally {
            $this->confirmRaises = false;
        }
        $this->keepPart( $cursor, $cursors );
        $cursor['pages'] = min( self::INVENTORY_PAGES, max( 1, (int) $page['pages'] ) );
        if ( $cursor['page'] < $cursor['pages'] ) {
            $cursor['page']++;
            return;
        }
        if ( (int) $page['pages'] > self::INVENTORY_PAGES ) {
            // At most INVENTORY_PAGES pages of 100 are read (0.7.6: and the run says so). Linked
            // records further down count as missing in the pass below: say why, not "an API problem".
            $sum['capped'] = max( self::INVENTORY_PAGES * 100, (int) ( $page['items'] ?? 0 ) );
            $this->log->log( '-', 'reconcile-attention', sprintf(
                'your Discogs inventory has %s listings (sold ones included) and RecordToko reads %s of them — a linked record whose listing is not among them counts as missing below and is checked on its own; when there are many, this run stops at the safety brake',
                number_format( $sum['capped'] ),
                number_format( self::INVENTORY_PAGES * 100 )
            ) );
        }
        if ( null !== $this->knownFlags && $this->flags !== $this->knownFlags ) {
            $this->store->storeRelinkFlags( $this->flags );
        }
        $this->knownFlags = null;
        $cursor['phase']  = 'missing';
    }

    /**
     * Keeps what the work so far left for the end of the run (the
     * follow-up, the new listings) as the run's next part, and frees it.
     */
    private function keepPart( array &$cursor, ReconcileCursorStore $cursors ): void {
        if ( array() === $this->toFollowUp && array() === $this->newListings ) {
            return;
        }
        $cursors->storePart( (int) $cursor['parts'], array( 'follow' => $this->toFollowUp, 'new' => $this->newListings ) );
        $cursor['parts']++;
        $this->toFollowUp  = array();
        $this->newListings = array();
    }

    /**
     * The missing pass one piece at a time: first the plan (which linked
     * records the inventory did not return, the safety brake), then one of
     * those records per call. Then the follow-up, or after a brake the end.
     */
    private function missingStep( array &$cursor, ReconcileCursorStore $cursors, array &$sum ): void {
        if ( null === $cursor['missing'] ) {
            $cursor['missing'] = $this->missingPlan( array_fill_keys( (array) $cursor['seen'], true ), $sum );
            $cursor['seen']    = array(); // not needed any more
            $cursor['at']      = 0;
        } elseif ( $cursor['at'] < count( $cursor['missing'] ) ) {
            $this->missingOne( (array) $cursor['missing'][ $cursor['at'] ], $sum );
            $cursor['at']++;
        }
        if ( $cursor['at'] < count( $cursor['missing'] ) ) {
            return;
        }
        $this->keepPart( $cursor, $cursors );
        $cursor['missing'] = array();
        $cursor['phase']   = $sum['brake'] ? 'finish' : 'follow';
    }

    /** The follow-up of one part, with what is left of the run's write budget. */
    private function followStep( array &$cursor, ReconcileCursorStore $cursors, array &$sum ): void {
        if ( $cursor['part'] < $cursor['parts'] ) {
            $budget = (int) $cursor['budget'];
            $this->followUp( (array) ( $cursors->part( (int) $cursor['part'] )['follow'] ?? array() ), $sum, $budget );
            $cursor['budget'] = $budget;
            $cursor['part']++;
        }
        if ( $cursor['part'] >= $cursor['parts'] ) {
            $cursor['phase'] = 'finish';
        }
    }

    /** The end of the run: the new listings of every page for the import, the summary line, the place forgotten. */
    private function finish( array $cursor, ReconcileCursorStore $cursors, array $sum ): array {
        $this->newListings = array();
        $followed          = array_flip( $this->followed );
        for ( $n = 0; $n < (int) $cursor['parts']; $n++ ) {
            foreach ( (array) ( $cursors->part( $n )['new'] ?? array() ) as $listing ) {
                if ( isset( $followed[ (int) ( $listing['id'] ?? 0 ) ] ) ) {
                    continue; // read before its record followed it: the record holds those copies
                }
                $this->newListings[] = $listing;
            }
        }
        $this->user     = '';
        $this->followed = array();
        $cursors->storeCursor( null );
        $this->log->log( '-', 'reconcile', $this->summaryLine( $sum ) );
        return $sum;
    }

    /**
     * Checks one listing right away, with the same rules as the daily run
     * (0.7.6): for a record restored from the trash, whose listing may have
     * sold or been deleted on Discogs meanwhile. Gone on Discogs (404): like
     * the missing pass, stock 0 and the link archived. A listing that cannot
     * be read is left to the daily run, with an attention line. No follow-up
     * (price, notes, details): that is the daily run's.
     */
    public function checkOne( int $listingId ): void {
        $sku = 'RTK-' . $listingId;
        try {
            $listing = $this->client->getListing( $listingId );
        } catch ( NotFoundException $e ) {
            $product  = $this->store->findBySku( $sku );
            $linkedTo = (int) ( $product['listing_id'] ?? 0 );
            if ( $this->owns( $product ) && ( 0 === $linkedTo || $linkedTo === $listingId ) ) {
                $this->gone( $sku, (int) $product['id'], $listingId, (int) ( $product['stock'] ?? 0 ), $this->unmanagedInStock( $product ) );
            }
            return;
        } catch ( \RuntimeException $e ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing %d could not be checked right away (%s) — the daily reconciliation checks it',
                $listingId, $e->getMessage()
            ) );
            return;
        }
        $this->readOne( $listingId, $listing );
    }

    /**
     * The record details of a listing, as RecordToko stores them on the
     * product (0.7.0): media and sleeve condition, catalogue number and
     * release id. "none" is Discogs' way of saying there is no catalogue
     * number.
     *
     * @return array{release_id:int,condition:string,sleeve_condition:string,catno:string}
     */
    public static function recordDetails( array $listing ): array {
        $catno = trim( (string) ( $listing['release']['catalog_number'] ?? '' ) );
        return array(
            'release_id'       => max( 0, (int) ( $listing['release']['id'] ?? 0 ) ),
            'condition'        => trim( (string) ( $listing['condition'] ?? '' ) ),
            'sleeve_condition' => trim( (string) ( $listing['sleeve_condition'] ?? '' ) ),
            'catno'            => 'none' === strtolower( $catno ) ? '' : $catno,
        );
    }

    /**
     * The per-product follow-up after a run without brake (never after a
     * brake: then nothing in the shop changes), in inventory order:
     *   - the listing's Discogs price where it changed, the notes of a
     *     product whose notes RecordToko never adopted, and where the record
     *     is stored and when it was posted (0.7.6): bookkeeping (meta only,
     *     also in practice mode), for every product in every run;
     *   - the record details older products miss (only missing values; see
     *     RecordDetailsStore), not in practice mode;
     *   - the notes, where they differ from the ones RecordToko adopted (see
     *     followNotes());
     *   - the media and sleeve condition, where Discogs says something else
     *     than the shop field (0.8.0, see followGrades());
     *   - the shop price, where the Discogs price changed and the seller
     *     opted in (0.7.6, see shopPriceToFollow()); past the portion the
     *     Discogs price is not stored yet, so the next run follows it. In
     *     practice mode it is stored, and the price the shop price came from
     *     is kept until a run after practice mode follows it.
     * Of the last four, at most PORTION products get a write (or, in practice
     * mode, a "would" line); a product that needs both counts once. Past the
     * portion, what each product still needs is only counted (…_left), never
     * written.
     */
    private function followUp( array $items, array &$sum, int &$budget ): void {
        foreach ( $items as $productId => $item ) {
            $productId = (int) $productId;
            $this->followPrice( $productId, $item['sku'], $item['price'], $sum, $budget );
            if ( null !== ( $item['place'] ?? null ) && $this->store instanceof ListingPlaceStore ) {
                $this->store->followListingPlace( $productId, $item['place']['location'], $item['place']['posted'] );
            }
            $notes = $this->notesToFollow( $productId, $item['notes'] );
            if ( null !== $notes && null === $notes['old'] ) {
                $this->followNotes( $productId, $item['sku'], null, $notes['new'], $sum ); // first round: only recorded
                $notes = null;
            }
            $details = $this->detailsToFill( $productId, $item['details'] );
            $grades  = $this->gradesToFollow( $productId, $item['grades'] ?? null );
            if ( 0 === $details && null === $notes && null === $grades ) {
                continue;
            }
            if ( $budget <= 0 ) {
                $sum['details_left'] += $details > 0 ? 1 : 0;
                $sum['notes_left']   += null !== $notes ? 1 : 0;
                $sum['grades_left']  += null !== $grades ? 1 : 0;
                continue;
            }
            $budget--;
            if ( $details > 0 && $this->store->fillRecordDetails( $productId, $item['details'] ) > 0 ) {
                $sum['details']++;
            }
            if ( null !== $notes ) {
                $this->followNotes( $productId, $item['sku'], $notes['old'], $notes['new'], $sum );
            }
            if ( null !== $grades ) {
                // After the notes: both may change the description, each reads it fresh.
                $this->followGrades( $productId, $item['sku'], ! empty( $item['from_shop'] ), $grades, $sum );
            }
        }
    }

    /**
     * Keeps the Discogs price of one product current, and lets the shop price
     * follow it where the seller opted in (see shopPriceToFollow()). The
     * daily run and a listing read live (followListingPrice()) both do it here.
     *
     * Bookkeeping first, for every product in every run: two meta values, no
     * product save, so it never waits for a portion (a sticker needs the
     * Discogs price now).
     *
     * @param array{price:string,currency:string}|null $price the listing's Discogs price
     */
    private function followPrice( int $productId, string $sku, ?array $price, array &$sum, int &$budget ): void {
        $store  = $this->priceToStore( $productId, $price );
        $follow = $this->shopPriceToFollow( $productId, $price, null !== $store );
        if ( null !== $follow && $budget <= 0 ) {
            // Past the portion (a product save each): the Discogs price is not stored
            // yet either, so the next run sees the change again and follows it then.
            $sum['prices_left'] = (int) ( $sum['prices_left'] ?? 0 ) + 1;
            return;
        }
        if ( null !== $store ) {
            $this->store->storeDiscogsPrice( $productId, $store['price'], $store['currency'] );
            $sum['prices']++;
        }
        if ( null !== $follow ) {
            $budget--;
            $this->followShopPrice( $productId, $sku, $follow, $sum );
        }
    }

    /**
     * The price of one listing that was just read on Discogs (0.7.7): the
     * scan app's check, or a sticker about to be printed. It does what the
     * daily run would do with that price, and nothing else: storing only the
     * Discogs price would hide the change from the daily run, and the shop
     * price would then never follow it. No request of its own; the caller
     * has the listing.
     *
     * Only a listing For Sale, and only the product the daily run would act
     * on for it: the record linked to this listing now.
     *
     * @return bool true when a price was stored or a shop price followed
     */
    public function followListingPrice( int $productId, int $listingId, array $listing ): bool {
        $price = 'For Sale' === (string) ( $listing['status'] ?? '' ) ? DiscogsPrice::fromListing( $listing ) : null;
        if ( null === $price || ( null === $this->priceToStore( $productId, $price ) && ! $this->followWaits( $productId ) ) ) {
            return false; // nothing new, most of the time: no query
        }
        $sku      = 'RTK-' . $listingId;
        $product  = $this->store->findBySku( $sku );
        $linkedTo = (int) ( $product['listing_id'] ?? 0 );
        if ( ! $this->owns( $product ) || (int) $product['id'] !== $productId || ( $linkedTo > 0 && $linkedTo !== $listingId ) ) {
            return false;
        }
        $sum    = array( 'prices' => 0, 'shop_prices' => 0 );
        $budget = 1;
        $this->followPrice( $productId, $sku, $price, $sum, $budget );
        return $sum['prices'] > 0 || $sum['shop_prices'] > 0;
    }

    /**
     * The media and sleeve condition of one listing that was just read on
     * Discogs (0.8.1): the scan app's check, a sale, or a sticker about to be
     * printed. It does what the daily run would do with them (see
     * followGrades()), so the card and the sticker show the grade of now. No
     * request of its own; the caller has the listing.
     *
     * Only a listing that is not sold, only the product the daily run would
     * act on for it (the record linked to this listing now), and not in
     * practice mode: there the daily run already says once a day what would
     * change, a card opened again and again should not. A field the shop has
     * empty is left to the daily run's record details.
     *
     * @return bool true when a grade followed
     */
    public function followListingGrades( int $productId, int $listingId, array $listing ): bool {
        if ( $this->practice || 'Sold' === (string) ( $listing['status'] ?? '' ) ) {
            return false;
        }
        $grades = $this->gradesToFollow( $productId, array_intersect_key( self::recordDetails( $listing ), array( 'condition' => 1, 'sleeve_condition' => 1 ) ) );
        if ( null === $grades ) {
            return false; // nothing new, most of the time: no query
        }
        $sku      = 'RTK-' . $listingId;
        $product  = $this->store->findBySku( $sku );
        $linkedTo = (int) ( $product['listing_id'] ?? 0 );
        if ( ! $this->owns( $product ) || (int) $product['id'] !== $productId || ( $linkedTo > 0 && $linkedTo !== $listingId ) ) {
            return false;
        }
        $sum = array( 'grades' => 0, 'grades_by_hand' => 0 );
        $this->followGrades( $productId, $sku, ! empty( $product['from_shop'] ), $grades, $sum );
        return $sum['grades'] > 0;
    }

    /**
     * Where the record of a listing read live is stored (0.8.2: the scan
     * app's check, a sticker about to be printed, a sale): its Discogs
     * location (and posted moment, when the shop has none) follow as the
     * daily run follows them (followUp()), so a record just put in another
     * crate gets that crate on its sticker. Not in practice mode and not for
     * a sold listing, as followListingGrades(); only the product the daily
     * run would act on for this listing. No request of its own.
     *
     * @return bool true when something was written
     */
    public function followListingPlace( int $productId, int $listingId, array $listing ): bool {
        if ( $this->practice || 'Sold' === (string) ( $listing['status'] ?? '' ) || ! $this->store instanceof ListingPlaceStore ) {
            return false;
        }
        $product  = $this->store->findBySku( 'RTK-' . $listingId );
        $linkedTo = (int) ( $product['listing_id'] ?? 0 );
        if ( ! $this->owns( $product ) || (int) $product['id'] !== $productId || ( $linkedTo > 0 && $linkedTo !== $listingId ) ) {
            return false;
        }
        $place = self::listingPlace( $listing );
        return $this->store->followListingPlace( $productId, $place['location'], $place['posted'] );
    }

    /** Does a price change that practice mode saw wait for this product, with practice mode off now? */
    private function followWaits( int $productId ): bool {
        return ! $this->practice && null !== $this->priceFollow && $this->store instanceof ShopPriceStore && null !== $this->store->priceFollowFrom( $productId );
    }

    /**
     * The shop price a changed Discogs price leads to (0.7.6), for a seller
     * who opted in: the price rule applied to the new Discogs price, the way
     * the import sets it. Only when the Discogs price changed from a known
     * one in the same currency, and only for a shop price the rule leads
     * (not set by hand, not listed from the shop). null: nothing to do.
     *
     * A change practice mode saw waits (see ShopPriceStore::priceFollowFrom()):
     * the Discogs price was kept current, so the change is followed from the
     * price the shop price came from, once a run is out of practice mode.
     * Practice mode logs a change once, when it sees it. A waiting change
     * with nothing left to follow is forgotten.
     *
     * @param array{price:string,currency:string}|null $price   the listing's Discogs price
     * @param bool                                     $changed it differs from the stored one
     * @return array{from:string,to:string,currency:string,shop:string,new:string,waits:bool}|null
     */
    private function shopPriceToFollow( int $productId, ?array $price, bool $changed ): ?array {
        if ( null === $price || null === $this->priceFollow || ! $this->store instanceof ShopPriceStore || ! $this->store instanceof DiscogsPriceStore ) {
            return null;
        }
        $waits = $this->store->priceFollowFrom( $productId );
        if ( ! $changed && ( null === $waits || $this->practice ) ) {
            return null; // no change, or one practice mode logged when it saw it
        }
        $have = $this->store->storedDiscogsPrice( $productId );
        $from = $waits ?? $have;
        $shop = null;
        $new  = null;
        if ( '' !== (string) ( $have['price'] ?? '' ) && (string) ( $from['currency'] ?? '' ) === $price['currency'] ) {
            // Not for the first price kept, nor for another currency: no change to follow.
            $shop = $this->store->ruleLedPrice( $productId );
            $new  = $this->priceFollow->calculate( (float) $price['price'], null );
        }
        if ( null === $shop || null === $new || abs( (float) $shop - $new ) < 0.005 ) {
            if ( null !== $waits ) {
                $this->store->keepPriceFollowFrom( $productId, null );
            }
            return null;
        }
        return array( 'from' => (string) $from['price'], 'to' => $price['price'], 'currency' => $price['currency'], 'shop' => $shop, 'new' => (string) $new, 'waits' => null !== $waits );
    }

    /**
     * Sets the shop price that followUp() found, or in practice mode logs what
     * would happen and keeps the price the shop price came from, so a run
     * after practice mode still follows the change.
     */
    private function followShopPrice( int $productId, string $sku, array $follow, array &$sum ): void {
        if ( ! $this->practice ) {
            $this->store->setShopPrice( $productId, $follow['new'] );
            if ( $follow['waits'] ) {
                $this->store->keepPriceFollowFrom( $productId, null ); // followed: nothing waits any more
            }
        } elseif ( ! $follow['waits'] ) {
            // The change waits from here, for the first run after practice mode.
            $this->store->keepPriceFollowFrom( $productId, array( 'price' => $follow['from'], 'currency' => $follow['currency'] ) );
        }
        $this->log->log( $sku, 'price-update' . ( $this->practice ? ' (practice mode)' : '' ), sprintf(
            'Discogs price %s → %s %s — shop price %.2f → %.2f by the price rule',
            $follow['from'], $follow['to'], $follow['currency'], (float) $follow['shop'], (float) $follow['new']
        ) );
        $sum['shop_prices'] = (int) ( $sum['shop_prices'] ?? 0 ) + 1;
    }

    /**
     * Where a listing's record is stored (the seller's private location on
     * Discogs) and when the listing was posted (0.7.6), as the import keeps
     * them. null: the listing does not say; a posted moment counts only
     * with its time zone (without it the moment is unknown).
     *
     * @return array{location:?string,posted:?string}
     */
    private static function listingPlace( array $listing ): array {
        $posted = isset( $listing['posted'] ) && is_string( $listing['posted'] ) ? trim( $listing['posted'] ) : '';
        return array(
            'location' => isset( $listing['location'] ) && is_scalar( $listing['location'] ) ? trim( (string) $listing['location'] ) : null,
            'posted'   => preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $posted ) ? $posted : null,
        );
    }

    /**
     * The notes the follow-up would act on for a product, or null when
     * there is nothing to do: no notes to follow, or the same as adopted.
     *
     * @return array{old:?string,new:string}|null old null: never adopted (first round)
     */
    private function notesToFollow( int $productId, ?string $notes ): ?array {
        if ( null === $notes || ! $this->store instanceof NotesStore ) {
            return null;
        }
        $old = $this->store->adoptedNotes( $productId );
        if ( null !== $old && NotesLine::same( $old, $notes ) ) {
            return null;
        }
        return array( 'old' => $old, 'new' => $notes );
    }

    /**
     * Lets the Notes line of one product follow its notes on Discogs.
     *
     *   - Never adopted (first round): only the notes are recorded; the
     *     description is left as it is.
     *   - Description still as RecordToko left it: only the Notes segment is
     *     replaced, added or removed (NotesLine::follow()), then the notes
     *     are recorded. Practice mode writes neither and logs what would
     *     happen, so the change is still there when practice mode is off.
     *   - Edited by the seller: the description stays theirs; one log line,
     *     and the new notes are recorded so the same change is not logged
     *     again every day. Nothing is held back here, so the line is the
     *     same in practice mode. The same happens to a line that still shows
     *     notes from before an earlier change (the first round only records
     *     the notes), so the log line does not blame the seller.
     */
    private function followNotes( int $productId, string $sku, ?string $old, string $new, array &$sum ): void {
        if ( null === $old ) {
            $this->store->storeNotes( $productId, $new );
            $sum['notes_new']++;
            return;
        }
        $description = NotesLine::follow( $this->store->productDescription( $productId ), $old, $new );
        if ( null === $description ) {
            $this->log->log( $sku, 'notes-attention', 'notes changed on Discogs, but the Notes line in the shop description does not match the last notes RecordToko knew (edited in the shop, or not updated since an earlier change) — left as it is' );
            $this->store->storeNotes( $productId, $new );
            $sum['notes_by_hand']++;
            return;
        }
        if ( ! $this->practice ) {
            // Description first: should the notes not get recorded, the next run finds the
            // new segment and logs it instead of writing anything twice.
            $this->store->storeDescription( $productId, $description );
            $this->store->storeNotes( $productId, $new );
        }
        if ( '' === trim( $old ) ) {
            $detail = sprintf( 'notes added on Discogs — Notes line added to the shop description ("%s")', $new );
        } elseif ( '' === trim( $new ) ) {
            $detail = sprintf( 'notes removed on Discogs — Notes line removed from the shop description (was "%s")', $old );
        } else {
            $detail = sprintf( 'notes changed on Discogs — Notes line in the shop description updated (was "%s", now "%s")', $old, $new );
        }
        $this->log->log( $sku, 'notes-update' . ( $this->practice ? ' (practice mode)' : '' ), $detail );
        $sum['notes']++;
    }

    /**
     * The grades the follow-up would let follow Discogs (0.8.0), or null:
     * only a field the shop has, that Discogs has too and words differently.
     * An empty field is filled by the record details instead (no text, no
     * log line), in the same run: its Discogs grade is in 'new' too, as the
     * grade the text may show when the other one follows. An empty grade on
     * Discogs never clears one.
     *
     * @param array{condition:string,sleeve_condition:string}|null $grades the listing's grades (null: sold)
     * @return array{old:array{condition:string,sleeve_condition:string},new:array{condition:string,sleeve_condition:string},fields:string[]}|null
     */
    private function gradesToFollow( int $productId, ?array $grades ): ?array {
        if ( null === $grades || ! $this->store instanceof GradesStore ) {
            return null;
        }
        $old    = $this->store->productGrades( $productId );
        $new    = $old;
        $fields = array();
        foreach ( array( 'condition', 'sleeve_condition' ) as $field ) {
            $discogs = trim( (string) ( $grades[ $field ] ?? '' ) );
            if ( '' === $discogs ) {
                continue;
            }
            if ( '' === $old[ $field ] ) {
                $new[ $field ] = $discogs; // filled by the record details in this run
            } elseif ( DescriptionText::squash( $old[ $field ] ) !== DescriptionText::squash( $discogs ) ) {
                $new[ $field ] = $discogs;
                $fields[]      = $field;
            }
        }
        return array() !== $fields ? array( 'old' => $old, 'new' => $new, 'fields' => $fields ) : null;
    }

    /**
     * Lets the media and sleeve condition of one product follow Discogs
     * (0.8.0): the field, and for a record an import described, each grade
     * line in the description and the short description — each on its own,
     * and only where it still reads as RecordToko wrote it (GradeLine): the
     * previous grade, or for a record imported without a sleeve grade (the
     * field filled since) an empty Sleeve line and the media grade alone as
     * short description — only both together, as one of them alone is the
     * seller's doing; both then get the sleeve grade in the same run.
     * Text that already reads the new grade needs nothing (only the field was
     * typed over in the shop, or an earlier run stopped after the text), nor
     * does text that shows no grade (no such line, an empty short
     * description). Text that reads something else (edited in the shop, or
     * not updated since an earlier change) stays as it is: one log line, and
     * the field still follows, so the same change is not logged again. A record listed from the shop has its own text:
     * only the field follows. Practice mode writes nothing and logs what
     * would happen, so the change is still there when practice mode is off.
     * Nothing goes to Discogs.
     *
     * @param array{old:array{condition:string,sleeve_condition:string},new:array{condition:string,sleeve_condition:string},fields:string[]} $grades
     */
    private function followGrades( int $productId, string $sku, bool $fromShop, array $grades, array &$sum ): void {
        $old    = $grades['old'];
        $new    = $grades['new'];
        $byHand = false;
        // What the text may show for a field the shop had empty: the grade the record details fill in now.
        $was = array();
        foreach ( $old as $field => $grade ) {
            $was[ $field ] = '' !== $grade ? $grade : $new[ $field ];
        }
        $description = null;
        $short       = null;
        if ( ! $fromShop ) {
            $now         = $this->store->productDescription( $productId );
            $description = $now;
            $shortNow    = $this->store->productShortDescription( $productId );
            // Imported without a sleeve grade: the import left the Sleeve line empty and wrote the
            // media grade alone ("media /" before 0.8.0). Both together, or it is the seller's text.
            // That media grade is the previous one, or already the new one (only the field was typed over).
            $shortMedia = null;
            foreach ( array( $was['condition'], $new['condition'] ) as $media ) {
                if ( null === $shortMedia && GradeLine::readsShort( $shortNow, $media, '' ) ) {
                    $shortMedia = $media;
                }
            }
            $noSleeve = null !== $shortMedia && GradeLine::hasEmptyLine( $now, GradeLine::SLEEVE );
            foreach ( $grades['fields'] as $field ) {
                $label = 'condition' === $field ? GradeLine::MEDIA : GradeLine::SLEEVE;
                // Nothing to do where the text already reads the new grade (only the shop field
                // was off, typed in the shop) or shows no such line at all.
                if ( ! GradeLine::hasLine( $description, $label ) || GradeLine::reads( $description, $label, $new[ $field ] ) ) {
                    continue;
                }
                // Each line on its own: one that reads something else stays, the other still follows.
                $next = GradeLine::follow( $description, $label, $old[ $field ], $new[ $field ] );
                if ( null === $next && $noSleeve && 'sleeve_condition' === $field ) {
                    $next = GradeLine::follow( $description, $label, '', $new[ $field ] );
                }
                if ( null === $next ) {
                    $byHand = true;
                } else {
                    $description = $next;
                }
            }
            // Imported without a sleeve grade, the sleeve unchanged: the short description gets the
            // grade the field has below, so the empty Sleeve line gets it too — both stay in step.
            if ( $noSleeve && '' !== $new['sleeve_condition'] && ! in_array( 'sleeve_condition', $grades['fields'], true ) ) {
                $description = GradeLine::follow( $description, GradeLine::SLEEVE, '', $new['sleeve_condition'] ) ?? $description;
            }
            $description = $description !== $now ? $description : null;
            if ( '' !== trim( $shortNow ) && ! GradeLine::readsShort( $shortNow, $new['condition'], $new['sleeve_condition'] ) ) {
                $short  = $noSleeve
                    ? GradeLine::followShort( $shortNow, $shortMedia, '', $new['condition'], $new['sleeve_condition'] )
                    : GradeLine::followShort( $shortNow, $was['condition'], $was['sleeve_condition'], $new['condition'], $new['sleeve_condition'] );
                $byHand = $byHand || null === $short;
                $short  = $short !== $shortNow ? $short : null;
            }
        }
        if ( ! $this->practice ) {
            // The text first, then the field: should the field not get written, the next run
            // finds the text already reading the new grade and only writes the field.
            if ( null !== $description ) {
                $this->store->storeDescription( $productId, $description );
            }
            if ( null !== $short ) {
                $this->store->storeShortDescription( $productId, $short );
            }
            $this->store->storeGrades( $productId, $new['condition'], $new['sleeve_condition'] );
        }
        $details = array();
        foreach ( $grades['fields'] as $field ) {
            $details[] = sprintf(
                '%s follows Discogs — shop updated (was "%s", now "%s")',
                'condition' === $field ? 'media condition' : 'sleeve condition',
                $old[ $field ],
                $new[ $field ]
            );
        }
        $detail = implode( '; ', $details ) . ( $byHand ? ' — the media/sleeve condition in the shop text does not read the previous grade (edited in the shop, or not updated since an earlier change), that text is left as it is' : '' );
        $this->log->log( $sku, 'grade-update' . ( $this->practice ? ' (practice mode)' : '' ), $detail );
        $sum['grades']++;
        $sum['grades_by_hand'] += $byHand ? 1 : 0;
    }

    /** How many record details the follow-up would add to a product (0 = none, or not now). */
    private function detailsToFill( int $productId, array $details ): int {
        if ( $this->practice || ! $this->store instanceof RecordDetailsStore ) {
            return 0;
        }
        if ( $this->store instanceof RecordDetailsCheck ) {
            return $this->store->missingRecordDetails( $productId, $details );
        }
        // A store that cannot tell: any usable detail may be missing (fillRecordDetails() adds only those).
        return count( array_filter( $details ) );
    }

    /**
     * The Discogs price the follow-up would store for a product, or null
     * when it has none to keep or the stored one is the same.
     *
     * @param array{price:string,currency:string}|null $price
     */
    private function priceToStore( int $productId, ?array $price ): ?array {
        if ( null === $price || ! $this->store instanceof DiscogsPriceStore ) {
            return null;
        }
        $have = $this->store->storedDiscogsPrice( $productId );
        if ( (string) ( $have['price'] ?? '' ) === $price['price'] && (string) ( $have['currency'] ?? '' ) === $price['currency'] ) {
            return null;
        }
        return $price;
    }

    /**
     * For Sale listings the last run() found in the inventory that no product
     * in the shop knows: candidates for the automatic import of new listings.
     * Listings whose SKU belongs to a product RecordToko does not manage are
     * left out, like everywhere else.
     *
     * @return array<int,array> raw inventory listing objects, in inventory order
     */
    public function newListings(): array {
        return $this->newListings;
    }

    /**
     * Applies the reconcile rules to one listing, whether it came from the
     * inventory or from a one-by-one getListing() in the missing pass.
     *
     * @param array $listing raw listing object: status, quantity (id not needed)
     * @param array $sum     running totals, updated in place
     */
    private function processListing( int $listingId, array $listing, array &$sum ): void {
        $sum['checked']++;
        $status  = (string) ( $listing['status'] ?? '' );
        $qty     = isset( $listing['quantity'] ) ? (int) $listing['quantity'] : 1;
        $sku     = 'RTK-' . $listingId;
        $product = $this->store->findBySku( $sku );
        if ( 'For Sale' === $status && $listingId > 0 && ! $this->owns( $product ) ) {
            $relink = $this->relinkCancelledSale( $sku, $listingId, $qty, $sum );
            if ( 'flagged' === $relink ) {
                return;
            }
            if ( 'linked' === $relink ) {
                $product = $this->store->findBySku( $sku );
            }
        }
        if ( ! $this->owns( $product ) ) {
            $sum['unknown']++; // summarised at the end, not logged per item
            if ( null === $product && 'For Sale' === $status && $listingId > 0 ) {
                $this->newListings[] = $listing;
            }
            return;
        }
        // A record relisted under a new listing keeps its old RTK-{old id} SKU, so the
        // old (Sold) listing still finds it by SKU. That product belongs to its current
        // listing now: acting on the old one would zero it and archive the new link.
        $linkedTo = (int) ( $product['listing_id'] ?? 0 );
        if ( $linkedTo > 0 && $linkedTo !== $listingId ) {
            if ( 'For Sale' === $status && $this->store instanceof ListingSplitStore && $this->store->followedOnFrom( (int) $product['id'], $listingId ) ) {
                $this->splitBackForSale( $sku, $listingId, (int) $product['id'], $linkedTo, $sum );
                return;
            }
            $sum['unknown']++;
            return;
        }
        $productId  = (int) $product['id'];
        $this->toFollowUp[ $productId ] = array(
            'sku'     => $sku,
            'details' => self::recordDetails( $listing ),
            'price'   => 'Sold' !== $status ? DiscogsPrice::fromListing( $listing ) : null,
            // Notes only for a record whose description an import wrote, while its link
            // lasts, and only when the data carries them (absent is not empty).
            'notes'   => 'Sold' !== $status && empty( $product['from_shop'] ) && isset( $listing['comments'] ) && is_scalar( $listing['comments'] )
                ? NotesText::typed( (string) $listing['comments'] ) : null,
            // Where the record is stored and when it was posted, for the scan app (0.7.6).
            'place'   => 'Sold' !== $status ? self::listingPlace( $listing ) : null,
            // The media and sleeve condition follow Discogs while the listing is not sold
            // (0.8.0); the text only for a record an import described.
            'grades'    => 'Sold' !== $status ? array_intersect_key( self::recordDetails( $listing ), array( 'condition' => 1, 'sleeve_condition' => 1 ) ) : null,
            'from_shop' => ! empty( $product['from_shop'] ),
        );
        $stock      = (int) ( $product['stock'] ?? 0 );
        $posted     = isset( $listing['posted'] ) && '' !== (string) $listing['posted'] ? (string) $listing['posted'] : null;
        $pending    = max( 0, (int) ( $product['pending'] ?? 0 ) );
        $lastQty    = max( 0, (int) ( $product['last_qty'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $product['sales_since'] ?? 0 ) );
        if ( 'Sold' !== $status ) {
            $pending = $this->unseenStockChange( $sku, $productId, $product, $stock, $pending, $lastQty, $posted, $sum );
            if ( $this->store instanceof ListingStatusStore ) {
                // For the Sync tab only (0.7.6): an open shop sale on an offline listing needs no action.
                $this->store->setListingOffline( $productId, 'For Sale' === $status ? '' : $status );
            }
        }

        if ( 'Sold' === $status ) {
            // A split of this listing the order check could not settle (0.7.7): the copies
            // left are on another listing, and the record follows that one instead.
            $rest = null !== $this->splits ? $this->splits->beforeDetach( $listingId, $listing, $this->user ) : null;
            if ( is_int( $rest ) ) {
                $this->followed[] = $rest;
                unset( $this->toFollowUp[ $productId ] );
                return;
            }
            if ( ListingSplitFollower::LATER === $rest ) {
                // Sold after the last order check, its copies moved to another listing:
                // the order check books the sale and follows the record there.
                unset( $this->toFollowUp[ $productId ] );
                return;
            }
            if ( $this->keepsOwnCopies( $product, $lastQty, $stock ) ) {
                $this->soldWithOwnCopies( $sku, $productId, $listingId, $stock, $salesSince, $sum );
                return;
            }
            if ( $stock > 0 || $this->unmanagedInStock( $product ) ) {
                $this->fix( $sku, $productId, 0, 'Discogs listing sold out — stock set to 0' );
                $sum['fixed']++;
            }
            $this->detach( $sku, $productId, sprintf(
                'listing %d is sold on Discogs — link archived; the record can be listed again when stock returns',
                $listingId
            ) );
            $sum['detached']++;
            return;
        }

        if ( 'For Sale' === $status ) {
            $this->endReview( $sku, $productId, $product );
            if ( 0 === $lastQty ) {
                $this->firstRead( $sku, $productId, $product, $qty, $stock, $pending, $posted, $sum );
                return;
            }
            list( $newPending, $late, $absorbed ) = $this->settled( $product, $pending, $lastQty, $qty, $salesSince );
            $target = max( 0, $qty - $newPending );
            if ( 0 === $target && $stock < 0 ) {
                // Sold once more than there were copies in the shop (by scan, while a webshop
                // customer was paying; 0.7.7). Sold out either way, and at 0 the seller cancelling
                // one of those sales would put a record that is gone back in stock.
                $target = $stock;
            }
            if ( $target > $stock && $this->confirmRaises && ! $this->mayNotRaise( $product, $stock, $target ) ) {
                $this->confirmRaise( $sku, $listingId, $qty, $stock, $target, $sum );
                return;
            }
            if ( $stock !== $target && ! $this->mayNotRaise( $product, $stock, $target ) ) {
                $this->fix( $sku, $productId, $target, sprintf(
                    'Discogs %d, %s → stock %d (was %d)',
                    $qty, $this->removals( $newPending ), $target, $stock
                ) );
                $sum['fixed']++;
            } elseif ( $stock === $target && $target > 0 ) {
                // The stock is right already (a cancelled order brought the copy back): an
                // import draft is published all the same (0.7.6).
                $this->publishImportDraft( $sku, $productId );
            }
            $this->store->updateSyncState( $productId, $this->withAbsorbed( $product, array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 ), $absorbed ) );
            $this->logLate( $sku, $late, $newPending, $sum );
            $sum['shop_sold_open'] += $newPending;
            return;
        }

        if ( $this->offlineMeansSoldOut && in_array( $status, self::OFFLINE_STATUSES, true ) && empty( $product['in_review'] ) ) {
            // Not for sale on Discogs = not for sale in the shop. The listing still exists, so
            // the link stays. last_qty keeps N as read (NOT 0: 0 means "first read", which would
            // take the empty shop as truth); pending only follows a drop in N, as on a listing
            // for sale (see offlineBookkeeping()). When the listing comes back
            // For Sale, the target max(0, N − pending) brings the copies back through the rule
            // above. A Draft set by the plugin's own push already has stock 0 → nothing to fix.
            // A Draft created from the shop for review (in_review) is skipped here: that record
            // is for sale in the shop and was never for sale on Discogs, so "offline" says
            // nothing about a sale — it falls through to the attention rule below.
            $this->offlineBookkeeping( $sku, $productId, $product, $status, $qty, $stock, $pending, $lastQty, $posted, $sum );
            if ( $stock > 0 || $this->unmanagedInStock( $product ) ) {
                $this->fix( $sku, $productId, 0, sprintf(
                    'listing is %s on Discogs — stock set to 0 (offline listings count as sold out)',
                    $status
                ) );
                $sum['fixed']++;
            }
            return;
        }

        // Draft/Expired/Deleted/Suspended/Violation with shop stock: never touch, only flag.
        if ( $stock > 0 ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing status is "%s" on Discogs while shop stock is %d — no automatic action taken',
                $status, $stock
            ) );
            $sum['attention']++;
        }
        $this->offlineBookkeeping( $sku, $productId, $product, $status, $qty, $stock, $pending, $lastQty, $posted, $sum, true );
    }

    /**
     * A raise of the shop stock read from the inventory (0.7.6): the rows
     * were downloaded minutes before, and a shop sale pushed meanwhile may
     * have settled its pending already — the stale row would put the sold
     * copy back. Raises are rare, so the listing is read again and the rules
     * run once more on what Discogs says now. Not readable: nothing changes
     * this run (the next run reads it again); a hard rate limit aborts the
     * run, as everywhere.
     */
    private function confirmRaise( string $sku, int $listingId, int $qty, int $stock, int $target, array &$sum ): void {
        $this->confirmRaises = false;
        try {
            $fresh = $this->client->getListing( $listingId );
            $sum['checked']--; // the same listing, checked once
            $this->processListing( $listingId, $fresh, $sum );
        } catch ( RateLimitedException $e ) {
            throw $e;
        } catch ( \RuntimeException $e ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'Discogs %d would raise the stock from %d to %d, but the listing could not be read again to confirm it (%s) — left as it is until the next run',
                $qty, $stock, $target, $e->getMessage()
            ) );
            $sum['attention']++;
        } finally {
            $this->confirmRaises = true;
        }
    }

    /**
     * A shop stock that changed where no door of the order listener saw it
     * (0.7.6): while RecordToko was inactive (a shop order, a sale at home set
     * by hand), or a stock write by another plugin past WooCommerce (a raw
     * _stock meta or SQL write). The listener keeps the stock as it last saw
     * it (shop_stock_seen) with every change it sees, and every RecordToko
     * write moves it too, so a different stock now is such a change. Without
     * this the rules below put a sold copy back in the shop.
     *
     *   - Fewer copies: booked like a hand edit — pending goes up by the
     *     difference, so they stay sold and the "unreflected shop sales"
     *     reminder asks the seller to take them off Discogs. Nothing is
     *     pushed to Discogs from here. Shop order lines never booked (a
     *     shop order of the gap) are marked after that, as the first read
     *     does, so saving such an order again later books nothing twice.
     *   - More copies: not booked. Only a hand edit the listener sees may
     *     settle an open shop sale; the usual rules decide the stock.
     * Either way the stock as seen moves on and a reconcile-attention line
     * says what happened. Bookkeeping, so also in practice mode. Left alone:
     * a record whose stock as seen is unknown (no RecordToko write since
     * 0.5.0) and one whose stock is not managed (it always reads 0). A
     * listing never read (last_qty 0) is left to the first read, which counts
     * the drop as evidence next to the shop orders (see evidence()).
     *
     * @return int pending after the booking
     */
    private function unseenStockChange( string $sku, int $productId, array $product, int $stock, int $pending, int $lastQty, ?string $posted, array &$sum ): int {
        $seen = $product['shop_stock_seen'] ?? null;
        if ( 0 === $lastQty || null === $seen || $this->unmanaged( $product ) || (int) $seen === $stock ) {
            return $pending;
        }
        $seen    = (int) $seen;
        $removed = $seen - $stock;
        $why     = sprintf( 'shop stock went %s from %d to %d without RecordToko seeing it (a sale or an edit while RecordToko was inactive, or a stock write by another plugin past WooCommerce)', $removed > 0 ? 'down' : 'up', $seen, $stock );
        $fields  = array( 'shop_stock_seen' => $stock );
        if ( $removed > 0 ) {
            $pending           = $pending + $removed;
            $fields['pending'] = $pending;
            $why              .= ' — booked like a hand edit: ' . $this->removals( $pending ) . '; lower the quantity or take the listing offline on Discogs';
        } else {
            $why .= ' — not booked: shop sales still open on Discogs stay open; if copies really came back, set the stock again by hand';
        }
        $this->store->updateSyncState( $productId, $fields );
        if ( $removed > 0 && $this->store->unbookedShopSales( $productId, $posted ) > 0 ) {
            // A shop order of the gap is booked now: marked, so saving it again later
            // (processing → completed) books and pushes nothing a second time.
            $this->store->markShopSalesBooked( $productId, $posted );
        }
        $this->log->log( $sku, 'reconcile-attention', $why );
        $sum['attention']++;
        return $pending;
    }

    /**
     * Copies that left the shop since the order listener last saw its stock,
     * where none of its doors saw them go (see unseenStockChange()). 0 when
     * the stock as seen is unknown or the stock is not managed.
     */
    private function unseenDrop( array $product, int $stock ): int {
        $seen = $product['shop_stock_seen'] ?? null;
        if ( null === $seen || $this->unmanaged( $product ) ) {
            return 0;
        }
        return max( 0, (int) $seen - $stock );
    }

    /**
     * $fields plus the stock as seen moved on to $stock, when that is known
     * and differs: a first read counts an unseen drop as evidence, so the next
     * read must not book it again.
     */
    private function withStockSeen( array $product, array $fields, int $stock ): array {
        $seen = $product['shop_stock_seen'] ?? null;
        if ( null !== $seen && ! $this->unmanaged( $product ) && (int) $seen !== $stock ) {
            $fields['shop_stock_seen'] = $stock;
        }
        return $fields;
    }

    /**
     * The open shop-side removals of a listing read before, after this read.
     *
     * A drop in N that the Discogs sales applied since the last read
     * (sales_since) do not explain means the seller applied open shop sales
     * on Discogs by hand: pending goes down by it. What that took off pending
     * is remembered (absorbed) until the next read, because the drop can also
     * be a Discogs sale the order poll had not brought in yet (0.7.6): the
     * poll then applies it later — the stock goes down once more — and the
     * next read finds a Discogs sale without a drop of its own. Such a sale
     * gives back what the last read took off pending, so the shop sale is open
     * on Discogs again and the copy does not come back in the shop. Without
     * open shop sales nothing is absorbed: the read lowered the stock for the
     * drop, the late sale lowers it once more, and the next read brings the
     * shop back to N as always.
     *
     * @return array{0:int,1:int,2:int} the new pending, of which given back
     *         (late Discogs sales), and the part of the drop taken off pending now
     */
    private function settled( array $product, int $pending, int $lastQty, int $qty, int $salesSince ): array {
        $drop    = $lastQty - $qty;
        $late    = min( max( 0, (int) ( $product['absorbed'] ?? 0 ) ), max( 0, $salesSince - max( 0, $drop ) ) );
        $pending += $late;
        $newPending = max( 0, $pending - max( 0, $drop - $salesSince ) );
        return array( $newPending, $late, $pending - $newPending );
    }

    /** $fields plus what this read took off pending — only when there is something to remember or to forget. */
    private function withAbsorbed( array $product, array $fields, int $absorbed ): array {
        if ( $absorbed > 0 || (int) ( $product['absorbed'] ?? 0 ) > 0 ) {
            $fields['absorbed'] = $absorbed;
        }
        return $fields;
    }

    /** The log line for Discogs sales that gave a shop sale back (see settled()). */
    private function logLate( string $sku, int $late, int $open, array &$sum ): void {
        if ( $late <= 0 ) {
            return;
        }
        $this->log->log( $sku, 'reconcile-attention', sprintf(
            '%d Discogs sale%s came in after the last reconciliation had counted the same drop in quantity as %s settled on Discogs — %s open again',
            $late, 1 === $late ? '' : 's', 1 === $late ? 'a shop sale' : 'shop sales', $this->removals( $open )
        ) );
        $sum['attention']++;
    }

    /**
     * Applies the rules to one listing just read with getListing(), outside
     * the daily run. The order listener uses it to do a listing's first read
     * right before it pushes a shop sale for a listing it never read: the
     * push then works from the evidence-based pending and the real number
     * of copies, and the first read does not happen later on top of it.
     */
    public function readOne( int $listingId, array $listing ): void {
        $sum = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'relinked' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false );
        $this->processListing( $listingId, $listing, $sum );
    }

    /**
     * Bookkeeping for a listing that is offline on Discogs: the quantity as
     * read, and on the first sighting the evidence-based pending. On a
     * listing read before, a drop in N settles open shop sales the way the
     * For Sale rule does (settled(), 0.7.6): the seller may lower the
     * quantity while the listing is offline, and last_qty moving on would
     * otherwise lose that drop. Stored before any stock is touched, and the
     * counted order lines are marked only after that, so an interruption
     * never loses evidence.
     *
     * $stockKept: the shop stock is left as it is (not set to 0 by the
     * offline rule). Then a record listed from the shop whose listing holds
     * fewer copies than the shop (typically the Draft the List tab made, under
     * review) is not recorded as read: the first read once it is For Sale
     * keeps the shop's extra copies. Only new shop-side removals are stored,
     * as sold from those extra copies (see firstRead()).
     */
    private function offlineBookkeeping( string $sku, int $productId, array $product, string $status, int $qty, int $stock, int $pending, int $lastQty, ?string $posted, array &$sum, bool $stockKept = false ): void {
        $fields = array( 'last_qty' => $qty, 'sales_since' => 0 );
        $orders = 0;
        $late   = 0;
        if ( 0 < $lastQty ) {
            // Read before: a drop in N settles open shop sales as on a listing for sale
            // (the seller lowered the quantity while it was offline), and a late Discogs
            // sale gives back what the last read took for one (0.7.6). last_qty moves on
            // here, so what is not settled now is lost for the next read.
            $salesSince = max( 0, (int) ( $product['sales_since'] ?? 0 ) );
            list( $newPending, $late, $absorbed ) = $this->settled( $product, $pending, $lastQty, $qty, $salesSince );
            if ( $newPending !== $pending ) {
                $fields['pending'] = $newPending;
            }
            $fields = $this->withAbsorbed( $product, $fields, $absorbed );
        } else {
            list( $fields['pending'], $orders, $removals, $unread ) = $this->firstSightingOffline( $sku, $productId, $product, $status, $qty, $stock, $pending, $posted, $stockKept );
            $extra = $this->extraSold( $product );
            if ( $unread ) {
                $fields = $removals > 0 ? array( 'pending' => 0, 'extra_sold' => $extra + $removals ) : array();
            } elseif ( $extra > 0 ) {
                $fields['extra_sold'] = 0; // read now: they are counted in pending
            }
            if ( array() !== $fields ) {
                $fields = $this->withStockSeen( $product, $fields, $stock );
            }
        }
        if ( array() === $fields ) {
            return;
        }
        $this->store->updateSyncState( $productId, $fields );
        if ( $orders > 0 ) {
            $this->store->markShopSalesBooked( $productId, $posted );
        }
        $this->logLate( $sku, $late, (int) ( $fields['pending'] ?? $pending ), $sum );
    }

    /**
     * First read of a For Sale listing (last_qty 0: never read — typically a
     * record imported by a version before 0.5.0, which always put exactly one
     * copy in the shop, whatever the Discogs quantity).
     *
     * A lower shop stock is NOT evidence of a sale: 1 copy in the shop next
     * to 5 on Discogs is the old one-copy import, not 4 sales. Pending is
     * built from evidence only (see evidence()). The stock then follows
     * Discogs, N − pending, up or down. Sold is sold: every piece of
     * evidence stays pending, so those copies never return.
     *
     * A record listed from the shop (0.7.1): the listing's copies are some of
     * the shop's, so only the removals that left the shop with fewer copies
     * than Discogs holds are pending (openOnDiscogs()); while the shop still
     * holds more, its stock stays and the listing stays unread. The removals
     * taken from the extra copies meanwhile are kept as extra_sold and count
     * again at the read: a quantity raised past the shop's count later (to
     * the number of copies at listing time, say) does not bring them back.
     */
    private function firstRead( string $sku, int $productId, array $product, int $qty, int $stock, int $pending, ?string $posted, array &$sum ): void {
        list( $removals, $orders, $byHand, $unseen ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
        $extra      = $this->extraSold( $product );
        $newPending = $this->openOnDiscogs( $product, $removals + $extra, $qty, $stock );
        $target     = max( 0, $qty - $newPending );
        // A listing made from the shop always starts with one copy on Discogs. With
        // more copies in the shop than that, the shop is right and Discogs is behind:
        // keep the shop stock, ask to raise the quantity on Discogs, and read again
        // next time (last_qty stays 0). Shop-side removals so far came from the copies
        // Discogs never held, so none is open there and a push has nothing to lower.
        if ( $this->shopAhead( $product, $newPending, $qty, $stock ) ) {
            if ( $removals > 0 ) {
                // Bookkeeping first, then mark the counted order lines (see below).
                $this->store->updateSyncState( $productId, $this->withStockSeen( $product, array( 'pending' => 0, 'extra_sold' => $extra + $removals ), $stock ) );
                if ( $orders > 0 ) {
                    $this->store->markShopSalesBooked( $productId, $posted );
                }
            }
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listed from the shop with %d copies, Discogs holds %d — raise the quantity on Discogs; the shop keeps %d until then',
                $stock, $qty, $stock
            ) . ( $removals > 0 ? ' (' . $this->fromExtraCopies( $removals, $removals ) . ': nothing to change there)' : '' ) );
            $sum['attention']++;
            return;
        }
        // Bookkeeping first, then mark the counted order lines, then the stock:
        // whatever interrupts the run, no evidence is lost and nothing counts twice.
        $state = array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 );
        if ( $extra > 0 ) {
            $state['extra_sold'] = 0; // counted in pending from here on
        }
        $this->store->updateSyncState( $productId, $this->withStockSeen( $product, $state, $stock ) );
        if ( $orders > 0 ) {
            $this->store->markShopSalesBooked( $productId, $posted );
        }
        $removals += $extra;
        $detail = sprintf(
            'first read: Discogs %d, shop %d, %s → stock %d',
            $qty, $stock, $this->firstReadWhy( $newPending, $removals, $orders, $byHand, $unseen ), $target
        );
        if ( $this->mayNotRaise( $product, $stock, $target ) ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'stock is not managed in WooCommerce for this record, so the shop cannot follow Discogs (%d) — turn on stock management on the product', $qty
            ) );
        } elseif ( $target !== $stock ) {
            $this->fix( $sku, $productId, $target, $detail . sprintf( ' (was %d)', $stock ), 'reconcile-init' );
            $sum['fixed']++;
        } elseif ( $removals > 0 ) {
            $this->log->log( $sku, 'reconcile-init', $detail );
        }
        if ( $target === $stock && $target > 0 ) {
            $this->publishImportDraft( $sku, $productId ); // the stock is right already: no fix() to do it
        }
        $sum['shop_sold_open'] += $newPending;
    }

    /**
     * Shop-side removals of a record listed from the shop that are open on
     * Discogs (0.7.1). Such a listing starts with one copy, often fewer than
     * the shop holds: the copies on Discogs are some of the shop's. Removals
     * (shop sales, hand edits, old orders) first take the copies Discogs never
     * held; only those that leave the shop with fewer copies than the listing
     * holds are open there. The shop stock already went down for every one of
     * them, so nothing sold comes back. Any other record (and one whose stock
     * is not managed, which reads 0): all removals are open.
     */
    private function openOnDiscogs( array $product, int $removals, int $qty, int $stock ): int {
        if ( empty( $product['from_shop'] ) || $this->unmanaged( $product ) ) {
            return $removals;
        }
        return min( $removals, max( 0, $qty - $stock ) );
    }

    /**
     * Shop-side removals of a record listed from the shop that its extra
     * copies took while the listing was unread (0.7.1, see firstRead()). Only
     * where openOnDiscogs() tells such removals apart; 0 for any other record.
     */
    private function extraSold( array $product ): int {
        if ( empty( $product['from_shop'] ) || $this->unmanaged( $product ) ) {
            return 0;
        }
        return max( 0, (int) ( $product['extra_sold'] ?? 0 ) );
    }

    /**
     * A record listed from the shop whose listing was never read (0.7.3): the
     * shop held more copies than the listing the whole time (see firstRead()),
     * so what the shop holds when the listing sells out are copies Discogs
     * never had. A read listing is followed by the shop, so it has none.
     */
    private function keepsOwnCopies( array $product, int $lastQty, int $stock ): bool {
        return ! empty( $product['from_shop'] ) && ! $this->unmanaged( $product ) && 0 === $lastQty && $stock > 0;
    }

    /**
     * The listing of such a record sold out on Discogs (0.7.3). Every copy it
     * held was sold there and the poll took each out of the shop, so the
     * shop's stock is its own: it stays, and only the link is archived (the
     * listing is over). Until the poll has brought in an order for it
     * (sales_since 0) the shop still counts the sold copy, and archiving now
     * would make the poll skip that order later: wait for the next run.
     */
    private function soldWithOwnCopies( string $sku, int $productId, int $listingId, int $stock, int $salesSince, array &$sum ): void {
        if ( 0 === $salesSince ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing %d is sold on Discogs, but its order has not reached the shop yet — the shop keeps %d for now; checked again at the next run',
                $listingId, $stock
            ) );
            $sum['attention']++;
            return;
        }
        $this->detach( $sku, $productId, sprintf(
            'listing %d is sold on Discogs — link archived; the shop keeps its other %d cop%s, which %s never on Discogs (list the record again to sell %s there too)',
            $listingId, $stock, 1 === $stock ? 'y' : 'ies', 1 === $stock ? 'was' : 'were', 1 === $stock ? 'it' : 'them'
        ) );
        $sum['detached']++;
    }

    /** A record listed from the shop that still holds more copies than its listing, nothing open: Discogs is behind. */
    private function shopAhead( array $product, int $open, int $qty, int $stock ): bool {
        return ! empty( $product['from_shop'] ) && ! $this->unmanaged( $product ) && 0 === $open && $stock > $qty;
    }

    /** The reason in a first-read log line: why(), or how many removals came from a shop-listed record's extra copies. */
    private function firstReadWhy( int $open, int $removals, int $orders, int $byHand, int $unseen = 0 ): string {
        if ( $open < $removals ) {
            return $this->removals( $open ) . ' (listed from the shop: ' . $this->fromExtraCopies( $removals - $open, $removals ) . ')';
        }
        return $this->why( $open, $orders, $byHand, $unseen );
    }

    /** "1 shop-side removal came …" / "2 of the 3 shop-side removals came …" from copies never on Discogs. */
    private function fromExtraCopies( int $absorbed, int $removals ): string {
        $count = $absorbed === $removals
            ? sprintf( '%d shop-side removal%s', $absorbed, 1 === $absorbed ? '' : 's' )
            : sprintf( '%d of the %d shop-side removals', $absorbed, $removals );
        return $count . ' came from copies that were never on Discogs';
    }

    /**
     * First sighting of a listing that is offline on Discogs (Draft, Expired,
     * …). Versions up to 0.4 paused a whole multi-copy listing after a shop
     * sale, so this is exactly where old sales hide: the evidence is recorded
     * now, with the quantity, so it still counts when the listing comes back
     * For Sale. The stock is left to the caller's rules.
     *
     * A record listed from the shop counts its extra_sold too, unless it stays
     * unread: $stockKept (see offlineBookkeeping()) and the shop still holds
     * more copies than the listing.
     *
     * @return array{0:int,1:int,2:int,3:bool} the new pending, of which from shop orders,
     *         the shop-side removals found now, and whether the listing stays unread
     */
    private function firstSightingOffline( string $sku, int $productId, array $product, string $status, int $qty, int $stock, int $pending, ?string $posted, bool $stockKept ): array {
        list( $removals, $orders, $byHand, $unseen ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
        $total      = $removals + $this->extraSold( $product );
        $newPending = $this->openOnDiscogs( $product, $total, $qty, $stock );
        $unread     = $stockKept && $this->shopAhead( $product, $newPending, $qty, $stock );
        $counted    = $unread ? $removals : $total;
        if ( $counted > 0 ) {
            $this->log->log( $sku, 'reconcile-init', sprintf(
                'first read: Discogs %d (%s), shop %d, %s',
                $qty, $status, $stock, $this->firstReadWhy( $newPending, $counted, $orders, $byHand, $unseen )
            ) );
        }
        return array( $newPending, $orders, $removals, $unread );
    }

    /**
     * Shop-side removals the first read can prove, in this order:
     *   - removals already booked (pending: shop orders and hand edits since
     *     0.5.0),
     *   - copies in paid shop orders never booked that belong to the current
     *     link (orders from before 0.5.0; see ProductStore::unbookedShopSales()),
     *   - an empty shop that none of the above explains, nor a Discogs sale
     *     that really took the shop copy (took_since: not a conflict, not
     *     practice mode): the one copy an old import put there was taken out
     *     by hand, so it counts as sold. Only for a published product that
     *     manages its stock — 0.4 imported offline listings as unpublished
     *     products with stock 0, and an unmanaged stock always reads 0.
     *   - copies that left the shop since the order listener last saw its
     *     stock, where it did not see them go (0.7.6, see unseenDrop()), as
     *     far as the orders and the empty shop do not already explain them.
     * When in doubt, the copy stays sold.
     *
     * @return array{0:int,1:int,2:int,3:int} new pending, of which from orders, of which by hand,
     *         of which unseen
     */
    private function evidence( int $productId, array $product, int $qty, int $stock, int $pending, ?string $posted ): array {
        $orders = max( 0, $this->store->unbookedShopSales( $productId, $posted ) );
        $known  = $pending + $orders;
        $byHand = 0;
        if ( ( $product['managed'] ?? true ) && ( $product['published'] ?? true ) ) {
            $took   = max( 0, (int) ( $product['took_since'] ?? 0 ) );
            $byHand = max( 0, min( $qty, 1 ) - $stock - $known - $took );
        }
        // An unseen drop and a shop order of the same gap are one removal: the drop
        // counts only for what the orders and the empty shop do not explain.
        $unseen = max( 0, $pending + $this->unseenDrop( $product, $stock ) - $known - $byHand );
        return array( $known + $byHand + $unseen, $orders, $byHand, $unseen );
    }

    /**
     * A product that does not manage its stock always reads 0: raising it
     * would only flip it back to "in stock" whatever happened in the shop.
     * The plugin never raises such a product; lowering (sold out) stays.
     */
    private function mayNotRaise( array $product, int $stock, int $target ): bool {
        return $target > $stock && $this->unmanaged( $product );
    }

    /**
     * Unmanaged stock reads 0 but may be "in stock": a sold or vanished listing must
     * still set it out of stock (setStock(0) does that for an unmanaged product too).
     */
    private function unmanaged( array $product ): bool {
        return false === ( $product['managed'] ?? true );
    }

    /** An unmanaged record still marked "in stock": the one case where 0 is not 0. */
    private function unmanagedInStock( array $product ): bool {
        return $this->unmanaged( $product ) && ( $product['in_stock'] ?? true );
    }

    /** Why the first read recorded what it recorded, for the log line. */
    private function why( int $pending, int $orders, int $byHand, int $unseen = 0 ): string {
        if ( 0 === $pending ) {
            return 'no shop-side sales on record';
        }
        $why    = array();
        $booked = $pending - $orders - $byHand - $unseen;
        if ( $booked > 0 ) {
            $why[] = sprintf( '%d already booked', $booked );
        }
        if ( $orders > 0 ) {
            $why[] = sprintf( '%d in shop orders from before 0.5.0', $orders );
        }
        if ( $byHand > 0 ) {
            $why[] = 'shop stock 0 without an order';
        }
        if ( $unseen > 0 ) {
            $why[] = sprintf( '%d lowered in the shop where RecordToko did not see it', $unseen );
        }
        return $this->removals( $pending ) . ' (' . implode( ', ', $why ) . ')';
    }

    /**
     * Linked products whose listing the inventory did not return. Each one is
     * confirmed with getListing() before anything happens to it (see
     * missingOne()); this plans which ones, behind the safety brake.
     *
     * @param array<int,bool> $seen listing ids the inventory did return
     * @return array<int,array> the linked products to check, as linkedProducts() gives them;
     *         'gone_now': Discogs confirmed the deletion already (the brake's sample)
     */
    private function missingPlan( array $seen, array &$sum ): array {
        $linked  = $this->store->linkedProducts();
        $this->sharedLinks( $linked, $sum );
        $missing = array();
        foreach ( $linked as $product ) {
            $listingId = (int) ( $product['listing_id'] ?? 0 );
            if ( $listingId > 0 && ! isset( $seen[ $listingId ] ) ) {
                $missing[] = $product;
            }
        }
        $sum['missing'] = count( $missing );
        if ( 0 === count( $missing ) ) {
            return array();
        }
        $limit = max( self::BRAKE_MIN_COUNT, (int) ceil( self::BRAKE_FRACTION * count( $linked ) ) );
        $gone  = array(); // listing id => true: confirmed deleted by the sample, not asked again
        if ( count( $missing ) > $limit ) {
            $share  = sprintf( '%d linked records are missing from the Discogs inventory (%d%% of %d)', count( $missing ), (int) round( 100 * count( $missing ) / count( $linked ) ), count( $linked ) );
            $sample = array_slice( $missing, -self::BRAKE_SAMPLE );
            $doubt  = $this->deletionDoubt( $sample, $gone );
            if ( null !== $doubt ) {
                $sum['brake'] = true;
                $this->log->log( '-', 'reconcile-attention', sprintf(
                    '%d linked records are missing from the Discogs inventory (%d%% of %d) and %s — looks like an API problem, left them untouched; will retry tomorrow',
                    count( $missing ), (int) round( 100 * count( $missing ) / count( $linked ) ), count( $linked ), $doubt
                ) ); // as in RecordToko_Log_Text, so it shows translated
                return array();
            }
            // Real deletions: the sample first (already confirmed), then the rest from the
            // front, up to the limit. Taken from the end, the sample never lands on a record
            // an earlier portion could not check, so such a record cannot hold the brake on.
            $rest                = array_slice( $missing, 0, count( $missing ) - count( $sample ) );
            $missing             = array_merge( $sample, array_slice( $rest, 0, $limit - count( $sample ) ) );
            $sum['missing_left'] = count( $rest ) - ( $limit - count( $sample ) );
            $this->log->log( '-', 'reconcile-attention', sprintf(
                '%s; Discogs confirmed the %d checked were deleted, so these are real deletions — %d processed now, the other %d in the next runs',
                $share, count( $sample ), count( $missing ), $sum['missing_left']
            ) );
        }
        foreach ( $missing as $k => $product ) {
            $missing[ $k ]['gone_now'] = isset( $gone[ (int) $product['listing_id'] ] );
        }
        return array_values( $missing );
    }

    /** One linked product the inventory did not return (see missingPlan()). */
    private function missingOne( array $product, array &$sum ): void {
        $listingId = (int) $product['listing_id'];
        $sku       = (string) $product['sku'];
        if ( ! empty( $product['gone_now'] ) ) {
            $this->gone( $sku, (int) $product['id'], $listingId, (int) ( $product['stock'] ?? 0 ), $this->unmanagedInStock( $product ) );
            $sum['gone']++;
            return;
        }
        try {
            $listing = $this->client->getListing( $listingId );
        } catch ( NotFoundException $e ) {
            $this->gone( $sku, (int) $product['id'], $listingId, (int) ( $product['stock'] ?? 0 ), $this->unmanagedInStock( $product ) );
            $sum['gone']++;
            return;
        } catch ( RateLimitedException $e ) {
            throw $e; // hard rate limit: abort the whole run, do not keep hammering
        } catch ( \RuntimeException $e ) {
            $this->log->log( $sku, 'sync-error', sprintf(
                'listing %d is missing from the inventory but could not be checked (%s) — left untouched, will retry tomorrow',
                $listingId, $e->getMessage()
            ) );
            $sum['error']++;
            return;
        }
        // The listing does exist (pagination missed it): same rules as the main loop.
        $this->processListing( $listingId, $listing, $sum );
    }

    /**
     * Checks a sample of the missing listings one by one (0.7.6). null: every
     * one of them is gone on Discogs (404), noted in $gone; otherwise why the
     * deletions are in doubt — a listing that is still there (the inventory
     * is incomplete) or one that could not be checked — and the check stops
     * there. A hard rate limit aborts the run, as everywhere.
     *
     * @param array<int,array>  $sample linked products, as linkedProducts() gives them
     * @param array<int,bool>   $gone   listing id => true, filled in place
     */
    private function deletionDoubt( array $sample, array &$gone ): ?string {
        foreach ( $sample as $product ) {
            $listingId = (int) $product['listing_id'];
            try {
                $this->client->getListing( $listingId );
                return sprintf( 'listing %d is still on Discogs', $listingId );
            } catch ( NotFoundException $e ) {
                $gone[ $listingId ] = true;
            } catch ( RateLimitedException $e ) {
                throw $e;
            } catch ( \RuntimeException $e ) {
                return sprintf( 'listing %d could not be checked (%s)', $listingId, $e->getMessage() );
            }
        }
        return null;
    }

    /**
     * Listings linked to more than one product (0.7.6). Only one of them
     * follows Discogs (a lookup by listing finds one product), so a Discogs
     * sale lowers that one and the other stays for sale: the same record
     * can sell twice, and a shop sale of the other one takes the listing
     * offline. It comes from a cloning plugin that copies all product data,
     * a CSV re-import with the meta columns, or a trashed record restored
     * after an import made it again. Which product is the real one only the
     * seller knows, so nothing is changed: each such listing is named once
     * per run, with its products. sum['shared']: how many listings.
     *
     * @param array<int,array{id:int,sku:string,listing_id:int}> $linked
     */
    private function sharedLinks( array $linked, array &$sum ): void {
        $byListing = array();
        foreach ( $linked as $product ) {
            $listingId = (int) ( $product['listing_id'] ?? 0 );
            if ( $listingId > 0 ) {
                $byListing[ $listingId ][ (int) $product['id'] ] = (string) ( $product['sku'] ?? '' );
            }
        }
        foreach ( $byListing as $listingId => $products ) {
            if ( count( $products ) < 2 ) {
                continue;
            }
            ksort( $products );
            $named = array();
            foreach ( $products as $id => $sku ) {
                $named[] = sprintf( '#%d (SKU %s)', $id, '' !== $sku ? $sku : '-' );
            }
            $sum['shared']++;
            $this->log->log( 'RTK-' . $listingId, 'reconcile-attention', sprintf(
                'listing %d is linked to %d products: %s — only one of them follows Discogs, so the same record can sell twice. Keep one: delete the extra product, then check the stock of the one you keep',
                $listingId, count( $products ), implode( ', ', $named )
            ) );
        }
    }

    /** Listing deleted on Discogs (404): like Sold — stock 0 and the link archived. */
    private function gone( string $sku, int $productId, int $listingId, int $stock, bool $unmanaged = false ): void {
        if ( $stock > 0 || $unmanaged ) {
            $this->fix( $sku, $productId, 0, sprintf( 'listing %d no longer exists on Discogs — stock set to 0', $listingId ), 'listing-gone' );
        }
        $this->detach( $sku, $productId, sprintf(
            'listing %d no longer exists on Discogs — link archived; the record can be listed again when stock returns',
            $listingId
        ) );
    }

    /** Applies a stock fix, or in practice mode only logs what would have happened. */
    /** A product RecordToko manages for this listing (findBySku() found one that carries a link). */
    private function owns( ?array $product ): bool {
        return null !== $product && ( ! array_key_exists( 'owned', $product ) || (bool) $product['owned'] );
    }

    /**
     * A For Sale listing no product owns, that the store archived on a product
     * as sold (0.7.5): its Discogs order was cancelled and Discogs put it up
     * for sale again.
     *
     *   null      not an archived listing (or a store that cannot relink): the
     *             usual unknown/new-listing handling follows
     *   'linked'  the link is back, with the shop-side removals that were open
     *             when it was archived (their removal push queued, as a shop
     *             sale gets) and the quantity as read; the caller continues
     *             with the For Sale rule, which sets the stock
     *   'flagged' a case for a human (logged), or practice mode (logged as
     *             what would happen): nothing more to do for this listing
     *
     * Linked back only when it is clear which copy this is: one product, not
     * linked to anything else, this listing its most recent archived link,
     * stock managed and exactly 0, and no stock change in the shop since the
     * link was archived (copies the listing never held, or a sale in the shop
     * meanwhile: a human decides). A link archived before 0.7.5 did not keep
     * its open shop sales, so whether the copy is still there is unknown:
     * always flagged.
     */
    /**
     * A listing the record followed on from after Discogs split it is for
     * sale again (0.7.7): the order of that sale was cancelled, and Discogs
     * put the sold copy back on its old listing while the others stay on the
     * remainder the record follows. One record, two listings: not linked or
     * imported automatically — flagged on the Sync tab and logged once.
     */
    private function splitBackForSale( string $sku, int $listingId, int $productId, int $linkedTo, array &$sum ): void {
        $why = sprintf( 'its other copies moved to listing %d when Discogs split it at a sale, and the record follows that one', $linkedTo );
        $this->flags[ $listingId ] = array( 'products' => array( $productId ), 'why' => $why );
        if ( $why !== ( $this->knownFlags[ $listingId ]['why'] ?? null ) ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing %d is for sale on Discogs again (a cancelled order?), but %s — the copy is offered on Discogs only: raise the quantity of listing %d by one and remove listing %d, or sell it there',
                $listingId, $why, $linkedTo, $listingId
            ) );
        }
        $sum['attention']++;
    }

    private function relinkCancelledSale( string $sku, int $listingId, int $qty, array &$sum ): ?string {
        if ( ! $this->store instanceof ListingRelinkStore ) {
            return null;
        }
        $links = $this->store->archivedLinks( $listingId );
        if ( array() === $links ) {
            return null;
        }
        $link = $links[0];
        $why  = null;
        if ( count( $links ) > 1 ) {
            $why = sprintf( '%d records in the shop were once linked to it', count( $links ) );
        } elseif ( (int) $link['listing_id'] > 0 ) {
            $why = sprintf( 'the record is linked to listing %d now', (int) $link['listing_id'] );
        } elseif ( empty( $link['last'] ) ) {
            $why = 'the record was linked to another listing after this one';
        } elseif ( empty( $link['managed'] ) ) {
            $why = 'stock is not managed in WooCommerce for this record';
        } elseif ( (int) $link['stock'] > 0 ) {
            $why = sprintf( 'the shop holds %d of this record without a link', (int) $link['stock'] );
        } elseif ( (int) $link['stock'] < 0 ) {
            $why = sprintf( 'the shop stock is %d (sold on backorder while the link was archived?)', (int) $link['stock'] );
        } elseif ( ! empty( $link['touched'] ) ) {
            $why = 'the shop stock of this record changed after the link was archived';
        } elseif ( null === $link['open'] ) {
            $why = 'the link was archived before version 0.7.5, which did not keep the shop sales still open on Discogs';
        }
        if ( null !== $why ) {
            // Listed on the Sync tab for the seller to link back (0.7.6); logged when new.
            $this->flags[ $listingId ] = array( 'products' => array_map( static function ( array $l ): int { return (int) $l['id']; }, $links ), 'why' => $why );
            if ( $why !== ( $this->knownFlags[ $listingId ]['why'] ?? null ) ) {
                $this->log->log( $sku, 'reconcile-attention', sprintf(
                    'listing %d is for sale on Discogs again (a cancelled order?), but %s — not linked back automatically; check the record and the listing',
                    $listingId, $why
                ) );
            }
            $sum['attention']++;
            return 'flagged';
        }
        $open   = max( 0, (int) ( $link['open'] ?? 0 ) );
        $detail = sprintf( 'listing %d is for sale on Discogs again (its order was cancelled) — link restored', $listingId );
        $sum['relinked']++;
        if ( $this->practice ) {
            $this->log->log( $sku, 'listing-relinked (practice mode)', $detail . sprintf( ', stock 0 → %d', max( 0, $qty - $open ) ) );
            return 'flagged';
        }
        $this->store->relink( (int) $link['id'], $listingId, ! empty( $link['from_shop'] ), $open, $qty, true );
        $this->log->log( $sku, 'listing-relinked', $detail . ( $open > 0 ? sprintf( '; %d shop-side removal%s still open on Discogs', $open, 1 === $open ? '' : 's' ) : '' ) );
        return 'linked';
    }

    /**
     * A Draft listed from the shop (in_review) that is For Sale on Discogs was
     * published there by the seller (0.7.6): its review is over in the shop
     * too (ListingReviewStore). Plain bookkeeping that follows Discogs, so
     * practice mode keeps it current as well.
     */
    private function endReview( string $sku, int $productId, array $product ): void {
        if ( empty( $product['in_review'] ) || ! $this->store instanceof ListingReviewStore ) {
            return;
        }
        $this->store->endReview( $productId );
        $this->log->log( $sku, 'listing-review-over', 'the Draft listed from the shop is For Sale on Discogs (published there) — no longer under review' );
    }

    /**
     * The seller links a flagged listing back to a record (0.7.6, Sync tab):
     * the seller has checked that the record and the listing belong together,
     * which the reconcile could not tell. Only a listing the last run flagged
     * for this record, while the record is linked to nothing and no other
     * record owns the listing, and only after Discogs confirms it is for sale.
     * The shop stock is kept and never raised: Discogs copies the shop does
     * not hold count as shop-side removals still open on Discogs (the Sync
     * tab asks to take them off there); a shop stock above Discogs follows
     * Discogs, as the daily rule would set it. Nothing is written to Discogs.
     *
     * @return array{outcome:string} outcome 'linked' (with qty, stock,
     *         pending), or why nothing changed: 'not-flagged', 'linked-now',
     *         'unmanaged', 'not-for-sale' (with status), 'gone', 'unreadable'
     *         (with message)
     */
    public function linkBack( int $productId, int $listingId ): array {
        if ( ! $this->store instanceof ListingRelinkStore || ! $this->store instanceof RelinkFlagStore ) {
            return array( 'outcome' => 'not-flagged' );
        }
        $flags = $this->store->relinkFlags();
        if ( ! in_array( $productId, array_map( 'intval', (array) ( $flags[ $listingId ]['products'] ?? array() ) ), true ) ) {
            return array( 'outcome' => 'not-flagged' );
        }
        $link = null;
        foreach ( $this->store->archivedLinks( $listingId ) as $candidate ) {
            if ( (int) $candidate['id'] === $productId ) {
                $link = $candidate;
            }
        }
        if ( null === $link ) {
            return array( 'outcome' => 'not-flagged' );
        }
        $sku = 'RTK-' . $listingId;
        if ( (int) $link['listing_id'] > 0 || $this->owns( $this->store->findBySku( $sku ) ) ) {
            return array( 'outcome' => 'linked-now' );
        }
        if ( empty( $link['managed'] ) ) {
            return array( 'outcome' => 'unmanaged' );
        }
        try {
            $listing = $this->client->getListing( $listingId );
        } catch ( NotFoundException $e ) {
            return array( 'outcome' => 'gone' );
        } catch ( \RuntimeException $e ) {
            return array( 'outcome' => 'unreadable', 'message' => $e->getMessage() );
        }
        $status = (string) ( $listing['status'] ?? '' );
        if ( 'For Sale' !== $status ) {
            return array( 'outcome' => 'not-for-sale', 'status' => $status );
        }
        $qty     = isset( $listing['quantity'] ) ? max( 0, (int) $listing['quantity'] ) : 1;
        $was     = (int) $link['stock'];
        $pending = max( 0, $qty - max( 0, $was ) );
        $stock   = max( 0, $qty - $pending );
        $this->store->relink( $productId, $listingId, ! empty( $link['from_shop'] ), $pending, $qty, false );
        if ( $stock !== $was && ! $this->practice ) {
            $this->store->setStock( $productId, $stock );
        }
        unset( $flags[ $listingId ] );
        $this->store->storeRelinkFlags( $flags );
        $this->log->log( $sku, 'listing-relinked' . ( $this->practice ? ' (practice mode)' : '' ), sprintf(
            'listing %d linked back to this record by hand — Discogs %d, shop stock %d%s%s',
            $listingId, $qty, $stock, $stock !== $was ? sprintf( ' (was %d)', $was ) : '',
            $pending > 0 ? sprintf( '; %d shop-side removal%s still open on Discogs', $pending, 1 === $pending ? '' : 's' ) : ''
        ) );
        return array( 'outcome' => 'linked', 'qty' => $qty, 'stock' => $stock, 'pending' => $pending );
    }

    private function fix( string $sku, int $productId, int $qty, string $detail, string $action = 'reconcile-fix' ): void {
        if ( ! $this->practice ) {
            $this->store->setStock( $productId, $qty );
        }
        $this->log->log( $sku, $action . ( $this->practice ? ' (practice mode)' : '' ), $detail );
        if ( $qty > 0 ) {
            $this->publishImportDraft( $sku, $productId );
        }
    }

    /**
     * Only the For Sale rule gives a product stock here. A product an import
     * saved as a draft because its listing was not For Sale is published
     * again then (0.7.6, ImportDraftStore): what a re-import would do. Also
     * when its stock is right already (a cancelled order brought the copy
     * back). A draft the seller made by hand is left alone; practice mode
     * only logs.
     */
    private function publishImportDraft( string $sku, int $productId ): void {
        if ( ! $this->store instanceof ImportDraftStore || ! $this->store->isImportDraft( $productId ) ) {
            return;
        }
        if ( ! $this->practice ) {
            $this->store->publishImportDraft( $productId );
        }
        $this->log->log( $sku, 'reconcile-publish' . ( $this->practice ? ' (practice mode)' : '' ),
            'listing is For Sale on Discogs — product published again (an import had saved it as a draft while the listing was not For Sale)' );
    }

    /**
     * Archives the listing link of a listing that is definitively over (sold,
     * or deleted on Discogs) and resets the counters. Structural change, so
     * practice mode only logs it.
     */
    private function detach( string $sku, int $productId, string $detail ): void {
        if ( ! $this->practice ) {
            $this->store->updateSyncState( $productId, array( 'detach' => true, 'pending' => 0, 'last_qty' => 0, 'sales_since' => 0 ) );
        }
        $this->log->log( $sku, 'listing-detached' . ( $this->practice ? ' (practice mode)' : '' ), $detail );
    }

    private function summaryLine( array $sum ): string {
        $line = sprintf(
            'checked %d listings: %d fixed, %d attention, %d unknown, %d detached, %d shop-side removals still open on Discogs; %d linked records missing from the inventory',
            $sum['checked'], $sum['fixed'], $sum['attention'], $sum['unknown'], $sum['detached'], $sum['shop_sold_open'], $sum['missing']
        );
        $relinked = (int) ( $sum['relinked'] ?? 0 );
        $back     = $relinked > 0 ? sprintf( '; %d sold listing%s back for sale on Discogs (order cancelled): link restored', $relinked, 1 === $relinked ? '' : 's' ) : '';
        if ( $sum['brake'] ) {
            return $line . ' — safety brake on, the missing records were left untouched' . $back;
        }
        $line .= sprintf( ': %d gone, %d could not be checked', $sum['gone'], $sum['error'] );
        $left  = (int) ( $sum['missing_left'] ?? 0 );
        $line .= ( $left > 0 ? sprintf( '; %d left for the next runs', $left ) : '' ) . $back;
        $line .= $this->portionPart( 'record details (condition, cat. no., release) filled in for', (int) $sum['details'], (int) $sum['details_left'] );
        $line .= $this->portionPart( 'Discogs price stored for', (int) $sum['prices'], 0 );
        $line .= $this->portionPart( 'shop price follows Discogs for', (int) ( $sum['shop_prices'] ?? 0 ), (int) ( $sum['prices_left'] ?? 0 ) );
        $line .= $this->portionPart( 'notes followed from now on for', (int) $sum['notes_new'], 0 );
        $line .= $this->notesPart( (int) $sum['notes'], (int) $sum['notes_by_hand'], (int) $sum['notes_left'] );
        $line .= $this->gradesPart( (int) ( $sum['grades'] ?? 0 ), (int) ( $sum['grades_by_hand'] ?? 0 ), (int) ( $sum['grades_left'] ?? 0 ) );
        return $line;
    }

    /** "; media/sleeve condition followed for 2 products, 1 with the shop text left alone because …, 5 still to do" — empty when nothing happened (0.8.0). */
    private function gradesPart( int $done, int $byHand, int $left ): string {
        if ( 0 === $done + $left ) {
            return '';
        }
        $part = sprintf(
            $this->practice ? '; media/sleeve condition would be followed for %s product%s (practice mode)' : '; media/sleeve condition followed for %s product%s',
            number_format( $done ),
            1 === $done ? '' : 's'
        );
        if ( $byHand > 0 ) {
            $part .= sprintf( ', %s with the shop text left alone because it does not read the previous grade', number_format( $byHand ) );
        }
        if ( $left > 0 ) {
            $part .= sprintf( ', %s still to do', number_format( $left ) );
        }
        return $part;
    }

    /** "; notes updated for 2 products, 1 left alone because …, 5 still to do" — empty when nothing happened. */
    private function notesPart( int $done, int $byHand, int $left ): string {
        if ( 0 === $done + $byHand + $left ) {
            return '';
        }
        $part = sprintf(
            $this->practice ? '; notes would be updated for %s product%s (practice mode)' : '; notes updated for %s product%s',
            number_format( $done ),
            1 === $done ? '' : 's'
        );
        if ( $byHand > 0 ) {
            $part .= sprintf( ', %s left alone because the Notes line in the shop does not match the last notes RecordToko knew', number_format( $byHand ) );
        }
        if ( $left > 0 ) {
            $part .= sprintf( ', %s still to do', number_format( $left ) );
        }
        return $part;
    }

    /** "; {what} 300 products, 1,200 still to do" — empty when there is nothing to report. */
    private function portionPart( string $what, int $done, int $left ): string {
        if ( 0 === $done && 0 === $left ) {
            return '';
        }
        $part = sprintf( '; %s %s product%s', $what, number_format( $done ), 1 === $done ? '' : 's' );
        if ( $left > 0 ) {
            $part .= sprintf( ', %s still to do', number_format( $left ) );
        }
        return $part;
    }

    /** "1 unreflected shop-side removal" / "2 unreflected shop-side removals". */
    private function removals( int $n ): string {
        return sprintf( '%d unreflected shop-side removal%s', $n, 1 === $n ? '' : 's' );
    }
}
