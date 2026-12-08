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
 * more than 5% of them — are missing, that smells like an API problem and
 * nothing is processed.
 *
 * Practice mode: no stock writes, no detach; bookkeeping IS updated so the
 * counters stay right. Practice log rows carry " (practice mode)".
 *
 * Discogs price (0.7.1): the price of every listing processed here is kept
 * on its product (DiscogsPriceStore, see DiscogsPrice) where it changed.
 * That is invisible bookkeeping, so practice mode keeps it current too; a
 * run that hit the safety brake writes none (an inventory that looks wrong
 * is no source), and a Sold listing's price is left out: its link is
 * archived, and that removes the price.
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
 */
class ReconcileRunner {
    /** Statuses that mean "not for sale right now" while the listing still exists. */
    private const OFFLINE_STATUSES = array( 'Draft', 'Expired' );
    /** Missing pass brake: more than max(BRAKE_MIN_COUNT, BRAKE_FRACTION × linked) missing = do nothing. */
    private const BRAKE_MIN_COUNT = 25;
    private const BRAKE_FRACTION  = 0.05;
    /** At most this many products get a follow-up write (record details, Notes line) per run. */
    public const PORTION = 300;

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

    public function __construct( DiscogsClient $client, ProductStore $store, ChangeLogger $log, bool $practice, bool $offlineMeansSoldOut = false ) {
        $this->client              = $client;
        $this->store               = $store;
        $this->log                 = $log;
        $this->practice            = $practice;
        $this->offlineMeansSoldOut = $offlineMeansSoldOut;
    }

    /**
     * @return array{checked:int,fixed:int,attention:int,unknown:int,detached:int,shop_sold_open:int,missing:int,gone:int,error:int,brake:bool}
     *   checked  listings looked at (inventory rows plus missing ones fetched one by one)
     *   missing  linked records the inventory did not return
     *   gone     of those: deleted on Discogs (404) → stock 0, link archived
     *   error    of those: could not be checked today, left untouched
     *   brake    true when the missing pass was skipped as a precaution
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
     */
    public function run( string $username ): array {
        $sum  = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'relinked' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false, 'details' => 0, 'prices' => 0, 'details_left' => 0, 'notes' => 0, 'notes_by_hand' => 0, 'notes_new' => 0, 'notes_left' => 0 );
        $seen = array();
        $this->newListings = array();
        $this->toFollowUp  = array();
        foreach ( $this->client->getUserInventory( $username ) as $listing ) {
            $listingId          = (int) ( $listing['id'] ?? 0 );
            $seen[ $listingId ] = true;
            $this->processListing( $listingId, $listing, $sum );
        }
        $this->missingPass( $seen, $sum );
        if ( ! $sum['brake'] ) {
            $this->followUp( $sum );
        }
        $this->log->log( '-', 'reconcile', $this->summaryLine( $sum ) );
        return $sum;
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
     *   - the listing's Discogs price where it changed, and the notes of a
     *     product whose notes RecordToko never adopted: bookkeeping (meta
     *     only, also in practice mode), for every product in every run;
     *   - the record details older products miss (only missing values; see
     *     RecordDetailsStore), not in practice mode;
     *   - the notes, where they differ from the ones RecordToko adopted (see
     *     followNotes()).
     * Of the last two, at most PORTION products get a write (or, in practice
     * mode, a "would" line); a product that needs both counts once. Past the
     * portion, what each product still needs is only counted (…_left), never
     * written.
     */
    private function followUp( array &$sum ): void {
        $budget = self::PORTION;
        foreach ( $this->toFollowUp as $productId => $item ) {
            $productId = (int) $productId;
            // Bookkeeping first, for every product in every run: two meta values, no product
            // save, so it never waits for a portion (a sticker needs the Discogs price now).
            $price = $this->priceToStore( $productId, $item['price'] );
            if ( null !== $price ) {
                $this->store->storeDiscogsPrice( $productId, $price['price'], $price['currency'] );
                $sum['prices']++;
            }
            $notes = $this->notesToFollow( $productId, $item['notes'] );
            if ( null !== $notes && null === $notes['old'] ) {
                $this->followNotes( $productId, $item['sku'], null, $notes['new'], $sum ); // first round: only recorded
                $notes = null;
            }
            $details = $this->detailsToFill( $productId, $item['details'] );
            if ( 0 === $details && null === $notes ) {
                continue;
            }
            if ( $budget <= 0 ) {
                $sum['details_left'] += $details > 0 ? 1 : 0;
                $sum['notes_left']   += null !== $notes ? 1 : 0;
                continue;
            }
            $budget--;
            if ( $details > 0 && $this->store->fillRecordDetails( $productId, $item['details'] ) > 0 ) {
                $sum['details']++;
            }
            if ( null !== $notes ) {
                $this->followNotes( $productId, $item['sku'], $notes['old'], $notes['new'], $sum );
            }
        }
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
        );
        $stock      = (int) ( $product['stock'] ?? 0 );
        $posted     = isset( $listing['posted'] ) && '' !== (string) $listing['posted'] ? (string) $listing['posted'] : null;
        $pending    = max( 0, (int) ( $product['pending'] ?? 0 ) );
        $lastQty    = max( 0, (int) ( $product['last_qty'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $product['sales_since'] ?? 0 ) );

        if ( 'Sold' === $status ) {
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
            if ( 0 === $lastQty ) {
                $this->firstRead( $sku, $productId, $product, $qty, $stock, $pending, $posted, $sum );
                return;
            }
            // Drops in N that Discogs sales do not explain = the seller applied shop sales on Discogs.
            $adjustment = max( 0, ( $lastQty - $qty ) - $salesSince );
            $newPending = max( 0, $pending - $adjustment );
            $target     = max( 0, $qty - $newPending );
            if ( $stock !== $target && ! $this->mayNotRaise( $product, $stock, $target ) ) {
                $this->fix( $sku, $productId, $target, sprintf(
                    'Discogs %d, %s → stock %d (was %d)',
                    $qty, $this->removals( $newPending ), $target, $stock
                ) );
                $sum['fixed']++;
            }
            $this->store->updateSyncState( $productId, array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 ) );
            $sum['shop_sold_open'] += $newPending;
            return;
        }

        if ( $this->offlineMeansSoldOut && in_array( $status, self::OFFLINE_STATUSES, true ) && empty( $product['in_review'] ) ) {
            // Not for sale on Discogs = not for sale in the shop. The listing still exists, so
            // the link stays. last_qty keeps N as read (NOT 0: 0 means "first read", which would
            // take the empty shop as truth); pending is left alone. When the listing comes back
            // For Sale, the target max(0, N − pending) brings the copies back through the rule
            // above. A Draft set by the plugin's own push already has stock 0 → nothing to fix.
            // A Draft created from the shop for review (in_review) is skipped here: that record
            // is for sale in the shop and was never for sale on Discogs, so "offline" says
            // nothing about a sale — it falls through to the attention rule below.
            $this->offlineBookkeeping( $sku, $productId, $product, $status, $qty, $stock, $pending, $lastQty, $posted );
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
        $this->offlineBookkeeping( $sku, $productId, $product, $status, $qty, $stock, $pending, $lastQty, $posted, true );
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
     * read, and on the first sighting the evidence-based pending. Stored
     * before any stock is touched, and the counted order lines are marked
     * only after that, so an interruption never loses evidence.
     *
     * $stockKept: the shop stock is left as it is (not set to 0 by the
     * offline rule). Then a record listed from the shop whose listing holds
     * fewer copies than the shop (typically the Draft the List tab made, under
     * review) is not recorded as read: the first read once it is For Sale
     * keeps the shop's extra copies. Only new shop-side removals are stored,
     * as sold from those extra copies (see firstRead()).
     */
    private function offlineBookkeeping( string $sku, int $productId, array $product, string $status, int $qty, int $stock, int $pending, int $lastQty, ?string $posted, bool $stockKept = false ): void {
        $fields = array( 'last_qty' => $qty, 'sales_since' => 0 );
        $orders = 0;
        if ( 0 === $lastQty ) {
            list( $fields['pending'], $orders, $removals, $unread ) = $this->firstSightingOffline( $sku, $productId, $product, $status, $qty, $stock, $pending, $posted, $stockKept );
            $extra = $this->extraSold( $product );
            if ( $unread ) {
                $fields = $removals > 0 ? array( 'pending' => 0, 'extra_sold' => $extra + $removals ) : array();
            } elseif ( $extra > 0 ) {
                $fields['extra_sold'] = 0; // read now: they are counted in pending
            }
        }
        if ( array() === $fields ) {
            return;
        }
        $this->store->updateSyncState( $productId, $fields );
        if ( $orders > 0 ) {
            $this->store->markShopSalesBooked( $productId, $posted );
        }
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
        list( $removals, $orders, $byHand ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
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
                $this->store->updateSyncState( $productId, array( 'pending' => 0, 'extra_sold' => $extra + $removals ) );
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
        $this->store->updateSyncState( $productId, $state );
        if ( $orders > 0 ) {
            $this->store->markShopSalesBooked( $productId, $posted );
        }
        $removals += $extra;
        $detail = sprintf(
            'first read: Discogs %d, shop %d, %s → stock %d',
            $qty, $stock, $this->firstReadWhy( $newPending, $removals, $orders, $byHand ), $target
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
    private function firstReadWhy( int $open, int $removals, int $orders, int $byHand ): string {
        if ( $open < $removals ) {
            return $this->removals( $open ) . ' (listed from the shop: ' . $this->fromExtraCopies( $removals - $open, $removals ) . ')';
        }
        return $this->why( $open, $orders, $byHand );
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
        list( $removals, $orders, $byHand ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
        $total      = $removals + $this->extraSold( $product );
        $newPending = $this->openOnDiscogs( $product, $total, $qty, $stock );
        $unread     = $stockKept && $this->shopAhead( $product, $newPending, $qty, $stock );
        $counted    = $unread ? $removals : $total;
        if ( $counted > 0 ) {
            $this->log->log( $sku, 'reconcile-init', sprintf(
                'first read: Discogs %d (%s), shop %d, %s',
                $qty, $status, $stock, $this->firstReadWhy( $newPending, $counted, $orders, $byHand )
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
     * When in doubt, the copy stays sold.
     *
     * @return array{0:int,1:int,2:int} new pending, of which from orders, of which by hand
     */
    private function evidence( int $productId, array $product, int $qty, int $stock, int $pending, ?string $posted ): array {
        $orders = max( 0, $this->store->unbookedShopSales( $productId, $posted ) );
        $known  = $pending + $orders;
        $byHand = 0;
        if ( ( $product['managed'] ?? true ) && ( $product['published'] ?? true ) ) {
            $took   = max( 0, (int) ( $product['took_since'] ?? 0 ) );
            $byHand = max( 0, min( $qty, 1 ) - $stock - $known - $took );
        }
        return array( $known + $byHand, $orders, $byHand );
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
    private function why( int $pending, int $orders, int $byHand ): string {
        if ( 0 === $pending ) {
            return 'no shop-side sales on record';
        }
        $why    = array();
        $booked = $pending - $orders - $byHand;
        if ( $booked > 0 ) {
            $why[] = sprintf( '%d already booked', $booked );
        }
        if ( $orders > 0 ) {
            $why[] = sprintf( '%d in shop orders from before 0.5.0', $orders );
        }
        if ( $byHand > 0 ) {
            $why[] = 'shop stock 0 without an order';
        }
        return $this->removals( $pending ) . ' (' . implode( ', ', $why ) . ')';
    }

    /**
     * Linked products whose listing the inventory did not return. Each one is
     * confirmed with getListing() before anything happens to it.
     *
     * @param array<int,bool> $seen listing ids the inventory did return
     */
    private function missingPass( array $seen, array &$sum ): void {
        $linked  = $this->store->linkedProducts();
        $missing = array();
        foreach ( $linked as $product ) {
            $listingId = (int) ( $product['listing_id'] ?? 0 );
            if ( $listingId > 0 && ! isset( $seen[ $listingId ] ) ) {
                $missing[] = $product;
            }
        }
        $sum['missing'] = count( $missing );
        if ( 0 === count( $missing ) ) {
            return;
        }
        $limit = max( self::BRAKE_MIN_COUNT, (int) ceil( self::BRAKE_FRACTION * count( $linked ) ) );
        if ( count( $missing ) > $limit ) {
            $sum['brake'] = true;
            $this->log->log( '-', 'reconcile-attention', sprintf(
                '%d linked records are missing from the Discogs inventory (%d%% of %d) — looks like an API problem, left them untouched; will retry tomorrow',
                count( $missing ), (int) round( 100 * count( $missing ) / count( $linked ) ), count( $linked )
            ) );
            return;
        }
        foreach ( $missing as $product ) {
            $listingId = (int) $product['listing_id'];
            $sku       = (string) $product['sku'];
            try {
                $listing = $this->client->getListing( $listingId );
            } catch ( NotFoundException $e ) {
                $this->gone( $sku, (int) $product['id'], $listingId, (int) ( $product['stock'] ?? 0 ), $this->unmanagedInStock( $product ) );
                $sum['gone']++;
                continue;
            } catch ( RateLimitedException $e ) {
                throw $e; // hard rate limit: abort the whole run, do not keep hammering
            } catch ( \RuntimeException $e ) {
                $this->log->log( $sku, 'sync-error', sprintf(
                    'listing %d is missing from the inventory but could not be checked (%s) — left untouched, will retry tomorrow',
                    $listingId, $e->getMessage()
                ) );
                $sum['error']++;
                continue;
            }
            // The listing does exist (pagination missed it): same rules as the main loop.
            $this->processListing( $listingId, $listing, $sum );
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
     *             when it was archived and the quantity as read; the caller
     *             continues with the For Sale rule, which sets the stock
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
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listing %d is for sale on Discogs again (a cancelled order?), but %s — not linked back automatically; check the record and the listing',
                $listingId, $why
            ) );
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
        $this->store->relink( (int) $link['id'], $listingId, ! empty( $link['from_shop'] ), $open, $qty );
        $this->log->log( $sku, 'listing-relinked', $detail . ( $open > 0 ? sprintf( '; %d shop-side removal%s still open on Discogs', $open, 1 === $open ? '' : 's' ) : '' ) );
        return 'linked';
    }

    private function fix( string $sku, int $productId, int $qty, string $detail, string $action = 'reconcile-fix' ): void {
        if ( ! $this->practice ) {
            $this->store->setStock( $productId, $qty );
        }
        $this->log->log( $sku, $action . ( $this->practice ? ' (practice mode)' : '' ), $detail );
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
        $line .= sprintf( ': %d gone, %d could not be checked', $sum['gone'], $sum['error'] ) . $back;
        $line .= $this->portionPart( 'record details (condition, cat. no., release) filled in for', (int) $sum['details'], (int) $sum['details_left'] );
        $line .= $this->portionPart( 'Discogs price stored for', (int) $sum['prices'], 0 );
        $line .= $this->portionPart( 'notes followed from now on for', (int) $sum['notes_new'], 0 );
        $line .= $this->notesPart( (int) $sum['notes'], (int) $sum['notes_by_hand'], (int) $sum['notes_left'] );
        return $line;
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
