<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The change log is stored in English: the plugin reads some of its lines
 * back as data, and the background jobs that write most of them run without
 * a user. The lines that ask the shop owner to do something are shown in the
 * shop's language instead (0.7.6), also lines written before an update:
 * translate() recognises a stored line by its English format and fills in
 * the translated one with the same values. Any other line is shown as it is.
 *
 * Each English format below is the text the plugin writes, character for
 * character (LogTextTest checks that every piece of it still occurs in the
 * plugin's code). A value that is itself one of these sentences (the reason
 * in a migration-review line) is translated as well.
 */
class RecordToko_Log_Text {

    /** @var array<int,array>|null English format => translation, built once per request */
    private static $texts = null;

    /**
     * Pairs of the English format as written and its translation: a string,
     * or a plural from _n_noop() that follows the first value. A third
     * element lists the values (1 = the first) the translation gets, when
     * not all: the English word "copy"/"copies" is the plural's business.
     *
     * @return array<int,array{0:string,1:string|array,2?:int[]}>
     */
    private static function texts(): array {
        if ( null !== self::$texts ) {
            return self::$texts;
        }
        self::$texts = array(
            // Conflicts.
            array(
                'sold on Discogs but already sold out in the shop — first paid wins — consider cancelling Discogs order %s (Item Unavailable) if the shop order was paid first',
                /* translators: %s: Discogs order number. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
                __( 'sold on Discogs but already sold out in the shop — first paid wins — consider cancelling Discogs order %s (Item Unavailable) if the shop order was paid first', 'recordtoko' ),
            ),
            array(
                'listing already sold on Discogs — double sale, first paid wins; consider cancelling one order',
                __( 'listing already sold on Discogs — double sale, first paid wins; consider cancelling one order', 'recordtoko' ),
            ),
            array(
                'sold in the shop and on Discogs (listing %d is Sold there too) — first paid wins; cancel one of the orders',
                /* translators: %d: Discogs listing number */
                __( 'sold in the shop and on Discogs (listing %d is Sold there too) — first paid wins; cancel one of the orders', 'recordtoko' ),
            ),
            // Sold by scan and elsewhere too (0.7.7), see ConflictLog; and a check of the scan app that failed.
            array(
                'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel Discogs order %2$s (Item Unavailable)',
                /* translators: 1: Discogs listing number, 2: Discogs order number, 3: date and time. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
                __( 'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel Discogs order %2$s (Item Unavailable)', 'recordtoko' ),
            ),
            array(
                'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) (confirmed on the card) — cancel Discogs order %2$s (Item Unavailable)',
                /* translators: 1: Discogs listing number, 2: Discogs order number, 3: date and time. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
                __( 'scan app: sold while Discogs listing %1$d is sold (order %2$s, %3$s UTC, not yet taken off in the shop) (confirmed on the card) — cancel Discogs order %2$s (Item Unavailable)', 'recordtoko' ),
            ),
            array(
                'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel the Discogs order (Item Unavailable)',
                /* translators: %d: Discogs listing number. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
                __( 'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) — first paid wins: take the record back and undo the scan, or cancel the Discogs order (Item Unavailable)', 'recordtoko' ),
            ),
            array(
                'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) (confirmed on the card) — cancel the Discogs order (Item Unavailable)',
                /* translators: %d: Discogs listing number. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
                __( 'scan app: sold while Discogs listing %d is sold (not yet taken off in the shop) (confirmed on the card) — cancel the Discogs order (Item Unavailable)', 'recordtoko' ),
            ),
            array(
                'scan app: sold while webshop order %1$s holds this record (%2$s) — check that order and cancel or refund it',
                /* translators: 1: webshop order number, 2: paid, being paid or unpaid */
                __( 'scan app: sold while webshop order %1$s holds this record (%2$s) — check that order and cancel or refund it', 'recordtoko' ),
            ),
            array(
                'scan app: sold while a webshop customer is paying for this record — check the webshop orders and cancel or refund that one',
                __( 'scan app: sold while a webshop customer is paying for this record — check the webshop orders and cancel or refund that one', 'recordtoko' ),
            ),
            array(
                'scan app: sale scanned %1$s UTC not booked: already sold (%2$s) — the record was handed over; cancel or refund the other sale',
                /* translators: 1: date and time, 2: the other sale, for example "webshop order 1234, 2026-12-10 14:00 UTC" */
                __( 'scan app: sale scanned %1$s UTC not booked: already sold (%2$s) — the record was handed over; cancel or refund the other sale', 'recordtoko' ),
            ),
            array(
                'scan app: sale scanned %1$s UTC not booked: already sold by scan at %2$s UTC — count the copies of this record',
                /* translators: 1 and 2: dates and times */
                __( 'scan app: sale scanned %1$s UTC not booked: already sold by scan at %2$s UTC — count the copies of this record', 'recordtoko' ),
            ),
            array(
                'scan app: sale scanned %s UTC not booked: the shop had none left — the record was handed over; check the stock and the orders',
                /* translators: %s: date and time */
                __( 'scan app: sale scanned %s UTC not booked: the shop had none left — the record was handed over; check the stock and the orders', 'recordtoko' ),
            ),
            array(
                'webshop order %1$s, %2$s UTC',
                /* translators: 1: order number, 2: date and time */
                __( 'webshop order %1$s, %2$s UTC', 'recordtoko' ),
            ),
            array(
                'Discogs order %1$s, %2$s UTC',
                /* translators: 1: order number, 2: date and time */
                __( 'Discogs order %1$s, %2$s UTC', 'recordtoko' ),
            ),
            array(
                'Discogs, %s UTC',
                /* translators: %s: date and time */
                __( 'Discogs, %s UTC', 'recordtoko' ),
            ),
            array(
                'paid',
                /* translators: of a webshop order */
                __( 'paid', 'recordtoko' ),
            ),
            array(
                'being paid',
                /* translators: of a webshop order */
                __( 'being paid', 'recordtoko' ),
            ),
            array(
                'unpaid',
                /* translators: of a webshop order */
                __( 'unpaid', 'recordtoko' ),
            ),
            array(
                'scan app: the webshop orders could not be checked (%s)',
                /* translators: %s: an error message */
                __( 'scan app: the webshop orders could not be checked (%s)', 'recordtoko' ),
            ),
            array(
                'scan app: the Discogs price could not be brought up to date (%s)',
                /* translators: %s: an error message */
                __( 'scan app: the Discogs price could not be brought up to date (%s)', 'recordtoko' ),
            ),
            array(
                'scan app: the media/sleeve condition could not be brought up to date (%s)',
                /* translators: %s: an error message */
                __( 'scan app: the media/sleeve condition could not be brought up to date (%s)', 'recordtoko' ),
            ),
            array(
                'scan app: the storage location could not be brought up to date (%s)',
                /* translators: %s: an error message */
                __( 'scan app: the storage location could not be brought up to date (%s)', 'recordtoko' ),
            ),
            // Something to do by hand on Discogs.
            array(
                'Discogs did not accept a quantity change for listing %d (still %d) — lower it to %d by hand',
                /* translators: 1: Discogs listing number, 2: the quantity it still has, 3: the quantity to set by hand */
                __( 'Discogs did not accept a quantity change for listing %1$d (still %2$d) — lower it to %3$d by hand', 'recordtoko' ),
            ),
            array(
                'Discogs changed your own fields of listing %d with this edit — put them back by hand: %s',
                /* translators: 1: Discogs listing number, 2: the fields that changed, with their old and new values */
                __( 'Discogs changed your own fields of listing %1$d with this edit — put them back by hand: %2$s', 'recordtoko' ),
            ),
            array(
                'listing %d left as it is: RecordToko has not read its quantity on Discogs yet, the shop has %d for sale now — if it is offline on Discogs, put it back by hand with the right quantity',
                /* translators: 1: Discogs listing number, 2: copies for sale in the shop */
                __( 'listing %1$d left as it is: RecordToko has not read its quantity on Discogs yet, the shop has %2$d for sale now — if it is offline on Discogs, put it back by hand with the right quantity', 'recordtoko' ),
            ),
            array(
                'listing %d not put back on sale automatically: it held %d copies on Discogs, the shop has %d for sale now — if it is offline on Discogs, put it back by hand with the right quantity',
                /* translators: 1: Discogs listing number, 2: copies the listing held, 3: copies for sale in the shop */
                __( 'listing %1$d not put back on sale automatically: it held %2$d copies on Discogs, the shop has %3$d for sale now — if it is offline on Discogs, put it back by hand with the right quantity', 'recordtoko' ),
            ),
            array(
                'listed from the shop with %d copies, Discogs holds %d — raise the quantity on Discogs; the shop keeps %d until then%s',
                /* translators: 1: copies in the shop, 2: copies on Discogs, 3: copies the shop keeps, 4: an optional note in English, or nothing */
                __( 'listed from the shop with %1$d copies, Discogs holds %2$d — raise the quantity on Discogs; the shop keeps %3$d until then%4$s', 'recordtoko' ),
            ),
            array(
                'listing %d: Discogs refuses your access token (HTTP %d), so the shop sale is not sent again — replace the token, then take the listing offline or lower its quantity on Discogs by hand',
                /* translators: 1: Discogs listing number, 2: HTTP status code Discogs answered with, e.g. 401 */
                __( 'listing %1$d: Discogs refuses your access token (HTTP %2$d), so the shop sale is not sent again — replace the token, then take the listing offline or lower its quantity on Discogs by hand', 'recordtoko' ),
            ),
            // Something to check in the shop.
            array(
                'Discogs listing %d carries the id of shop product %s as its reference, so it looks made from that product, which is not linked to it (after a database restore, for example) — not added to the shop, so the record is not offered twice. Sell it in one place: take the listing offline on Discogs and list the product again from the List tab, or delete the product and import the listing on the Import tab. If that reference is your own number and only happens to equal the product id, import the listing on the Import tab and keep the product',
                /* translators: 1: Discogs listing number, 2: the shop product: its name and, in English, its id ("product 77"). "List tab" and "Import tab" are RecordToko's own tabs: use the same names as there. */
                __( 'Discogs listing %1$d carries the id of shop product %2$s as its reference, so it looks made from that product, which is not linked to it (after a database restore, for example) — not added to the shop, so the record is not offered twice. Sell it in one place: take the listing offline on Discogs and list the product again from the List tab, or delete the product and import the listing on the Import tab. If that reference is your own number and only happens to equal the product id, import the listing on the Import tab and keep the product', 'recordtoko' ),
            ),
            array(
                'stock is not managed in WooCommerce for this record, so the shop cannot follow Discogs (%d) — turn on stock management on the product',
                /* translators: %d: copies on Discogs */
                __( 'stock is not managed in WooCommerce for this record, so the shop cannot follow Discogs (%d) — turn on stock management on the product', 'recordtoko' ),
            ),
            array(
                'listing %d is for sale on Discogs again (a cancelled order?), but %s — not linked back automatically; check the record and the listing',
                /* translators: 1: Discogs listing number, 2: the reason, in English */
                __( 'listing %1$d is for sale on Discogs again (a cancelled order?), but %2$s — not linked back automatically; check the record and the listing', 'recordtoko' ),
            ),
            array(
                '%d linked records are missing from the Discogs inventory (%d%% of %d) and %s — looks like an API problem, left them untouched; will retry tomorrow',
                /* translators: 1: records missing, 2: percentage of the linked records (keep the %% sign), 3: linked records, 4: what the check of a few of them found, in English (e.g. "listing 123 is still on Discogs") */
                __( '%1$d linked records are missing from the Discogs inventory (%2$d%% of %3$d) and %4$s — looks like an API problem, left them untouched; will retry tomorrow', 'recordtoko' ),
            ),
            // A till or another plugin changed the stock (0.7.6).
            array(
                '%1$d %2$s left the shop without an order (stock written by another plugin, such as a till; now %3$d) — booked like a hand edit',
                /* translators: 1: number of copies, 2: shop stock now */
                _n_noop(
                    '%1$d copy left the shop without an order (stock written by another plugin, such as a till; now %2$d) — booked like a hand edit',
                    '%1$d copies left the shop without an order (stock written by another plugin, such as a till; now %2$d) — booked like a hand edit',
                    'recordtoko'
                ),
                array( 1, 3 ),
            ),
            array(
                '%1$d %2$s came back in the shop without an order (stock written by another plugin, such as a till; now %3$d) — booked like a hand edit',
                /* translators: 1: number of copies, 2: shop stock now */
                _n_noop(
                    '%1$d copy came back in the shop without an order (stock written by another plugin, such as a till; now %2$d) — booked like a hand edit',
                    '%1$d copies came back in the shop without an order (stock written by another plugin, such as a till; now %2$d) — booked like a hand edit',
                    'recordtoko'
                ),
                array( 1, 3 ),
            ),
            // The 0.6.0 update repair (the admin notice sends the seller to these lines).
            array(
                'check by hand: the first read under 0.5.0/0.5.1 (Discogs %d, shop %d) recorded %d shop-side removals, which may include removals that never happened (versions up to 0.4 always put 1 copy in the shop). %s, so the plugin cannot tell phantom from real sales and kept %d open. Count the copies you have and set the shop stock by hand.',
                /* translators: 1: copies on Discogs then, 2: copies in the shop then, 3: removals recorded, 4: the reason (one of the sentences that follow), 5: removals kept open */
                __( 'check by hand: the first read under 0.5.0/0.5.1 (Discogs %1$d, shop %2$d) recorded %3$d shop-side removals, which may include removals that never happened (versions up to 0.4 always put 1 copy in the shop). %4$s, so the plugin cannot tell phantom from real sales and kept %5$d open. Count the copies you have and set the shop stock by hand.', 'recordtoko' ),
            ),
            array(
                'That first read saw %d copies in the shop, so the stock was managed by hand and those removals may be real',
                /* translators: %d: copies in the shop */
                __( 'That first read saw %d copies in the shop, so the stock was managed by hand and those removals may be real', 'recordtoko' ),
            ),
            array(
                'The product is not published or does not manage its stock, so its empty shop proves nothing either way',
                __( 'The product is not published or does not manage its stock, so its empty shop proves nothing either way', 'recordtoko' ),
            ),
            array(
                'Something happened to this record since then (see its log lines)',
                __( 'Something happened to this record since then (see its log lines)', 'recordtoko' ),
            ),
            array(
                'The record changed since then (now Discogs %d, shop %d)',
                /* translators: 1: copies on Discogs now, 2: copies in the shop now */
                __( 'The record changed since then (now Discogs %1$d, shop %2$d)', 'recordtoko' ),
            ),
        );
        return self::$texts;
    }

    /**
     * The English formats that are shown translated.
     *
     * @return string[]
     */
    public static function formats(): array {
        return array_column( self::texts(), 0 );
    }

    /** A stored log line in the shop's language when it is one that asks for action; otherwise as it is. */
    public static function translate( string $detail ): string {
        if ( '' === $detail ) {
            return $detail;
        }
        foreach ( self::texts() as $text ) {
            $values = self::values( $text[0], $detail );
            if ( null === $values ) {
                continue;
            }
            if ( isset( $text[2] ) ) {
                $values = array_values( array_intersect_key( $values, array_flip( array_map( static function ( $n ) { return (int) $n - 1; }, $text[2] ) ) ) );
            }
            foreach ( $values as $i => $value ) {
                if ( ! is_numeric( $value ) ) {
                    $values[ $i ] = self::translate( $value ); // a sentence inside the line (a reason)
                }
            }
            $format = is_array( $text[1] ) ? translate_nooped_plural( $text[1], (int) $values[0], 'recordtoko' ) : (string) $text[1];
            try {
                $line = vsprintf( $format, $values );
            } catch ( \Throwable $e ) {
                return $detail; // a translation that asks for values the line does not have
            }
            return is_string( $line ) && '' !== $line ? $line : $detail;
        }
        return $detail;
    }

    /**
     * The values of $detail in the order of the format's arguments, or null
     * when $detail was not written with this format.
     *
     * @return string[]|null
     */
    private static function values( string $format, string $detail ): ?array {
        $parts = preg_split( '/(%(?:\d+\$)?[ds]|%%)/', $format, -1, PREG_SPLIT_DELIM_CAPTURE );
        $regex = '';
        $order = array();
        $next  = 0;
        foreach ( (array) $parts as $i => $part ) {
            if ( 0 === $i % 2 ) {
                $regex .= preg_quote( $part, '/' );
            } elseif ( '%%' === $part ) {
                $regex .= '%';
            } else {
                $next++;
                $order[] = preg_match( '/^%(\d+)\$/', $part, $m ) ? (int) $m[1] : $next;
                $regex  .= 'd' === substr( $part, -1 ) ? '(-?\d+)' : '(.*?)';
            }
        }
        if ( ! preg_match( '/^' . $regex . '$/su', $detail, $match ) ) {
            return null;
        }
        $values = array();
        foreach ( $order as $k => $position ) {
            $values[ $position ] = (string) $match[ $k + 1 ];
        }
        ksort( $values );
        return array_values( $values );
    }
}
