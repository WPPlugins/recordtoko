<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Product-editor UI: RecordToko fields in the General panel of the
 * WooCommerce product editor.
 *
 * For products linked to a Discogs listing (meta _recordtoko_listing_id)
 * it renders an opt-out checkbox for the Discogs sync and a read-only
 * link to the listing. For every product it renders the purchase-price
 * field (margin bookkeeping, stored via RecordToko_Vat) and the
 * margin-scheme checkbox (meta _recordtoko_margin).
 *
 * Saving happens on woocommerce_admin_process_product_object; WooCommerce
 * verifies the product-editor nonce and capability before firing that
 * hook, and persists the product object afterwards.
 */
class RecordToko_Product_Ui {

    public static function init(): void {
        $self = new self();
        add_action( 'woocommerce_product_options_general_product_data', array( $self, 'render_fields' ) );
        add_action( 'woocommerce_admin_process_product_object', array( $self, 'save_fields' ) );
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public function render_fields(): void {
        if ( ! function_exists( 'woocommerce_wp_checkbox' ) || ! function_exists( 'woocommerce_wp_text_input' ) ) {
            return;
        }

        global $post;
        $product = ( $post instanceof WP_Post ) ? wc_get_product( $post->ID ) : false;
        if ( ! $product instanceof WC_Product ) {
            $product = null;
        }

        echo '<div class="options_group recordtoko-product-fields">';
        echo '<p class="form-field"><strong>' . esc_html__( 'RecordToko', 'recordtoko' ) . '</strong></p>';

        if ( null !== $product && '' !== (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
            woocommerce_wp_checkbox(
                array(
                    'id'          => '_recordtoko_no_discogs',
                    'label'       => __( 'Do not offer this record on Discogs', 'recordtoko' ),
                    'description' => __( 'Catalogue data is still used, but the sync will never create, update or pause a Discogs listing for this record.', 'recordtoko' ),
                    'value'       => '0' === (string) $product->get_meta( '_recordtoko_sync_to_discogs' ) ? 'yes' : 'no',
                )
            );

            $discogs_url = (string) $product->get_meta( '_recordtoko_discogs_url' );
            if ( '' !== $discogs_url ) {
                echo '<p class="form-field recordtoko-discogs-link-field">';
                echo '<label>' . esc_html__( 'Discogs listing', 'recordtoko' ) . '</label>';
                printf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    esc_url( $discogs_url ),
                    esc_html__( 'View this listing on Discogs', 'recordtoko' )
                );
                echo '</p>';
            }
        }

        $cost = null !== $product ? RecordToko_Vat::get_cost( $product ) : null;
        woocommerce_wp_text_input(
            array(
                'id'          => '_recordtoko_cost',
                'label'       => __( 'Purchase price', 'recordtoko' ),
                'description' => __( 'What you paid for this item (incl. any VAT). Needed for the second-hand margin scheme report.', 'recordtoko' ),
                'type'        => 'text',
                'class'       => 'wc_input_price short',
                'value'       => null === $cost ? '' : wc_format_localized_price( $cost ),
            )
        );

        woocommerce_wp_checkbox(
            array(
                'id'    => '_recordtoko_margin',
                'label' => __( 'Margin-scheme item (second-hand, bought without deductible VAT)', 'recordtoko' ),
                'value' => $this->margin_checkbox_value( $product ),
            )
        );

        echo '</div>';
    }

    /**
     * Checkbox state for the margin-scheme flag: the product meta when it
     * has been set ('1'/'0'), otherwise the shop-wide default from the VAT
     * settings (which itself defaults to '1').
     *
     * @param WC_Product|null $product
     */
    private function margin_checkbox_value( $product ): string {
        $meta = null !== $product ? (string) $product->get_meta( '_recordtoko_margin' ) : '';
        if ( '' === $meta ) {
            $settings = (array) get_option( 'recordtoko_vat_settings', array() );
            $meta     = ( isset( $settings['margin_default'] ) && '0' === (string) $settings['margin_default'] ) ? '0' : '1';
        }
        return '1' === $meta ? 'yes' : 'no';
    }

    /* ------------------------------------------------------------------ */
    /* Save                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Persists the RecordToko fields onto the product object. WooCommerce
     * has already verified the product-editor nonce and capability before
     * this hook fires, and calls $product->save() after it — so this method
     * only sanitizes input and updates the object.
     *
     * @param WC_Product $product
     */
    public function save_fields( $product ): void {
        if ( ! $product instanceof WC_Product ) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product-editor nonce (woocommerce_save_data) before firing woocommerce_admin_process_product_object.
        if ( '' !== (string) $product->get_meta( '_recordtoko_listing_id' ) ) {
            $product->update_meta_data( '_recordtoko_sync_to_discogs', isset( $_POST['_recordtoko_no_discogs'] ) ? '0' : '1' );
        }

        $cost_raw = isset( $_POST['_recordtoko_cost'] ) ? sanitize_text_field( wp_unslash( $_POST['_recordtoko_cost'] ) ) : '';
        $cost     = (string) wc_format_decimal( $cost_raw );
        RecordToko_Vat::set_cost( $product, '' === $cost ? null : (float) $cost );

        $product->update_meta_data( '_recordtoko_margin', isset( $_POST['_recordtoko_margin'] ) ? '1' : '0' );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}
