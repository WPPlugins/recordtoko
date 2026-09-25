<?php
namespace RecordToko;

/**
 * One-time repair (0.6.0) for installs that ran 0.5.0 or 0.5.1.
 *
 * Their first read took the shop as truth: pending = N − shop stock. For a
 * record imported by 0.4 or earlier (always 1 copy in the shop) that turned
 * every extra Discogs copy into a "shop-side removal" that never happened,
 * and the stock stayed at 1 for good (target N − pending).
 *
 * The first read left a log line behind with the three numbers it saw. When
 * the record is untouched since — same pending, same Discogs quantity, same
 * shop stock, and nothing in the log or in the shop orders — and that first
 * read saw the state an old import leaves (at most 1 copy in the shop; 2 or
 * more means the seller managed the stock by hand, so the gap can be real
 * sales at home), the phantom is
 * exactly what that first read recorded beyond the evidence the 0.6.0 first
 * read accepts (shop orders never booked, one copy for an empty shop), and
 * pending is set to that evidence.
 *
 * Anything else means real events may be mixed in (a sale booked since, the
 * seller lowering the quantity, a hand edit), and phantom and real removals
 * can no longer be told apart. Then nothing is taken away: pending stays,
 * plus any copy that is visibly missing without a booking, and the record
 * is flagged for a manual check. Sold is sold: the repair lowers pending only
 * when it can prove the removals never happened.
 */
final class FirstReadRepair {
    /**
     * Reads the detail of a 'reconcile-init' log line as 0.5.0/0.5.1 wrote it,
     * e.g. "first read: Discogs 12, shop 1 → 11 unreflected shop-side removals recorded".
     * Lines in any other format (0.6.0 and later) give null.
     *
     * @return array{qty:int,stock:int,pending:int}|null
     */
    public static function parseInitDetail( string $detail ): ?array {
        if ( ! preg_match( '/^first read: Discogs (\d+), shop (\d+) → (\d+) unreflected shop-side removals? recorded$/u', $detail, $m ) ) {
            return null;
        }
        return array( 'qty' => (int) $m[1], 'stock' => (int) $m[2], 'pending' => (int) $m[3] );
    }

    /**
     * @param array $now             current bookkeeping: pending, stock, last_qty, sales_since
     * @param array $init            parsed first-read line (parseInitDetail())
     * @param int   $orders          copies in paid shop orders never booked (placed before 0.5.0)
     * @param bool  $quiet           the log shows nothing for this record after the first read
     *                               (imports aside) and no shop order was booked for it
     * @param bool  $stockMaintained false while practice mode for the shop is on: the stock is
     *                               then not kept at N − pending
     * @return array{pending:int,review:bool} review: left for a manual check
     */
    /**
     * Can the repair prove what is phantom? Only for a record untouched since
     * the old first read, and only when that first read saw what a 0.4
     * import leaves behind: at most one copy in the shop.
     */
    public static function isUntouched( array $now, array $init, bool $quiet ): bool {
        return $quiet
            && $init['stock'] <= 1
            && max( 0, (int) ( $now['pending'] ?? 0 ) ) === $init['pending']
            && (int) ( $now['last_qty'] ?? 0 ) === $init['qty']
            && (int) ( $now['stock'] ?? 0 ) === $init['stock'];
    }

    /**
     * @param bool  $shopCopyCounts  the product is published and manages its stock, so an empty
     *                               shop at the first read can be a copy sold by hand (as in
     *                               ReconcileRunner::evidence()); false: it is the import default
     */
    public static function repair( array $now, array $init, int $orders, bool $quiet, bool $stockMaintained, bool $shopCopyCounts = true ): array {
        $pending    = max( 0, (int) ( $now['pending'] ?? 0 ) );
        $stock      = (int) ( $now['stock'] ?? 0 );
        $lastQty    = (int) ( $now['last_qty'] ?? 0 );
        $salesSince = max( 0, (int) ( $now['sales_since'] ?? 0 ) );
        $orders     = max( 0, $orders );
        // An empty shop on a product that is unpublished or does not manage its stock proves
        // nothing either way (a 0.4 Draft import, or a record sold and then unpublished):
        // the repair cannot decide, so the seller does.
        $undecidable = ! $shopCopyCounts && 0 === $init['stock'] && $init['pending'] > 0;
        if ( self::isUntouched( $now, $init, $quiet ) && ! $undecidable ) {
            $evidence = $orders + ( $shopCopyCounts ? max( 0, min( $init['qty'], 1 ) - $init['stock'] - $orders ) : 0 );
            return array( 'pending' => min( $pending, $evidence ), 'review' => false );
        }
        if ( $stockMaintained ) {
            // After a reconcile the stock is N − pending; Discogs sales since then are in
            // sales_since. Whatever else is missing was taken out without being booked.
            $gap = max( 0, $lastQty - $salesSince - $pending - $stock );
        } else {
            // Practice mode: the plugin never wrote the stock, so a drop since the first read
            // that the bookings do not explain is a removal nobody booked.
            $gap = max( 0, ( $init['stock'] - $stock ) - max( 0, $pending - $init['pending'] ) );
        }
        // Never more open than the copies Discogs can still hold.
        $cap = max( $pending, $lastQty - $salesSince );
        return array( 'pending' => min( $pending + $gap, $cap ), 'review' => true );
    }
}
