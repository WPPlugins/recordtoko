<?php
namespace RecordToko;

/**
 * Converts a weight in grams — the unit the Discogs inventory CSV always
 * uses — into whichever unit the WooCommerce store is configured to use
 * (`woocommerce_weight_unit`: g, kg, lbs, or oz), so RecordToko_WC_Product_Store
 * can hand set_weight() a value in the shop's own unit rather than assuming
 * the shop is set to grams.
 */
class WeightConverter {
    private const GRAMS_PER_UNIT = array(
        'g'  => 1.0,
        'kg' => 1000.0,
        'lb' => 453.59237,
        'lbs' => 453.59237, // the key WooCommerce actually stores for pounds
        'oz' => 28.349523125,
    );

    /**
     * @param float  $grams Weight in grams, as parsed from the inventory CSV.
     * @param string $unit  The store's `woocommerce_weight_unit` option value.
     */
    public static function gramsToUnit( float $grams, string $unit ): float {
        // Unrecognised unit (shouldn't happen — WooCommerce only offers these
        // four) falls back to kilograms, WooCommerce's own default.
        $perUnit = self::GRAMS_PER_UNIT[ $unit ] ?? self::GRAMS_PER_UNIT['kg'];
        return round( $grams / $perUnit, 4 );
    }
}
