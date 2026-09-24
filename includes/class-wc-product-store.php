<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WooCommerce-backed adapter for \RecordToko\ProductStore.
 *
 * Copies model (per product, all in postmeta):
 *   _recordtoko_pending         shop-side removals not yet reflected on Discogs
 *   _recordtoko_last_qty        Discogs quantity last read for the listing
 *   _recordtoko_sales_since     Discogs sales applied since the last reconcile
 *   _recordtoko_last_shop_stock stock as last written by this plugin, so the
 *                               order listener can tell a manual edit apart
 *   _recordtoko_listing_history JSON list of archived links {listing_id, detached_at}
 *   _recordtoko_listing_status  'draft'/'for_sale', written by the List tab only:
 *                               marks a record the seller listed from the shop
 *                               (read here, never written)
 */
class RecordToko_WC_Product_Store implements \RecordToko\ProductStore {
    /** Counters kept as non-negative ints in postmeta, keyed by the ProductStore field name. */
    const COUNTER_META = array(
        'pending'     => '_recordtoko_pending',
        'last_qty'    => '_recordtoko_last_qty',
        'sales_since' => '_recordtoko_sales_since',
    );

    public function findBySku( string $sku ): ?array {
        $id = wc_get_product_id_by_sku( $sku );
        if ( ! $id ) {
            $id = $this->find_by_listing_meta( $sku );
        }
        if ( ! $id ) { return null; }
        $p = wc_get_product( $id );
        return array(
            'id'            => $id,
            'has_own_photo' => '1' === get_post_meta( $id, '_recordtoko_own_photo', true ),
            'owned'         => '' !== (string) get_post_meta( $id, '_recordtoko_listing_id', true ),
            'stock'         => $p ? (int) $p->get_stock_quantity() : 0,
            'pending'       => $this->counter( $id, 'pending' ),
            'last_qty'      => $this->counter( $id, 'last_qty' ),
            'sales_since'   => $this->counter( $id, 'sales_since' ),
            // 'draft' is written by the List tab / bulk lister on creation and flipped to
            // 'for_sale' on publish; the import never sets it (see fill()).
            'in_review'     => 'draft' === (string) get_post_meta( $id, '_recordtoko_listing_status', true ),
        );
    }

    /**
     * Fallback for products the shop owner created and then listed from the
     * List tab: those carry the listing id in _recordtoko_listing_id but keep
     * their own (or no) SKU, so the RTK-{listing_id} SKU lookup misses them.
     * Trashed products are left alone, like wc_get_product_id_by_sku() does.
     */
    private function find_by_listing_meta( string $sku ): int {
        if ( 0 !== strpos( $sku, 'RTK-' ) ) { return 0; }
        $listing_id = (string) substr( $sku, 4 );
        if ( '' === $listing_id ) { return 0; }
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'any', // every status except trash and auto-draft
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_key'       => '_recordtoko_listing_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- exact match on the plugin's own link key; only reached when the SKU lookup misses.
                'meta_value'     => $listing_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single indexed value, one result.
            )
        );
        return ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
    }

    private function counter( int $id, string $field ): int {
        return max( 0, (int) get_post_meta( $id, self::COUNTER_META[ $field ], true ) );
    }

    public function setStock( int $id, int $qty ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) { return; }
        $p->set_stock_quantity( $qty );
        $p->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
        $p->update_meta_data( '_recordtoko_last_shop_stock', $qty );
        $this->save_quietly( $p );
    }

    /**
     * Saves with the order listener muted, so the plugin's own writes never
     * echo back to Discogs. try/finally: a failing save (WC_Data_Exception on
     * a SKU clash, for instance) must not leave the listener muted for the
     * rest of the request — the import catches per row and carries on.
     */
    private function save_quietly( WC_Product $p ): int {
        RecordToko_Order_Listener::$suppress = true;
        try {
            return (int) $p->save();
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
    }

    public function updateSyncState( int $id, array $fields ): void {
        foreach ( self::COUNTER_META as $field => $meta_key ) {
            if ( array_key_exists( $field, $fields ) ) {
                update_post_meta( $id, $meta_key, max( 0, (int) $fields[ $field ] ) );
            }
        }
        // Detach last, so the counter removal below wins over any counters passed alongside.
        if ( ! empty( $fields['detach'] ) ) {
            $this->detach( $id );
        }
    }

    /**
     * Archives the current listing link and clears everything tied to it. The
     * SKU stays as it is: it is the product's identity in the shop, and the
     * next listing of this record gets a fresh link via _recordtoko_listing_id.
     */
    private function detach( int $id ): void {
        $listing_id = (string) get_post_meta( $id, '_recordtoko_listing_id', true );
        if ( '' !== $listing_id ) {
            $history = json_decode( (string) get_post_meta( $id, '_recordtoko_listing_history', true ), true );
            if ( ! is_array( $history ) ) { $history = array(); }
            $history[] = array( 'listing_id' => (int) $listing_id, 'detached_at' => gmdate( 'c' ) );
            update_post_meta( $id, '_recordtoko_listing_history', wp_slash( wp_json_encode( array_values( $history ) ) ) );
        }
        foreach ( array(
            '_recordtoko_listing_id',
            '_recordtoko_listing_status',
            '_recordtoko_last_pushed_price',
            '_recordtoko_pending',
            '_recordtoko_last_qty',
            '_recordtoko_sales_since',
        ) as $meta_key ) {
            delete_post_meta( $id, $meta_key );
        }
    }

    /** Upper bound for linkedProducts(); a shop with more linked records than this is out of scope for the daily pass. */
    const LINKED_CAP = 5000;

    /**
     * Every product linked to a Discogs listing (_recordtoko_listing_id set
     * and not empty), for the reconcile's missing-listing pass. Trashed and
     * auto-draft products are left out (post_status 'any'), like everywhere
     * else in this adapter.
     *
     * Two queries in total, whatever the shop size: WP_Query fetches only
     * the ids (it does not prime the meta cache in 'ids' mode), then
     * update_meta_cache() loads the postmeta of all those ids in one go, so
     * the get_post_meta() reads per product below are served from memory.
     * wc_get_product() per row was rejected on purpose: 5000 product
     * objects for four meta values is far heavier than one meta query.
     *
     * sku is the product's own WooCommerce SKU; a linked product without one
     * (possible for a record listed from the shop) gets the RTK-{listing_id}
     * form instead, so findBySku() resolves every returned sku.
     *
     * @return array<int,array{id:int,sku:string,listing_id:int,stock:int}>
     */
    public function linkedProducts(): array {
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'any', // every status except trash and auto-draft
                'posts_per_page' => self::LINKED_CAP,
                'orderby'        => 'ID',
                'order'          => 'ASC',
                'fields'         => 'ids',
                'no_found_rows'  => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once a day, on the plugin's own link key; selecting linked products is the point of this query.
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'compare' => 'EXISTS',
                    ),
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'value'   => '',
                        'compare' => '!=',
                    ),
                ),
            )
        );
        $ids = array_map( 'intval', (array) $query->posts );
        if ( empty( $ids ) ) {
            return array();
        }
        update_meta_cache( 'post', $ids );

        $out = array();
        foreach ( $ids as $id ) {
            $listing_id = (int) get_post_meta( $id, '_recordtoko_listing_id', true );
            if ( $listing_id <= 0 ) {
                continue; // non-numeric leftovers are not a link
            }
            $sku = (string) get_post_meta( $id, '_sku', true );
            if ( '' === $sku ) {
                $sku = 'RTK-' . $listing_id;
            }
            $out[] = array(
                'id'         => $id,
                'sku'        => $sku,
                'listing_id' => $listing_id,
                'stock'      => max( 0, (int) get_post_meta( $id, '_stock', true ) ),
            );
        }
        return $out;
    }

    public function create( array $def ): int {
        $p = new WC_Product_Simple();
        $this->fill( $p, $def, true );
        $id = $this->save_quietly( $p );
        if ( ! empty( $def['image_url'] ) ) { $this->sideload( $id, $def['image_url'] ); }
        return $id;
    }

    public function update( int $id, array $def ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) { return; }
        $this->fill( $p, $def, false );
        $this->save_quietly( $p );
        if ( ! empty( $def['image_url'] ) && ! has_post_thumbnail( $id ) ) { $this->sideload( $id, $def['image_url'] ); }
    }

    private function fill( WC_Product_Simple $p, array $def, bool $is_new ): void {
        // Name and descriptions are set once at create time; later edits in the shop are the seller's (per-field ownership).
        if ( $is_new ) {
            $p->set_name( $def['name'] );
            $p->set_description( $def['description'] . '<p class="recordtoko-attribution">' . $def['attribution_html'] . '</p>' );
            $p->set_short_description( $def['short_description'] );
        }
        // A record listed from the shop (List tab; _recordtoko_listing_status
        // 'draft' → 'for_sale', a key the import never sets) is the seller's
        // own product, reached here through the listing-id fallback in
        // findBySku(): its SKU, price and categories are theirs, and while
        // the listing is still an unpublished Draft the import leaves status
        // and stock alone too — Discogs does not sell it yet, so drafting or
        // emptying it in the shop would be wrong.
        $listing_status   = ! $is_new ? (string) $p->get_meta( '_recordtoko_listing_status' ) : '';
        $listed_from_shop = '' !== $listing_status;
        $in_review        = 'draft' === $listing_status && 'publish' !== $def['status'];
        // SKU: set on creation, refreshed later only while it is one of ours
        // (RTK-…, e.g. a record relisted under a new listing id) or empty.
        $current_sku = (string) $p->get_sku();
        if ( '' === $current_sku || 0 === strpos( $current_sku, 'RTK-' ) ) {
            $p->set_sku( $def['sku'] );
        }
        // Price lock: a record whose price the seller fixed by hand (or set
        // themselves when listing it from the shop) keeps that price through
        // every re-import; only the rule-driven flow is skipped.
        $locked = ! $is_new && ( $listed_from_shop || '1' === (string) $p->get_meta( '_recordtoko_price_lock' ) );
        if ( null !== $def['price'] && ! $locked ) { $p->set_regular_price( (string) $def['price'] ); }
        if ( ! $in_review ) {
            $p->set_status( $def['status'] );
            $p->set_manage_stock( true );
            // Stock: the ImportRunner decides the target under the copies model
            // ($def['stock']); the old one-copy rule stays as a fallback for callers
            // that do not carry it.
            $stock = array_key_exists( 'stock', $def )
                ? max( 0, (int) $def['stock'] )
                : ( 'publish' === $def['status'] ? 1 : 0 );
            $p->set_stock_quantity( $stock );
            $p->update_meta_data( '_recordtoko_last_shop_stock', $stock );
        }
        if ( array_key_exists( 'last_qty', $def ) ) {
            $p->update_meta_data( '_recordtoko_last_qty', max( 0, (int) $def['last_qty'] ) );
        }
        if ( $is_new ) {
            $p->update_meta_data( '_recordtoko_pending', 0 );
        }
        if ( ! $listed_from_shop ) {
            $p->set_category_ids( $this->term_ids( $def['categories'] ) );
        }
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
