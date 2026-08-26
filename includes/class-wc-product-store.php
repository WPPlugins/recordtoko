<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WooCommerce-backed adapter for \RecordToko\ProductStore.
 */
class RecordToko_WC_Product_Store implements \RecordToko\ProductStore {
    public function findBySku( string $sku ): ?array {
        $id = wc_get_product_id_by_sku( $sku );
        if ( ! $id ) { return null; }
        $p = wc_get_product( $id );
        return array(
            'id'            => $id,
            'has_own_photo' => '1' === get_post_meta( $id, '_recordtoko_own_photo', true ),
            'owned'         => '' !== (string) get_post_meta( $id, '_recordtoko_listing_id', true ),
            'stock'         => $p ? (int) $p->get_stock_quantity() : 0,
        );
    }

    public function setStock( int $id, int $qty ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) { return; }
        $p->set_stock_quantity( $qty );
        $p->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
        RecordToko_Order_Listener::$suppress = true;
        $p->save();
        RecordToko_Order_Listener::$suppress = false;
    }

    public function create( array $def ): int {
        $p = new WC_Product_Simple();
        $this->fill( $p, $def, true );
        RecordToko_Order_Listener::$suppress = true;
        $id = $p->save();
        RecordToko_Order_Listener::$suppress = false;
        if ( ! empty( $def['image_url'] ) ) { $this->sideload( $id, $def['image_url'] ); }
        return $id;
    }

    public function update( int $id, array $def ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) { return; }
        $this->fill( $p, $def, false );
        RecordToko_Order_Listener::$suppress = true;
        $p->save();
        RecordToko_Order_Listener::$suppress = false;
        if ( ! empty( $def['image_url'] ) && ! has_post_thumbnail( $id ) ) { $this->sideload( $id, $def['image_url'] ); }
    }

    private function fill( WC_Product_Simple $p, array $def, bool $is_new ): void {
        // Name and descriptions are set once at create time; later edits in the shop are the seller's (per-field ownership).
        if ( $is_new ) {
            $p->set_name( $def['name'] );
            $p->set_description( $def['description'] . '<p class="recordtoko-attribution">' . $def['attribution_html'] . '</p>' );
            $p->set_short_description( $def['short_description'] );
        }
        $p->set_sku( $def['sku'] );
        // Price lock: a record whose price the seller fixed by hand keeps that
        // price through every re-import; only the rule-driven flow is skipped.
        $locked = ! $is_new && '1' === (string) $p->get_meta( '_recordtoko_price_lock' );
        if ( null !== $def['price'] && ! $locked ) { $p->set_regular_price( (string) $def['price'] ); }
        $p->set_status( $def['status'] );
        $p->set_manage_stock( true );
        $p->set_stock_quantity( 'publish' === $def['status'] ? 1 : 0 );
        $p->set_category_ids( $this->term_ids( $def['categories'] ) );
        $p->update_meta_data( '_recordtoko_listing_id', substr( $def['sku'], 4 ) );
        $p->update_meta_data( '_recordtoko_discogs_url', $def['discogs_url'] );
        if ( ! empty( $def['release_id'] ) ) {
            $p->update_meta_data( '_recordtoko_release_id', (int) $def['release_id'] );
        }
        if ( ! empty( $def['condition'] ) ) {
            $p->update_meta_data( '_recordtoko_media_condition', (string) $def['condition'] );
        }
        if ( ! empty( $def['sleeve_condition'] ) ) {
            $p->update_meta_data( '_recordtoko_sleeve_condition', (string) $def['sleeve_condition'] );
        }
        // Release data, not user-editable — refreshed on every sync like discogs_url above.
        $p->update_meta_data( '_recordtoko_videos', wp_json_encode( $def['videos'] ?? array() ) );
        // Weight: only touch it when the CSV actually carried a value, so a
        // weight the seller entered by hand in WooCommerce is never wiped out
        // by a listing whose weight column was blank. The CSV is always in
        // grams; convert to whatever unit this store is configured for.
        if ( null !== ( $def['weight'] ?? null ) ) {
            $unit = (string) get_option( 'woocommerce_weight_unit', 'kg' );
            $p->set_weight( (string) \RecordToko\WeightConverter::gramsToUnit( (float) $def['weight'], $unit ) );
        }
        if ( null !== ( $def['format_quantity'] ?? null ) ) {
            $p->update_meta_data( '_recordtoko_format_quantity', (int) $def['format_quantity'] );
        }
        // Reserve a per-item sync-channel toggle for a later milestone without
        // overwriting a value the user may already have set.
        if ( '' === (string) $p->get_meta( '_recordtoko_sync_to_discogs' ) ) {
            $p->update_meta_data( '_recordtoko_sync_to_discogs', '1' );
        }
    }

    private function term_ids( array $names ): array {
        $ids = array();
        foreach ( $names as $name ) {
            $t = term_exists( $name, 'product_cat' ) ?: wp_insert_term( $name, 'product_cat' );
            if ( ! is_wp_error( $t ) ) { $ids[] = (int) ( $t['term_id'] ?? $t ); }
        }
        return $ids;
    }

    private function sideload( int $post_id, string $url ): void {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $att = media_sideload_image( $url, $post_id, null, 'id' );
        if ( ! is_wp_error( $att ) ) { set_post_thumbnail( $post_id, $att ); }
    }
}
