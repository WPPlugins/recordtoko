<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * VAT behaviour: margin-scheme/exempt tax status, mandatory invoice
 * mentions, purchase-price (cost) storage.
 *
 * Under the EU margin scheme for second-hand goods (Directive 2006/112/EC
 * art. 311-343) an invoice must never show a VAT amount or rate — only the
 * mandatory country-specific mention. Tax status is therefore enforced
 * dynamically through the get_tax_status filters, so already-imported
 * products follow the current VAT mode immediately, without a migration.
 */
class RecordToko_Vat {

    const OPTION = 'recordtoko_vat_settings';

    public static function init(): void {
        add_filter( 'woocommerce_product_get_tax_status', array( __CLASS__, 'filter_tax_status' ), 10, 2 );
        add_filter( 'woocommerce_product_variation_get_tax_status', array( __CLASS__, 'filter_tax_status' ), 10, 2 );
        add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'filter_price_html' ), 10, 2 );
        add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'add_order_item_mention' ), 10, 4 );
    }

    /* ------------------------------------------------------------------ */
    /* Settings                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * The VAT settings with country-aware defaults filled in.
     *
     * @return array{mode:string,country:string,method:string,rate:float,margin_default:string,notice_text:string,kor_threshold:float}
     */
    public static function settings(): array {
        $saved   = (array) get_option( self::OPTION, array() );
        $country = isset( $saved['country'] ) && is_string( $saved['country'] ) ? $saved['country'] : 'NL';

        return wp_parse_args(
            $saved,
            array(
                'mode'           => 'normal',
                'country'        => 'NL',
                'method'         => self::default_method( $country ),
                'rate'           => self::default_rate( $country ),
                'margin_default' => '1',
                'notice_text'    => '',
                'kor_threshold'  => 0,
            )
        );
    }

    /** Standard VAT rate per supported country. Vinyl is never reduced-rated. */
    public static function default_rate( string $country ): float {
        $rates = array(
            'NL' => 21.0,
            'BE' => 21.0,
            'DE' => 19.0,
            'FR' => 20.0,
            'UK' => 20.0,
            'EU' => 21.0,
        );
        return isset( $rates[ $country ] ) ? $rates[ $country ] : 21.0;
    }

    /**
     * Default calculation method per country: NL and BE use globalisation
     * (mandatory in NL for gramophone records, art. 4c Uitv.besch. OB 1968);
     * elsewhere the directive's per-item baseline applies (e.g. the UK).
     */
    public static function default_method( string $country ): string {
        return in_array( $country, array( 'NL', 'BE' ), true ) ? 'global' : 'item';
    }

    /**
     * The mandatory invoice mention per country. These are statutory texts
     * quoted verbatim from the national implementations and are deliberately
     * NOT passed through translation functions.
     */
    public static function default_notice( string $country ): string {
        switch ( $country ) {
            case 'NL':
                return 'Bijzondere regeling – gebruikte goederen';
            case 'BE':
                return 'Levering onderworpen aan de bijzondere regeling van belastingheffing over de winstmarge. Btw niet aftrekbaar.';
            case 'DE':
                return 'Gebrauchtgegenstände/Sonderregelung (§ 25a UStG)';
            case 'FR':
                return 'Régime particulier – Biens d\'occasion';
            case 'UK':
                return 'Margin scheme — second-hand goods';
        }
        return 'Margin scheme — second-hand goods (Art. 313 Directive 2006/112/EC)';
    }

    /** The margin-scheme mention actually used: the configured text, or the country default. */
    public static function notice(): string {
        $settings = self::settings();
        $text     = trim( (string) $settings['notice_text'] );
        return '' !== $text ? $text : self::default_notice( (string) $settings['country'] );
    }

    /** The exempt-mode mention: the configured text, or a generic small-business line. */
    public static function exempt_notice(): string {
        $settings = self::settings();
        $text     = trim( (string) $settings['notice_text'] );
        return '' !== $text ? $text : __( 'VAT exempt (small business scheme)', 'recordtoko' );
    }

    /* ------------------------------------------------------------------ */
    /* Margin classification                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Whether a product is sold under the margin scheme: the shop must be in
     * margin mode AND the product's _recordtoko_margin meta must be '1', or
     * still unset ('') while the shop default says new items are margin items.
     */
    public static function is_margin_product( $product ): bool {
        $settings = self::settings();
        if ( 'margin' !== $settings['mode'] ) {
            return false;
        }
        $meta = (string) $product->get_meta( '_recordtoko_margin' );
        if ( '1' === $meta ) {
            return true;
        }
        return '' === $meta && '1' === (string) $settings['margin_default'];
    }

    /* ------------------------------------------------------------------ */
    /* Tax status enforcement                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Forces WooCommerce tax status 'none' where the VAT mode demands it:
     * exempt mode covers every product this plugin imported (it carries a
     * _recordtoko_listing_id); margin mode covers margin products. No VAT
     * amount or rate may ever reach the customer for those items.
     *
     * @param mixed $status
     * @param mixed $product
     * @return mixed
     */
    public static function filter_tax_status( $status, $product ) {
        $settings = self::settings();

        if ( 'exempt' === $settings['mode'] ) {
            if ( '' !== (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
                return 'none';
            }
            return $status;
        }

        if ( 'margin' === $settings['mode'] && self::is_margin_product( $product ) ) {
            return 'none';
        }

        return $status;
    }

    /* ------------------------------------------------------------------ */
    /* Mandatory mention output                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Appends the mandatory margin-scheme mention to the price on the
     * frontend product/shop pages (margin mode only).
     *
     * @param string $price
     * @param mixed  $product
     */
    public static function filter_price_html( $price, $product ): string {
        $price = (string) $price;
        if ( is_admin() ) {
            return $price;
        }
        $settings = self::settings();
        if ( 'margin' !== $settings['mode'] || ! self::is_margin_product( $product ) ) {
            return $price;
        }
        // A span with display:block survives themes that strip <br> from the
        // price html (block themes render the price inline).
        return $price . ' <span class="recordtoko-vat-note" style="display:block;font-size:0.75em;opacity:0.75;">' . esc_html( self::notice() ) . '</span>';
    }

    /**
     * Stores the mandatory mention as order-item meta at checkout, so it
     * appears on the thank-you page, in the order e-mails and in invoice
     * plugins that print item meta.
     *
     * @param mixed  $item          WC_Order_Item_Product being created.
     * @param string $cart_item_key
     * @param array  $values
     * @param mixed  $order
     */
    public static function add_order_item_mention( $item, $cart_item_key, $values, $order ): void {
        $settings = self::settings();
        $mode     = (string) $settings['mode'];
        if ( 'margin' !== $mode && 'exempt' !== $mode ) {
            return;
        }
        if ( ! is_callable( array( $item, 'get_product' ) ) ) {
            return;
        }
        $product = $item->get_product();
        if ( ! $product ) {
            return;
        }

        if ( 'margin' === $mode ) {
            if ( self::is_margin_product( $product ) ) {
                $item->add_meta_data( __( 'VAT', 'recordtoko' ), self::notice() );
            }
            return;
        }

        // Exempt mode: mention on the plugin's own (Discogs-linked) products,
        // mirroring the tax-status enforcement scope above.
        if ( '' !== (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
            $item->add_meta_data( __( 'VAT', 'recordtoko' ), self::exempt_notice() );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Purchase price (cost) storage — stable contract, do not change     */
    /* ------------------------------------------------------------------ */

    /**
     * Purchase price of a product (margin bookkeeping). The plugin's own
     * meta is canonical; the WooCommerce >= 10.3 core COGS field is a
     * fallback for values entered elsewhere.
     */
    public static function get_cost( $product ): ?float {
        $meta = (string) $product->get_meta( '_recordtoko_cost' );
        if ( '' !== $meta ) {
            return (float) $meta;
        }
        if ( self::cogs_enabled() && method_exists( $product, 'get_cogs_value' ) ) {
            $v = $product->get_cogs_value();
            if ( null !== $v && '' !== (string) $v ) {
                return (float) $v;
            }
        }
        return null;
    }

    /** Stores the purchase price in our meta and mirrors it into core COGS when available. */
    public static function set_cost( $product, ?float $cost ): void {
        $product->update_meta_data( '_recordtoko_cost', null === $cost ? '' : (string) $cost );
        if ( self::cogs_enabled() && method_exists( $product, 'set_cogs_value' ) ) {
            $product->set_cogs_value( $cost );
        }
    }

    /** WooCommerce's core Cost of Goods Sold feature must be switched on before its API may be used. */
    private static function cogs_enabled(): bool {
        return class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class )
            && method_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class, 'feature_is_enabled' )
            && \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
    }
}
