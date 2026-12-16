<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Product-editor UI: RecordToko fields in the General panel of the
 * WooCommerce product editor.
 *
 * For products linked to a Discogs listing (meta _recordtoko_listing_id)
 * it renders an opt-out checkbox for the Discogs sync, a read-only link
 * to the listing and the price-lock checkbox (meta _recordtoko_price_lock);
 * the conditions and the release ID then say they are a copy of the
 * listing (not sent to Discogs; the daily run puts the conditions back,
 * a re-import the release ID).
 * For every product it renders the media/sleeve condition selects
 * (metas _recordtoko_media_condition / _recordtoko_sleeve_condition),
 * the Discogs release-ID field (meta _recordtoko_release_id), the
 * purchase-price field (margin bookkeeping, stored via RecordToko_Vat)
 * and the margin-scheme checkbox (meta _recordtoko_margin).
 *
 * Saving happens on woocommerce_admin_process_product_object; WooCommerce
 * verifies the product-editor nonce and capability before firing that
 * hook, and persists the product object afterwards.
 *
 * On the Products list, Quick Edit of a linked record keeps the stock as
 * it is now when the list showed another (guard_quick_edit_stock(), 0.7.6).
 */
class RecordToko_Product_Ui {

    public static function init(): void {
        $self = new self();
        add_action( 'woocommerce_product_options_general_product_data', array( $self, 'render_fields' ) );
        add_action( 'woocommerce_admin_process_product_object', array( $self, 'save_fields' ) );
        // Quick Edit from a stale Products list (0.7.6): see guard_quick_edit_stock().
        add_action( 'add_inline_data', array( $self, 'render_inline_stock' ) );
        add_action( 'woocommerce_product_quick_edit_end', array( $self, 'render_quick_edit_field' ) );
        add_action( 'admin_enqueue_scripts', array( $self, 'add_quick_edit_script' ), 20 );
        add_action( 'woocommerce_product_bulk_and_quick_edit', array( $self, 'guard_quick_edit_stock' ), 5 );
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

        $linked = null !== $product && '' !== (string) $product->get_meta( '_recordtoko_listing_id' );
        // On a linked record these are a copy of the listing, never sent to Discogs: the daily run
        // puts the conditions back to what it says (0.8.0), a re-import the release ID. Said on
        // each, so a regrade is made on Discogs.
        $from_listing = $linked
            ? array( 'description' => __( 'Copied from the Discogs listing: a change here is not sent to Discogs, and RecordToko puts back what the listing says. Change it on Discogs.', 'recordtoko' ) )
            : array();
        $release_note = $linked
            ? __( 'Copied from the Discogs listing: a change here is not sent to Discogs, and a re-import replaces it.', 'recordtoko' )
            : __( 'Links this record to a Discogs release for listing and enrichment.', 'recordtoko' );

        if ( $linked ) {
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
            ) + $from_listing
        );

        woocommerce_wp_select(
            array(
                'id'      => '_recordtoko_sleeve_condition',
                'label'   => __( 'Sleeve condition', 'recordtoko' ),
                'options' => $this->condition_options( \RecordToko\ListingComposer::sleeveConditions() ),
                'value'   => null !== $product ? (string) $product->get_meta( '_recordtoko_sleeve_condition' ) : '',
            ) + $from_listing
        );

        woocommerce_wp_text_input(
            array(
                'id'                => '_recordtoko_release_id',
                'label'             => __( 'Discogs release ID', 'recordtoko' ),
                'description'       => $release_note,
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

    /* ------------------------------------------------------------------ */
    /* Quick Edit                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * The stock a Products list row shows, in the row's hidden inline data
     * (add_inline_data), for a linked record that manages its stock. The
     * quick edit sends it back with the form, see guard_quick_edit_stock().
     *
     * @param WP_Post $post
     */
    public function render_inline_stock( $post ): void {
        if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
            return;
        }
        $product = wc_get_product( $post->ID );
        if ( ! $product instanceof WC_Product || '' === (string) $product->get_meta( '_recordtoko_listing_id' ) || ! $product->managing_stock() ) {
            return;
        }
        printf( '<div class="recordtoko_stock_shown">%s</div>', esc_html( (string) (int) $product->get_stock_quantity() ) );
    }

    /** The hidden quick-edit field the script fills with the row's shown stock. */
    public function render_quick_edit_field(): void {
        echo '<input type="hidden" name="_recordtoko_stock_shown" value="" />';
    }

    /** On the Products list: copy the row's shown stock into the quick-edit form. */
    public function add_quick_edit_script(): void {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'edit-product' !== $screen->id ) {
            return;
        }
        wp_add_inline_script(
            'woocommerce_quick-edit',
            "jQuery( function ( $ ) {\n" .
            "\t$( '#the-list' ).on( 'click', '.editinline', function () {\n" .
            "\t\tvar id = ( $( this ).closest( 'tr' ).attr( 'id' ) || '' ).replace( 'post-', '' );\n" .
            "\t\tvar shown = $( '#inline_' + id + ' .recordtoko_stock_shown' );\n" .
            "\t\t$( 'input[name=\"_recordtoko_stock_shown\"]', '.inline-edit-row' ).val( shown.length ? shown.text() : '' );\n" .
            "\t} );\n" .
            '} );'
        );
    }

    /**
     * Quick Edit posts the stock its row showed when the list was loaded,
     * also when only the price was changed, and WooCommerce writes it
     * without the check the product screen has. On a linked record a list
     * loaded before a sale then put the sold copy back in stock, and on
     * sale on Discogs (0.7.6). When the stock shown differs from the stock
     * now, the posted stock is replaced by the stock now — before
     * WooCommerce saves (priority 5) — and the Sync log says why. Without
     * the shown stock (a list from before this version) nothing changes.
     *
     * @param int $post_id
     */
    public function guard_quick_edit_stock( $post_id ): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the quick-edit nonce is verified right here, as WooCommerce does before it saves.
        if ( empty( $_REQUEST['woocommerce_quick_edit'] ) || ! isset( $_REQUEST['woocommerce_quick_edit_nonce'], $_REQUEST['_stock'], $_REQUEST['_recordtoko_stock_shown'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['woocommerce_quick_edit_nonce'] ) ), 'woocommerce_quick_edit_nonce' ) || ! current_user_can( 'edit_post', (int) $post_id ) ) {
            return;
        }
        $shown_raw = sanitize_text_field( wp_unslash( $_REQUEST['_recordtoko_stock_shown'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( '' === $shown_raw || ! is_numeric( $shown_raw ) ) {
            return;
        }
        $product = wc_get_product( (int) $post_id );
        $listing = $product instanceof WC_Product ? (int) $product->get_meta( '_recordtoko_listing_id' ) : 0;
        if ( $listing <= 0 || ! $product->managing_stock() ) {
            return;
        }
        $shown = (int) wc_stock_amount( $shown_raw );
        $now   = (int) $product->get_stock_quantity();
        if ( $shown === $now ) {
            return;
        }
        $_REQUEST['_stock'] = (string) $now;
        $_POST['_stock']    = (string) $now;
        recordtoko_container()['logger']->log( 'RTK-' . $listing, 'sync-skip', sprintf(
            'record %1$d: stock not changed by Quick Edit — the list showed %2$d, the record has %3$d now (sold or changed since the list was loaded); reload the list to change the stock',
            (int) $post_id, $shown, $now
        ) );
    }
}
