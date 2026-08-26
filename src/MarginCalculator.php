<?php
namespace RecordToko;

/**
 * VAT margin scheme calculator for second-hand goods (EU VAT Directive
 * art. 311-343). Under the scheme VAT is due over the profit margin
 * (sale price minus purchase price, both VAT-inclusive), so:
 *
 *   VAT = margin x rate / (100 + rate)
 *
 * e.g. NL 21%: a EUR 121 margin carries EUR 21 VAT; UK 20% is the
 * well-known "one-sixth" of the margin (20/120).
 *
 * Stateless pure calculation — no constructor dependencies, no I/O.
 */
class MarginCalculator {

    /**
     * Individual (per-item) method, used e.g. in the UK.
     *
     * Each row: array( 'sale' => float, 'cost' => float|null ).
     * A row without a known cost is counted as 'missing_cost' — no VAT can
     * be computed for it. A row with a zero or negative margin yields zero
     * VAT and is NOT offset against profitable rows: the individual method
     * has no loss relief, so negative margins are excluded from the margin
     * sum as well.
     *
     * @param array<int,array{sale:float,cost:float|null}> $rows
     * @return array{sales:float,costs:float,margin:float,vat:float,items:int,missing_cost:int}
     */
    public function perItem( array $rows, float $ratePercent ): array {
        $sales       = 0.0;
        $costs       = 0.0;
        $margin      = 0.0;
        $vat         = 0.0;
        $missingCost = 0;

        foreach ( $rows as $row ) {
            $sale  = (float) ( $row['sale'] ?? 0.0 );
            $sales = round( $sales + $sale, 2 );

            // A missing key counts the same as an explicit null cost.
            if ( ! isset( $row['cost'] ) ) {
                $missingCost++;
                continue;
            }

            $cost      = (float) $row['cost'];
            $costs     = round( $costs + $cost, 2 );
            $rowMargin = round( $sale - $cost, 2 );

            if ( $rowMargin <= 0 ) {
                // No VAT and no offset under the individual method.
                continue;
            }

            $margin = round( $margin + $rowMargin, 2 );
            $vat    = round( $vat + round( $rowMargin * $ratePercent / ( 100 + $ratePercent ), 2 ), 2 );
        }

        return array(
            'sales'        => $sales,
            'costs'        => $costs,
            'margin'       => $margin,
            'vat'          => $vat,
            'items'        => count( $rows ),
            'missing_cost' => $missingCost,
        );
    }

    /**
     * Globalisation method (mandatory in NL for gramophone records),
     * computed per tax period.
     *
     * @param float $carryover Negative margin carried over from the previous
     *                         period, expressed as a positive amount.
     * @return array{margin:float,vat:float,carryover:float}
     */
    public function globalised( float $salesSum, float $purchasesSum, float $carryover, float $ratePercent ): array {
        $margin = round( $salesSum - $purchasesSum - $carryover, 2 );

        if ( $margin < 0 ) {
            return array(
                'margin'    => $margin,
                'vat'       => 0.0,
                'carryover' => round( abs( $margin ), 2 ),
            );
        }

        return array(
            'margin'    => $margin,
            'vat'       => round( $margin * $ratePercent / ( 100 + $ratePercent ), 2 ),
            'carryover' => 0.0,
        );
    }

    /**
     * The VAT fraction of the margin, e.g. 20% -> 0.166667 ("16.67% of the
     * margin"). Rounded to six decimals for display purposes.
     */
    public function vatFraction( float $ratePercent ): float {
        return round( $ratePercent / ( 100 + $ratePercent ), 6 );
    }
}
