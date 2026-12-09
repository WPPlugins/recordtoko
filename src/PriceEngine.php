<?php
namespace RecordToko;

class PriceEngine {
    private array $rule;
    public function __construct( array $rule ) { $this->rule = $rule; }

    public function calculate( ?float $discogsPrice, ?float $override ): ?float {
        if ( null !== $override ) { return $override; }
        if ( null === $discogsPrice ) { return null; }

        // exempt_below: records priced under this amount get no discount and no
        // rounding at all — the Discogs price passes through exactly (Task 6k,
        // owner input 2026-08-13). Optional key; absent/null means nothing is exempt.
        if ( isset( $this->rule['exempt_below'] ) && null !== $this->rule['exempt_below']
            && $discogsPrice < $this->rule['exempt_below'] ) {
            return round( $discogsPrice, 2 );
        }

        $price = 'percent' === $this->rule['type']
            ? $discogsPrice * ( 1 + $this->rule['amount'] / 100 )
            : $discogsPrice + $this->rule['amount'];

        // A reduction that takes the price to zero or below (a fixed amount larger than the
        // price, or -100 %) keeps the Discogs price, as the readme promises. This must run
        // before rounding: down_99 lifts anything below 0.99 to 0.99, which hid the case.
        // A floor price still controls such a record (it is applied further down).
        if ( $price <= 0 && ! isset( $this->rule['floor'] ) ) {
            return round( $discogsPrice, 2 );
        }

        $rounding = $this->rule['rounding'] ?? 'none';

        // 'psychological' (.95, always DOWN) mag een prijs nooit verhogen: onder de
        // laagste .95-trede blijft de berekende prijs staan (besluit eigenaar, 2026-07).
        // This mode is unchanged by Task 6k — kept for any rule that still uses it.
        if ( 'psychological' === $rounding && $price >= 0.95 ) {
            $base = floor( $price );
            $frac = round( $price - $base, 2 );
            $price = ( $frac >= 0.95 ) ? $base + 0.95 : max( 0.95, $base - 0.05 );
        }

        // 'up_99' is the opposite of 'psychological': it rounds UP to the next
        // ,99 and so *can* raise the computed price above the plain -9% figure —
        // that is the explicit owner decision (Task 6k, 2026-08-13), not a bug.
        // Do not merge this with 'psychological' or make it round down; the two
        // modes have intentionally opposite directions and both must stay available.
        if ( 'up_99' === $rounding ) {
            $rounded = round( $price, 2 );
            $base    = floor( $rounded );
            $target  = round( $base + 0.99, 2 );
            if ( $target < $rounded - 0.0001 ) {
                $target = round( $target + 1.0, 2 );
            }
            $price = $target;
        }

        // 'down_99' rounds DOWN to the nearest ,99 — the owner's revised decision on
        // Task 6k (2026-08-13 follow-up): up_99 was eating most of the -9%
        // discount on prices just above a whole euro (e.g. EUR10,00 -> -9% =
        // EUR9,10 -> up_99 EUR9,99 = 0.1% real discount). down_99 gives EUR8,99
        // (10.1%) instead — a real discount everywhere.
        //
        // Exact semantics: "the largest amount ending in ,99 that is <= the
        // computed price." So 10,92 -> 9,99 (NOT 10,99 — that would round up),
        // 11,00 -> 10,99, and an exact ,99 price (10,99 -> 10,99) stays put.
        // Floor at EUR0,99: a price under that has no lower ,99-tier to land on,
        // so 0,99 is the documented sensible minimum rather than going negative.
        // 'up_99' and 'down_99' are intentionally opposite and both stay available.
        if ( 'down_99' === $rounding ) {
            $rounded   = round( $price, 2 );
            $base      = floor( $rounded );
            $candidate = round( $base + 0.99, 2 );
            if ( $candidate > $rounded + 0.0001 ) {
                $candidate = round( $candidate - 1.0, 2 );
            }
            $price = max( 0.99, $candidate );
        }

        if ( isset( $this->rule['floor'] ) ) {
            $price = max( $price, $this->rule['floor'] );
        }
        // A fixed reduction larger than the Discogs price (and no floor) would give
        // a free or negative shop price: keep the Discogs price instead.
        if ( $price <= 0 ) {
            $price = $discogsPrice;
        }
        return round( $price, 2 );
    }
}
