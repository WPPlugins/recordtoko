<?php
namespace RecordToko;

class PriceEngine {
    private array $rule;
    public function __construct( array $rule ) { $this->rule = $rule; }

    public function calculate( ?float $discogsPrice, ?float $override ): ?float {
        if ( null !== $override ) { return $override; }
        if ( null === $discogsPrice ) { return null; }
        $price = 'percent' === $this->rule['type']
            ? $discogsPrice * ( 1 + $this->rule['amount'] / 100 )
            : $discogsPrice + $this->rule['amount'];
        // Afronding mag een prijs nooit verhogen: onder de laagste .95-trede
        // blijft de berekende prijs staan (besluit eigenaar, 2026-07).
        if ( 'psychological' === ( $this->rule['rounding'] ?? 'none' ) && $price >= 0.95 ) {
            $base = floor( $price );
            $frac = round( $price - $base, 2 );
            $price = ( $frac >= 0.95 ) ? $base + 0.95 : max( 0.95, $base - 0.05 );
        }
        if ( isset( $this->rule['floor'] ) ) {
            $price = max( $price, $this->rule['floor'] );
        }
        return round( $price, 2 );
    }
}
