<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Product-editor UI: RecordToko fields in the General panel of the
 * WooCommerce product editor.
 *
 * For products linked to a Discogs listing (meta _recordtoko_listing_id)
 * it renders an opt-out checkbox for the Discogs sync, a read-only link
 * to the listing and the price-lock checkbox (meta _recordtoko_price_lock).
 * For every product it renders the media/sleeve condition selects
 * (metas _recordtoko_media_condition / _recordtoko_sleeve_condition),
 * the Discogs release-ID field (meta _recordtoko_release_id), the
 * purchase-price field (margin bookkeeping, stored via RecordToko_Vat)
 * and the margin-scheme checkbox (meta _recordtoko_margin).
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
        if ( ! function_exists( 'woocommerce_wp_checkbox' ) || ! function_exists( 'woocommerce_wp_text_input' ) || ! function_exists( 'woocommerce_wp_select' ) ) {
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

            woocommerce_wp_checkbox(
                array(
                    'id'          => '_recordtoko_price_lock',
                    'label'       => __( 'Price locked', 'recordtoko' ),
                    'description' => __( 'Keeps this price through every re-import (set automatically when you edit the price by hand). Untick to let the price rule take over again.', 'recordtoko' ),
                    'value'       => '1' === (string) $product->get_meta( '_recordtoko_price_lock' ) ? 'yes' : 'no',
                )
            );
        }

        woocommerce_wp_select(
            array(
                'id'      => '_recordtoko_media_condition',
                'label'   => __( 'Media condition', 'recordtoko' ),
                'options' => $this->condition_options( \RecordToko\ListingComposer::mediaConditions() ),
                'value'   => null !== $product ? (string) $product->get_meta( '_recordtoko_media_condition' ) : '',
            )
        );

        woocommerce_wp_select(
            array(
                'id'      => '_recordtoko_sleeve_condition',
                'label'   => __( 'Sleeve condition', 'recordtoko' ),
                'options' => $this->condition_options( \RecordToko\ListingComposer::sleeveConditions() ),
                'value'   => null !== $product ? (string) $product->get_meta( '_recordtoko_sleeve_condition' ) : '',
            )
        );

        woocommerce_wp_text_input(
            array(
                'id'                => '_recordtoko_release_id',
                'label'             => __( 'Discogs release ID', 'recordtoko' ),
                'description'       => __( 'Links this record to a Discogs release for listing and enrichment.', 'recordtoko' ),
                'type'              => 'number',
                'class'             => 'short',
                'custom_attributes' => array(
                    'min'  => '1',
                    'step' => '1',
                ),
                'value'             => $this->release_id_value( $product ),
            )
        );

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
     * Select options for a Discogs condition list: an empty "not set"
     * choice followed by the grading values (stored verbatim).
     *
     * @param array<int,string> $conditions
     * @return array<string,string>
     */
    private function condition_options( array $conditions ): array {
        $options = array( '' => __( '— not set —', 'recordtoko' ) );
        foreach ( $conditions as $condition ) {
            $options[ $condition ] = $condition;
        }
        return $options;
    }

    /**
     * Field value for the Discogs release ID: the stored meta when set,
     * otherwise a suggestion parsed from the product's Discogs URL
     * (pre-0.3.0 imports stored only the URL). The suggestion is not
     * persisted until the product is saved.
     *
     * @param WC_Product|null $product
     */
    private function release_id_value( $product ): string {
        if ( null === $product ) {
            return '';
        }

        $release_id = absint( $product->get_meta( '_recordtoko_release_id' ) );
        if ( $release_id > 0 ) {
            return (string) $release_id;
        }

        $discogs_url = (string) $product->get_meta( '_recordtoko_discogs_url' );
        if ( '' !== $discogs_url && preg_match( '#/release/(\d+)#', $discogs_url, $matches ) ) {
            return $matches[1];
        }

        return '';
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
            // Explicit '1'/'0': the order-listener sets the lock automatically
            // on manual price edits, so unticking here must be able to clear it.
            $product->update_meta_data( '_recordtoko_price_lock', isset( $_POST['_recordtoko_price_lock'] ) ? '1' : '0' );
        }

        $media = isset( $_POST['_recordtoko_media_condition'] ) ? sanitize_text_field( wp_unslash( $_POST['_recordtoko_media_condition'] ) ) : '';
        if ( ! in_array( $media, \RecordToko\ListingComposer::mediaConditions(), true ) ) {
            $media = '';
        }
        $product->update_meta_data( '_recordtoko_media_condition', $media );

        $sleeve = isset( $_POST['_recordtoko_sleeve_condition'] ) ? sanitize_text_field( wp_unslash( $_POST['_recordtoko_sleeve_condition'] ) ) : '';
        if ( ! in_array( $sleeve, \RecordToko\ListingComposer::sleeveConditions(), true ) ) {
            $sleeve = '';
        }
        $product->update_meta_data( '_recordtoko_sleeve_condition', $sleeve );

        $release_raw = isset( $_POST['_recordtoko_release_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_recordtoko_release_id'] ) ) : '';
        $release_id  = absint( $release_raw );
        $product->update_meta_data( '_recordtoko_release_id', $release_id > 0 ? $release_id : '' );

        $cost_raw = isset( $_POST['_recordtoko_cost'] ) ? sanitize_text_field( wp_unslash( $_POST['_recordtoko_cost'] ) ) : '';
        $cost     = (string) wc_format_decimal( $cost_raw );
        RecordToko_Vat::set_cost( $product, '' === $cost ? null : (float) $cost );

        $product->update_meta_data( '_recordtoko_margin', isset( $_POST['_recordtoko_margin'] ) ? '1' : '0' );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}
