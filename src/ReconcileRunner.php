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
 *               counters reset.
 *   For Sale  → first read (last_qty 0, e.g. a record imported before
 *               0.5.0): pending is built from evidence only — removals
 *               already booked, copies in shop orders never booked, and an
 *               empty shop without such a reason (versions up to 0.4 always
 *               put one copy in the shop, so 0 means that copy was taken out
 *               by hand). Then the stock follows Discogs: N − pending.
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
 *               touch it. Bookkeeping (last_qty) is kept current.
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
 */
class ReconcileRunner {
    /** Statuses that mean "not for sale right now" while the listing still exists. */
    private const OFFLINE_STATUSES = array( 'Draft', 'Expired' );
    /** Missing pass brake: more than max(BRAKE_MIN_COUNT, BRAKE_FRACTION × linked) missing = do nothing. */
    private const BRAKE_MIN_COUNT = 25;
    private const BRAKE_FRACTION  = 0.05;

    private DiscogsClient $client;
    private ProductStore $store;
    private ChangeLogger $log;
    private bool $practice;
    private bool $offlineMeansSoldOut;
    /** @var array<int,array> For Sale listings of the last run that no product knows (raw inventory objects). */
    private array $newListings = array();
    /** @var array<int,array> product id => record details from its listing, written after a run without brake. */
    private array $details = array();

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
     *   details  products that got missing record details filled in (0.7.0)
     */
    public function run( string $username ): array {
        $sum  = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false, 'details' => 0 );
        $seen = array();
        $this->newListings = array();
        $this->details     = array();
        foreach ( $this->client->getUserInventory( $username ) as $listing ) {
            $listingId          = (int) ( $listing['id'] ?? 0 );
            $seen[ $listingId ] = true;
            $this->processListing( $listingId, $listing, $sum );
        }
        $this->missingPass( $seen, $sum );
        if ( ! $sum['brake'] ) {
            $sum['details'] = $this->fillDetails();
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
     * Adds the details older products miss (only missing values; see
     * RecordDetailsStore). Not in practice mode, and not after a run that hit
     * the safety brake: then nothing in the shop changes.
     *
     * @return int products that got at least one detail
     */
    private function fillDetails(): int {
        if ( $this->practice || ! $this->store instanceof RecordDetailsStore ) {
            return 0;
        }
        $filled = 0;
        foreach ( $this->details as $productId => $details ) {
            if ( $this->store->fillRecordDetails( (int) $productId, $details ) > 0 ) {
                $filled++;
            }
        }
        return $filled;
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
        if ( null === $product || ( array_key_exists( 'owned', $product ) && ! $product['owned'] ) ) {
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
        $this->details[ $productId ] = self::recordDetails( $listing );
        $stock      = (int) ( $product['stock'] ?? 0 );
        $posted     = isset( $listing['posted'] ) && '' !== (string) $listing['posted'] ? (string) $listing['posted'] : null;
        $pending    = max( 0, (int) ( $product['pending'] ?? 0 ) );
        $lastQty    = max( 0, (int) ( $product['last_qty'] ?? 0 ) );
        $salesSince = max( 0, (int) ( $product['sales_since'] ?? 0 ) );

        if ( 'Sold' === $status ) {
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
        $this->offlineBookkeeping( $sku, $productId, $product, $status, $qty, $stock, $pending, $lastQty, $posted );
    }

    /**
     * Applies the rules to one listing just read with getListing(), outside
     * the daily run. The order listener uses it to do a listing's first read
     * right before it pushes a shop sale for a listing it never read: the
     * push then works from the evidence-based pending and the real number
     * of copies, and the first read does not happen later on top of it.
     */
    public function readOne( int $listingId, array $listing ): void {
        $sum = array( 'checked' => 0, 'fixed' => 0, 'attention' => 0, 'unknown' => 0, 'detached' => 0, 'shop_sold_open' => 0, 'missing' => 0, 'gone' => 0, 'error' => 0, 'brake' => false );
        $this->processListing( $listingId, $listing, $sum );
    }

    /**
     * Bookkeeping for a listing that is offline on Discogs: the quantity as
     * read, and on the first sighting the evidence-based pending. Stored
     * before any stock is touched, and the counted order lines are marked
     * only after that, so an interruption never loses evidence.
     */
    private function offlineBookkeeping( string $sku, int $productId, array $product, string $status, int $qty, int $stock, int $pending, int $lastQty, ?string $posted ): void {
        $fields = array( 'last_qty' => $qty, 'sales_since' => 0 );
        $orders = 0;
        if ( 0 === $lastQty ) {
            list( $fields['pending'], $orders ) = $this->firstSightingOffline( $sku, $productId, $product, $status, $qty, $stock, $pending, $posted );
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
     */
    private function firstRead( string $sku, int $productId, array $product, int $qty, int $stock, int $pending, ?string $posted, array &$sum ): void {
        list( $newPending, $orders, $byHand ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
        $target = max( 0, $qty - $newPending );
        // A listing made from the shop always starts with one copy on Discogs. With
        // more copies in the shop and no shop sales to explain the difference, the
        // shop is right and Discogs is behind: keep the shop stock, ask to raise the
        // quantity on Discogs, and read again next time (last_qty stays 0).
        if ( ! empty( $product['from_shop'] ) && 0 === $newPending && $stock > $qty && ! $this->unmanaged( $product ) ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'listed from the shop with %d copies, Discogs holds %d — raise the quantity on Discogs; the shop keeps %d until then',
                $stock, $qty, $stock
            ) );
            $sum['attention']++;
            return;
        }
        // Bookkeeping first, then mark the counted order lines, then the stock:
        // whatever interrupts the run, no evidence is lost and nothing counts twice.
        $this->store->updateSyncState( $productId, array( 'pending' => $newPending, 'last_qty' => $qty, 'sales_since' => 0 ) );
        if ( $orders > 0 ) {
            $this->store->markShopSalesBooked( $productId, $posted );
        }
        $detail = sprintf(
            'first read: Discogs %d, shop %d, %s → stock %d',
            $qty, $stock, $this->why( $newPending, $orders, $byHand ), $target
        );
        if ( $this->mayNotRaise( $product, $stock, $target ) ) {
            $this->log->log( $sku, 'reconcile-attention', sprintf(
                'stock is not managed in WooCommerce for this record, so the shop cannot follow Discogs (%d) — turn on stock management on the product', $qty
            ) );
        } elseif ( $target !== $stock ) {
            $this->fix( $sku, $productId, $target, $detail . sprintf( ' (was %d)', $stock ), 'reconcile-init' );
            $sum['fixed']++;
        } elseif ( $newPending > 0 ) {
            $this->log->log( $sku, 'reconcile-init', $detail );
        }
        $sum['shop_sold_open'] += $newPending;
    }

    /**
     * First sighting of a listing that is offline on Discogs (Draft, Expired,
     * …). Versions up to 0.4 paused a whole multi-copy listing after a shop
     * sale, so this is exactly where old sales hide: the evidence is recorded
     * now, with the quantity, so it still counts when the listing comes back
     * For Sale. The stock is left to the caller's rules.
     *
     * @return array{0:int,1:int} the new pending, of which from shop orders
     */
    private function firstSightingOffline( string $sku, int $productId, array $product, string $status, int $qty, int $stock, int $pending, ?string $posted ): array {
        list( $newPending, $orders, $byHand ) = $this->evidence( $productId, $product, $qty, $stock, $pending, $posted );
        if ( $newPending > 0 ) {
            $this->log->log( $sku, 'reconcile-init', sprintf(
                'first read: Discogs %d (%s), shop %d, %s',
                $qty, $status, $stock, $this->why( $newPending, $orders, $byHand )
            ) );
        }
        return array( $newPending, $orders );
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
        if ( $sum['brake'] ) {
            return $line . ' — safety brake on, the missing records were left untouched';
        }
        $line .= sprintf( ': %d gone, %d could not be checked', $sum['gone'], $sum['error'] );
        if ( ! empty( $sum['details'] ) ) {
            $line .= sprintf( '; record details (condition, cat. no., release) filled in for %d product%s', $sum['details'], 1 === (int) $sum['details'] ? '' : 's' );
        }
        return $line;
    }

    /** "1 unreflected shop-side removal" / "2 unreflected shop-side removals". */
    private function removals( int $n ): string {
        return sprintf( '%d unreflected shop-side removal%s', $n, 1 === $n ? '' : 's' );
    }
}
