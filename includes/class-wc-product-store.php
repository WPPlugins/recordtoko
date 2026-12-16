<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WooCommerce-backed adapter for \RecordToko\ProductStore.
 *
 * Copies model (per product, all in postmeta):
 *   _recordtoko_pending         shop-side removals not yet reflected on Discogs
 *   _recordtoko_last_qty        Discogs quantity last read for the listing
 *   _recordtoko_sales_since     Discogs sales applied since the last reconcile
 *   _recordtoko_extra_sold      shop-side removals of a record listed from the
 *                               shop that came from copies its unread listing
 *                               never held (0.7.1; removed with the link)
 *   _recordtoko_absorbed        what the last reconcile read took off pending
 *                               for a drop in the Discogs quantity, until the
 *                               next read (0.7.6; removed with the link)
 *   _recordtoko_last_shop_stock stock as last written by this plugin, so the
 *                               order listener can tell a manual edit apart;
 *                               the reconcile reads it too, as the stock last
 *                               seen (0.7.6: a change no hook saw)
 *   _recordtoko_listing_history JSON list of archived links {listing_id,
 *                               detached_at, open, from_shop, touched}; open =
 *                               shop-side removals still open on the listing
 *                               when it was archived, from_shop = it was listed
 *                               from the shop, touched = the stock changed
 *                               after archiving (set by the order listener on
 *                               the last entry; all since 0.7.5, see
 *                               ListingRelinkStore)
 *   _recordtoko_listing_status  'draft'/'for_sale', set by the List tab: marks a
 *                               record the seller listed from the shop. Here
 *                               only ever moved from 'draft' to 'for_sale',
 *                               when the listing is read For Sale (0.7.6: an
 *                               import row, or the reconcile via endReview())
 *   _recordtoko_discogs_price   the listing's price on Discogs, "17.50" (0.7.1)
 *   _recordtoko_discogs_currency its Discogs currency, "EUR"; '' when unknown
 *                               (both: see \RecordToko\DiscogsPrice and
 *                               discogs_price(); removed with the link)
 *   _recordtoko_price_follow_from JSON {price, currency}: the Discogs price the
 *                               shop price came from, while a change of it
 *                               that practice mode saw waits for the shop
 *                               price to follow (0.7.6, see ShopPriceStore;
 *                               removed once followed, and with the link)
 *   _recordtoko_notes           the listing notes (as typed) RecordToko last
 *                               adopted into the description's Notes line;
 *                               absent = never adopted (0.7.1, see NotesStore;
 *                               removed with the link)
 *   _recordtoko_location        the listing's private storage location on
 *                               Discogs ("Box 12"); set at every import, kept
 *                               current by the reconcile (0.7.6)
 *   _recordtoko_posted          when the listing was posted, ISO 8601 with its
 *                               zone as Discogs gives it; set at import when
 *                               known (0.7.6)
 *   _recordtoko_import_draft    '1' while the product is a draft because an
 *                               import found its listing not For Sale; the
 *                               reconcile publishes it again once the listing
 *                               is For Sale and the product holds stock (0.7.6,
 *                               see ImportDraftStore); removed when the
 *                               product leaves draft (forget_import_draft())
 *   _recordtoko_discogs_offline the listing's Discogs status while it is not for
 *                               sale ("Draft", "Expired"), as the reconcile
 *                               last read it; absent = for sale or not read
 *                               (0.7.6, for the Sync tab only, see
 *                               ListingStatusStore; removed with the link)
 */
class RecordToko_WC_Product_Store implements \RecordToko\ProductStore, \RecordToko\RecordDetailsStore, \RecordToko\RecordDetailsCheck, \RecordToko\DiscogsPriceStore, \RecordToko\NotesStore, \RecordToko\GradesStore, \RecordToko\ListingRelinkStore, \RecordToko\ListingReviewStore, \RecordToko\ImportDraftStore, \RecordToko\ListingStatusStore, \RecordToko\StockDecrementStore, \RecordToko\TrashedProductStore, \RecordToko\ListingPlaceStore, \RecordToko\RelinkFlagStore, \RecordToko\ShopPriceStore, \RecordToko\ListingSplitStore {
    /** The listing's price on Discogs and its currency (0.7.1). */
    const DISCOGS_PRICE_META    = '_recordtoko_discogs_price';
    const DISCOGS_CURRENCY_META = '_recordtoko_discogs_currency';

    /**
     * The price of the product's Discogs listing, for Fair/Shop Scan's
     * stickers (0.7.1): the stored Discogs price while the product is linked
     * to a listing, for a record listed from the shop that RecordToko has
     * not read back yet the price the shop last pushed or listed it with,
     * otherwise null (no listing linked any more, or no price known). See
     * \RecordToko\DiscogsPrice::resolve() for the rules.
     *
     * @return array{amount:float,currency:string,source:string}|null
     *   amount   the price as a number, e.g. 17.5
     *   currency ISO code: the Discogs currency ('' = unknown) for source
     *            'discogs', the shop currency for 'last_pushed' and 'target'
     *   source   'discogs' | 'last_pushed' | 'target'
     */
    public static function discogs_price( int $product_id ): ?array {
        if ( $product_id <= 0 ) {
            return null;
        }
        return \RecordToko\DiscogsPrice::resolve(
            array(
                'listing_id'        => get_post_meta( $product_id, '_recordtoko_listing_id', true ),
                'discogs_price'     => get_post_meta( $product_id, self::DISCOGS_PRICE_META, true ),
                'discogs_currency'  => get_post_meta( $product_id, self::DISCOGS_CURRENCY_META, true ),
                'listing_status'    => get_post_meta( $product_id, '_recordtoko_listing_status', true ),
                'last_pushed_price' => get_post_meta( $product_id, '_recordtoko_last_pushed_price', true ),
                'target_price'      => get_post_meta( $product_id, '_recordtoko_target_price', true ),
            ),
            function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : ''
        );
    }

    public function storedDiscogsPrice( int $id ): array {
        return array(
            'price'    => (string) get_post_meta( $id, self::DISCOGS_PRICE_META, true ),
            'currency' => (string) get_post_meta( $id, self::DISCOGS_CURRENCY_META, true ),
        );
    }

    /**
     * Plain post meta, like fillRecordDetails(): no product save, so nothing
     * is pushed to Discogs and the product's modified date stays.
     */
    public function storeDiscogsPrice( int $id, string $price, string $currency ): void {
        update_post_meta( $id, self::DISCOGS_PRICE_META, $price );
        update_post_meta( $id, self::DISCOGS_CURRENCY_META, $currency );
    }

    /**
     * See ListingReviewStore (0.7.6): plain post meta, no product save. Only a
     * record that is still under review is marked, never an imported one.
     */
    public function endReview( int $id ): void {
        if ( 'draft' === (string) get_post_meta( $id, '_recordtoko_listing_status', true ) ) {
            update_post_meta( $id, '_recordtoko_listing_status', 'for_sale' );
        }
    }

    /**
     * Where the record is stored and when its listing was posted (0.7.6, see
     * ListingPlaceStore): plain post meta, written only when it changes (the
     * posted moment only when there is none), so a daily run writes almost
     * nothing. The same keys as the import and the scan app use.
     */
    public function followListingPlace( int $id, ?string $location, ?string $posted ): bool {
        $wrote = false;
        if ( null !== $location ) {
            $location = sanitize_text_field( $location );
            if ( (string) get_post_meta( $id, '_recordtoko_location', true ) !== $location ) {
                update_post_meta( $id, '_recordtoko_location', wp_slash( $location ) );
                $wrote = true;
            }
        }
        if ( null !== $posted && '' === (string) get_post_meta( $id, '_recordtoko_posted', true ) ) {
            update_post_meta( $id, '_recordtoko_posted', wp_slash( sanitize_text_field( $posted ) ) );
            $wrote = true;
        }
        return $wrote;
    }

    /**
     * See ShopPriceStore (0.7.6): the regular price while the price rule
     * leads it, by the same rule as fill() — a price locked by hand and the
     * price of a record listed from the shop are the seller's own.
     */
    public function ruleLedPrice( int $id ): ?string {
        $p = wc_get_product( $id );
        if ( ! $p || '1' === (string) $p->get_meta( '_recordtoko_price_lock' ) ) {
            return null;
        }
        if ( in_array( (string) $p->get_meta( '_recordtoko_listing_status' ), array( 'draft', 'for_sale' ), true ) ) {
            return null;
        }
        $price = (string) $p->get_regular_price();
        return '' === $price ? null : $price;
    }

    /**
     * See ShopPriceStore. Saved with the order listener muted: a hand edit
     * would lock the price and could push it to Discogs; this one does
     * neither.
     */
    public function setShopPrice( int $id, string $price ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) {
            return;
        }
        $muted                               = RecordToko_Order_Listener::$suppress;
        RecordToko_Order_Listener::$suppress = true;
        try {
            $p->set_regular_price( $price );
            $p->save();
        } finally {
            RecordToko_Order_Listener::$suppress = $muted;
        }
    }

    /** The Discogs price a shop price follow waits from, JSON {price, currency} (0.7.6, see ShopPriceStore). */
    const PRICE_FOLLOW_FROM_META = '_recordtoko_price_follow_from';

    /** See ShopPriceStore (0.7.6). Anything else than a price with its currency reads as nothing. */
    public function priceFollowFrom( int $id ): ?array {
        $from = json_decode( (string) get_post_meta( $id, self::PRICE_FOLLOW_FROM_META, true ), true );
        if ( ! is_array( $from ) || ! is_string( $from['price'] ?? null ) || '' === $from['price'] || ! is_string( $from['currency'] ?? null ) ) {
            return null;
        }
        return array( 'price' => $from['price'], 'currency' => $from['currency'] );
    }

    /** See ShopPriceStore (0.7.6): plain post meta, no product save. */
    public function keepPriceFollowFrom( int $id, ?array $from ): void {
        if ( null === $from ) {
            delete_post_meta( $id, self::PRICE_FOLLOW_FROM_META );
            return;
        }
        update_post_meta( $id, self::PRICE_FOLLOW_FROM_META, wp_slash( wp_json_encode( array(
            'price'    => (string) $from['price'],
            'currency' => (string) $from['currency'],
        ) ) ) );
    }

    /** The notes RecordToko last adopted into the description (0.7.1). */
    const NOTES_META = '_recordtoko_notes';

    /** '1': an import saved the product as a draft because its listing was not For Sale (0.7.6). */
    const IMPORT_DRAFT_META = '_recordtoko_import_draft';

    /** The listing's private storage location on Discogs, e.g. "Box 12" (0.7.6; for the scan app). */
    const LOCATION_META = '_recordtoko_location';

    /** When the listing was posted, ISO 8601 as Discogs gives it, e.g. "2026-12-08T05:12:09-08:00" (0.7.6). */
    const POSTED_META = '_recordtoko_posted';

    /** See ImportDraftStore (0.7.6): marked by an import and still a draft (not published by the seller since). */
    public static function init(): void {
        add_action( 'transition_post_status', array( __CLASS__, 'forget_import_draft' ), 10, 3 );
    }

    /**
     * A product that leaves draft is no import draft any more (0.7.6): once
     * the seller published it, a later draft is the seller's own and the
     * reconcile never publishes it. Only a real move out of draft, so a save
     * that keeps it a draft (or a re-import marking it) is left alone.
     *
     * @param string $new_status the post status now
     * @param string $old_status the post status before
     * @param object $post       the post
     */
    public static function forget_import_draft( $new_status, $old_status, $post ): void {
        if ( 'draft' !== $old_status || 'draft' === $new_status || ! is_object( $post ) || 'product' !== ( $post->post_type ?? '' ) ) {
            return;
        }
        delete_post_meta( (int) $post->ID, self::IMPORT_DRAFT_META );
    }

    public function isImportDraft( int $id ): bool {
        return '1' === (string) get_post_meta( $id, self::IMPORT_DRAFT_META, true ) && 'draft' === get_post_status( $id );
    }

    /** See ImportDraftStore: saved with the order listener muted, so nothing reaches Discogs. */
    public function publishImportDraft( int $id ): void {
        $p = wc_get_product( $id );
        if ( ! $p ) {
            return;
        }
        $p->set_status( 'publish' );
        $p->delete_meta_data( self::IMPORT_DRAFT_META );
        $this->save_quietly( $p );
    }

    public function adoptedNotes( int $id ): ?string {
        return metadata_exists( 'post', $id, self::NOTES_META ) ? (string) get_post_meta( $id, self::NOTES_META, true ) : null;
    }

    /** Plain post meta: no product save, nothing pushed. Notes may hold backslashes, hence wp_slash(). */
    public function storeNotes( int $id, string $notes ): void {
        update_post_meta( $id, self::NOTES_META, wp_slash( $notes ) );
    }

    public function productDescription( int $id ): string {
        return (string) get_post_field( 'post_content', $id, 'raw' );
    }

    /**
     * Only the post content is written, through wp_update_post(): the
     * caches are cleared and other plugins hear about the new text, while
     * the title and short description are saved exactly as they are.
     *
     * Not through the product object: WooCommerce would pass all three
     * fields unslashed (backslashes lost), and the reconcile runs from cron,
     * where no user may post unfiltered HTML, so kses would strip the
     * seller's own embeds (an <iframe>, a <script>) from the description for
     * good. kses is off for this one write only; the only new text in it is
     * the escaped notes (see NotesLine). The order listener stays muted, so
     * nothing is pushed to Discogs.
     */
    public function storeDescription( int $id, string $description ): void {
        $this->update_post_field( $id, 'post_content', $description );
    }

    /** The short description as stored (0.8.0, for the grades following Discogs). */
    public function productShortDescription( int $id ): string {
        return (string) get_post_field( 'post_excerpt', $id, 'raw' );
    }

    /** The short description alone, the way storeDescription() writes the description (0.8.0). */
    public function storeShortDescription( int $id, string $short ): void {
        $this->update_post_field( $id, 'post_excerpt', $short );
    }

    /** One post field through wp_update_post(): kses off for this write only, the order listener muted. */
    private function update_post_field( int $id, string $field, string $value ): void {
        $kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
        if ( $kses ) {
            kses_remove_filters();
        }
        RecordToko_Order_Listener::$suppress = true;
        try {
            // wp_update_post() unslashes what it gets, so it gets slashed data.
            wp_update_post( wp_slash( array( 'ID' => $id, $field => $value ) ) );
        } finally {
            RecordToko_Order_Listener::$suppress = false;
            if ( $kses ) {
                kses_init_filters();
            }
        }
    }

    /** @return array{condition:string,sleeve_condition:string} the product's grades, trimmed (0.8.0) */
    public function productGrades( int $id ): array {
        return array(
            'condition'        => trim( (string) get_post_meta( $id, self::DETAIL_META['condition'], true ) ),
            'sleeve_condition' => trim( (string) get_post_meta( $id, self::DETAIL_META['sleeve_condition'], true ) ),
        );
    }

    /** Plain meta, like fillRecordDetails(): no product save, nothing pushed; an empty grade is left as it is (0.8.0). */
    public function storeGrades( int $id, string $condition, string $sleeve ): void {
        foreach ( array( 'condition' => $condition, 'sleeve_condition' => $sleeve ) as $field => $value ) {
            $value = sanitize_text_field( $value );
            if ( '' !== $value ) {
                update_post_meta( $id, self::DETAIL_META[ $field ], $value );
            }
        }
    }

    /** Record details per field (see fillRecordDetails()). */
    const DETAIL_META = array(
        'release_id'       => '_recordtoko_release_id',
        'condition'        => '_recordtoko_media_condition',
        'sleeve_condition' => '_recordtoko_sleeve_condition',
        'catno'            => '_recordtoko_catno',
    );

    /**
     * Only missing details are added, as plain post meta: no product save, so
     * nothing is pushed to Discogs and no other plugin wakes up for it. A
     * grade the product has follows Discogs through storeGrades() (0.8.0).
     */
    public function fillRecordDetails( int $id, array $details ): int {
        $add = $this->details_to_add( $id, $details );
        foreach ( $add as $meta_key => $value ) {
            update_post_meta( $id, $meta_key, $value );
        }
        return count( $add );
    }

    /** See RecordDetailsCheck: what fillRecordDetails() would add, read only. */
    public function missingRecordDetails( int $id, array $details ): int {
        return count( $this->details_to_add( $id, $details ) );
    }

    /** @return array<string,int|string> meta key → value, for the details the product misses */
    private function details_to_add( int $id, array $details ): array {
        $add = array();
        foreach ( self::DETAIL_META as $field => $meta_key ) {
            $have = get_post_meta( $id, $meta_key, true );
            if ( 'release_id' === $field ) {
                $value = (int) ( $details[ $field ] ?? 0 );
                if ( $value <= 0 || (int) $have > 0 ) {
                    continue;
                }
            } else {
                $value = sanitize_text_field( (string) ( $details[ $field ] ?? '' ) );
                if ( '' === $value || '' !== trim( (string) $have ) ) {
                    continue;
                }
            }
            $add[ $meta_key ] = $value;
        }
        return $add;
    }

    /** Counters kept as non-negative ints in postmeta, keyed by the ProductStore field name. */
    const COUNTER_META = array(
        'pending'     => '_recordtoko_pending',
        'last_qty'    => '_recordtoko_last_qty',
        'sales_since' => '_recordtoko_sales_since',
        'took_since'  => '_recordtoko_took_since',
        'extra_sold'  => '_recordtoko_extra_sold',
        'absorbed'    => '_recordtoko_absorbed',
    );

    public function findBySku( string $sku ): ?array {
        $id = wc_get_product_id_by_sku( $sku );
        if ( ! $id ) {
            $id = $this->find_by_listing_meta( $sku );
        }
        if ( ! $id ) { return null; }
        return $this->describe( (int) $id );
    }

    /**
     * The one product in the trash linked to this listing (0.7.6, see
     * TrashedProductStore); null when there is none or more than one.
     */
    public function findTrashed( int $listingId ): ?array {
        if ( $listingId <= 0 ) { return null; }
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'trash',
                'posts_per_page' => 2,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_key'       => '_recordtoko_listing_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- exact match on the plugin's own link key; only reached when no product in the shop has the listing.
                'meta_value'     => (string) $listingId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single value, at most two results.
            )
        );
        return 1 === count( (array) $query->posts ) ? $this->describe( (int) $query->posts[0] ) : null;
    }

    /** A product as findBySku() describes it. */
    private function describe( int $id ): array {
        $p = wc_get_product( $id );
        return array(
            'id'            => $id,
            'has_own_photo' => '1' === get_post_meta( $id, '_recordtoko_own_photo', true ),
            'owned'         => '' !== (string) get_post_meta( $id, '_recordtoko_listing_id', true ),
            'stock'         => $p ? (int) $p->get_stock_quantity() : 0,
            'pending'       => $this->counter( $id, 'pending' ),
            'last_qty'      => $this->counter( $id, 'last_qty' ),
            'sales_since'   => $this->counter( $id, 'sales_since' ),
            'took_since'    => $this->counter( $id, 'took_since' ),
            'extra_sold'    => $this->counter( $id, 'extra_sold' ),
            'absorbed'      => $this->counter( $id, 'absorbed' ),
            // The stock as the order listener last saw it; null = not known yet (0.7.6).
            'shop_stock_seen' => $this->stock_seen( $id ),
            'managed'       => $p ? (bool) $p->get_manage_stock() : true,
            'published'     => 'publish' === get_post_status( $id ),
            'in_stock'      => $p ? 'outofstock' !== $p->get_stock_status() : true, // on backorder can be bought too
            // 'draft' is written by the List tab / bulk lister on creation and flipped to
            // 'for_sale' on publish, or when the listing is read For Sale (see fill(), endReview()).
            'in_review'     => 'draft' === (string) get_post_meta( $id, '_recordtoko_listing_status', true ),
            // Listed from the shop (List on Discogs tab / bulk lister), not imported.
            'from_shop'     => in_array( (string) get_post_meta( $id, '_recordtoko_listing_status', true ), array( 'draft', 'for_sale' ), true ),
            // The listing this product belongs to now; a relisted record keeps its old RTK SKU.
            'listing_id'    => max( 0, (int) get_post_meta( $id, '_recordtoko_listing_id', true ) ),
            // When the record was added to the shop (0.7.6); 0 = not known.
            'created'       => $this->created_at( $id ),
        );
    }

    /** The product's creation in the shop as a Unix time (post_date_gmt), 0 when not known. */
    private function created_at( int $id ): int {
        $gmt = (string) get_post_field( 'post_date_gmt', $id, 'raw' );
        $at  = '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ? strtotime( $gmt . ' UTC' ) : false;
        return false === $at ? 0 : (int) $at;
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

    /** The order listener's stock baseline (_recordtoko_last_shop_stock), null when there is none. */
    private function stock_seen( int $id ): ?int {
        $seen = get_post_meta( $id, '_recordtoko_last_shop_stock', true );
        return '' === (string) $seen ? null : (int) round( (float) $seen );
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
     * See StockDecrementStore (0.7.6): WooCommerce's own relative write
     * (wc_update_product_stock 'decrease', one SQL step), with the order
     * listener muted so the Discogs sale never echoes back as a shop sale.
     * WooCommerce saves the product after it, which sets the stock status.
     * Below 0 means a shop sale took the last copy between the caller's read
     * and this write: that copy is not taken twice, the write is undone.
     */
    public function takeOneCopy( int $id ): ?int {
        $p = wc_get_product( $id );
        if ( ! $p ) {
            return null;
        }
        if ( ! $p->managing_stock() ) {
            $this->setStock( $id, 0 ); // an unmanaged stock has no copies to count: off sale
            return 0;
        }
        $undone = false;
        RecordToko_Order_Listener::$suppress = true;
        try {
            $after = wc_update_product_stock( $p, 1, 'decrease' );
            if ( is_numeric( $after ) && (float) $after < 0 ) {
                $after  = wc_update_product_stock( $p, 1, 'increase' );
                $undone = true;
            }
        } finally {
            RecordToko_Order_Listener::$suppress = false;
        }
        if ( ! is_numeric( $after ) ) {
            return null;
        }
        $after = (int) round( (float) $after );
        update_post_meta( $id, '_recordtoko_last_shop_stock', $after );
        return $undone ? null : $after;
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
        // The shop-side removals still open when the link is archived, read before the
        // counters below are reset with it: kept in the archived entry (0.7.5).
        $open = ! empty( $fields['detach'] ) ? $this->counter( $id, 'pending' ) : 0;
        // took_since is a part of sales_since: starting sales_since afresh starts it afresh too.
        if ( array_key_exists( 'sales_since', $fields ) && ! array_key_exists( 'took_since', $fields ) && 0 === (int) $fields['sales_since'] ) {
            $fields['took_since'] = 0;
        }
        foreach ( self::COUNTER_META as $field => $meta_key ) {
            if ( array_key_exists( $field, $fields ) ) {
                update_post_meta( $id, $meta_key, max( 0, (int) $fields[ $field ] ) );
            }
        }
        // The stock as seen (0.7.6): a stock, not a counter, so it may be below zero (backorders).
        if ( array_key_exists( 'shop_stock_seen', $fields ) && null !== $fields['shop_stock_seen'] ) {
            update_post_meta( $id, '_recordtoko_last_shop_stock', (int) $fields['shop_stock_seen'] );
        }
        // Detach last, so the counter removal below wins over any counters passed alongside.
        if ( ! empty( $fields['detach'] ) ) {
            $this->detach( $id, $open );
        }
    }

    /**
     * Archives the current listing link and clears everything tied to it. The
     * SKU stays as it is: it is the product's identity in the shop, and the
     * next listing of this record gets a fresh link via _recordtoko_listing_id.
     * The archived entry keeps what relink() needs if a cancelled Discogs order
     * puts the listing back on sale: the open removals and whether the record
     * was listed from the shop.
     */
    private function detach( int $id, int $open = 0 ): void {
        $listing_id = (string) get_post_meta( $id, '_recordtoko_listing_id', true );
        if ( '' !== $listing_id ) {
            $history = json_decode( (string) get_post_meta( $id, '_recordtoko_listing_history', true ), true );
            if ( ! is_array( $history ) ) { $history = array(); }
            $history[] = array(
                'listing_id'  => (int) $listing_id,
                'detached_at' => gmdate( 'c' ),
                'open'        => max( 0, $open ),
                'from_shop'   => in_array( (string) get_post_meta( $id, '_recordtoko_listing_status', true ), array( 'draft', 'for_sale' ), true ),
            );
            update_post_meta( $id, '_recordtoko_listing_history', wp_slash( wp_json_encode( array_values( $history ) ) ) );
        }
        // The stock baseline goes too: while the product is unlinked nothing keeps it
        // current, and a stale one would swallow the first hand edit after a relist
        // (RecordToko_Order_Listener::capture_baseline() sets a fresh one then).
        foreach ( array(
            '_recordtoko_listing_id',
            '_recordtoko_listing_status',
            '_recordtoko_last_pushed_price',
            '_recordtoko_pending',
            '_recordtoko_last_qty',
            '_recordtoko_sales_since',
            '_recordtoko_took_since',
            '_recordtoko_extra_sold',
            '_recordtoko_absorbed',
            '_recordtoko_last_shop_stock',
            // The price of a listing that is over is not the record's price any more.
            self::DISCOGS_PRICE_META,
            self::DISCOGS_CURRENCY_META,
            self::PRICE_FOLLOW_FROM_META,
            // A later link starts its notes afresh (first round: the description is left alone).
            self::NOTES_META,
            self::OFFLINE_META,
        ) as $meta_key ) {
            delete_post_meta( $id, $meta_key );
        }
    }

    /** @return array<int,array{id:int,sku:string,last:bool,listing_id:int,stock:int,managed:bool,open:?int,from_shop:bool,touched:bool}> */
    public function archivedLinks( int $listingId ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own meta key, matched the way removedListing() does; only asked for a listing no product owns.
        $ids   = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s )
               AND p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY pm.post_id",
            '_recordtoko_listing_history',
            '%' . $wpdb->esc_like( '"listing_id":' . $listingId . ',' ) . '%',
            '%' . $wpdb->esc_like( '"listing_id":' . $listingId . '}' ) . '%',
            'product'
        ) );
        $links = array();
        foreach ( array_map( 'intval', (array) $ids ) as $id ) {
            $history = json_decode( (string) get_post_meta( $id, '_recordtoko_listing_history', true ), true );
            $history = is_array( $history ) ? array_values( $history ) : array();
            $entry   = null;
            foreach ( $history as $item ) {
                if ( is_array( $item ) && (int) ( $item['listing_id'] ?? 0 ) === $listingId ) {
                    $entry = $item; // the most recent entry for this listing
                }
            }
            if ( null === $entry ) {
                continue; // the LIKE matched another key's value
            }
            $last = end( $history );
            $p    = wc_get_product( $id );
            $sku  = $p ? (string) $p->get_sku() : '';
            $open = array_key_exists( 'open', $entry ) ? max( 0, (int) $entry['open'] ) : null;
            // Archived before 0.7.5: an imported record carries the listing in its SKU.
            $from_shop = array_key_exists( 'from_shop', $entry ) ? (bool) $entry['from_shop'] : ( 'RTK-' . $listingId !== $sku );
            $links[]   = array(
                'id'         => $id,
                'sku'        => $sku,
                'last'       => is_array( $last ) && (int) ( $last['listing_id'] ?? 0 ) === $listingId,
                'listing_id' => max( 0, (int) get_post_meta( $id, '_recordtoko_listing_id', true ) ),
                'stock'      => $p ? (int) $p->get_stock_quantity() : 0,
                'managed'    => $p ? (bool) $p->get_manage_stock() : false,
                'open'       => $open,
                'from_shop'  => $from_shop,
                'touched'    => ! empty( $entry['touched'] ),
            );
        }
        return $links;
    }

    public function relink( int $productId, int $listingId, bool $fromShop, int $pending, int $lastQty, bool $pushOpen = false ): void {
        $history = json_decode( (string) get_post_meta( $productId, '_recordtoko_listing_history', true ), true );
        $history = is_array( $history ) ? array_values( $history ) : array();
        for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
            if ( is_array( $history[ $i ] ) && (int) ( $history[ $i ]['listing_id'] ?? 0 ) === $listingId ) {
                array_splice( $history, $i, 1 ); // the link is current again, not archived
                break;
            }
        }
        if ( array() === $history ) {
            delete_post_meta( $productId, '_recordtoko_listing_history' );
        } else {
            update_post_meta( $productId, '_recordtoko_listing_history', wp_slash( wp_json_encode( $history ) ) );
        }
        update_post_meta( $productId, '_recordtoko_listing_id', (string) $listingId );
        if ( $fromShop ) {
            update_post_meta( $productId, '_recordtoko_listing_status', 'for_sale' );
        }
        $this->updateSyncState( $productId, array( 'pending' => $pending, 'last_qty' => $lastQty, 'sales_since' => 0, 'extra_sold' => 0, 'absorbed' => 0 ) );
        // A fresh stock baseline for the order listener, as setStock() writes for a linked record.
        $p = wc_get_product( $productId );
        if ( $p ) {
            update_post_meta( $productId, '_recordtoko_last_shop_stock', (int) $p->get_stock_quantity() );
        }
        if ( $pushOpen && $pending > 0 ) {
            // Shop sales still open: the listing is For Sale while those copies left the shop.
            // The same removal push a shop sale gets (0.7.6), if shop sales are followed.
            // Only the automatic relink asks for it: Link back writes nothing to Discogs.
            RecordToko_Order_Listener::queue_open_removal( $productId );
        }
    }

    /**
     * See ListingSplitStore (0.7.7): Discogs moved the copies left of $from
     * to $to after a sale. Only the link moves; $from goes into the archived
     * links like a detached listing, marked with where its copies went. A
     * record linked to something else meanwhile is left alone.
     */
    public function followSplit( int $productId, int $from, int $to ): void {
        if ( (string) $from !== (string) get_post_meta( $productId, '_recordtoko_listing_id', true ) || $to <= 0 ) {
            return;
        }
        $history   = json_decode( (string) get_post_meta( $productId, '_recordtoko_listing_history', true ), true );
        $history   = is_array( $history ) ? array_values( $history ) : array();
        $history[] = array(
            'listing_id'  => $from,
            'detached_at' => gmdate( 'c' ),
            'open'        => $this->counter( $productId, 'pending' ),
            'from_shop'   => in_array( (string) get_post_meta( $productId, '_recordtoko_listing_status', true ), array( 'draft', 'for_sale' ), true ),
            'split_to'    => $to,
        );
        update_post_meta( $productId, '_recordtoko_listing_history', wp_slash( wp_json_encode( $history ) ) );
        update_post_meta( $productId, '_recordtoko_listing_id', (string) $to );
        // A quantity edit on the sold listing that got no answer, and the copies a shop
        // sale left open there: the remainder continues them, so the order listener's
        // checks settle them there instead of lowering Discogs a second time.
        foreach ( array( '_recordtoko_push_unanswered', '_recordtoko_push_open' ) as $key ) {
            $parts = explode( ':', (string) get_post_meta( $productId, $key, true ) );
            if ( count( $parts ) > 1 && (string) $from === $parts[0] ) {
                $parts[0] = (string) $to;
                update_post_meta( $productId, $key, implode( ':', $parts ) );
            }
        }
        // Shop sales still open on Discogs: the remainder holds those copies now. The same
        // removal push a shop sale gets, on the remainder (a push still queued for the sold
        // listing hands over to it too, see RecordToko_Order_Listener).
        if ( $this->counter( $productId, 'pending' ) > 0 ) {
            RecordToko_Order_Listener::queue_open_removal( $productId );
        }
    }

    public function followedOnFrom( int $productId, int $listingId ): bool {
        $p = wc_get_product( $productId );
        return $p ? $this->followed_split_from( $p, $listingId ) : false;
    }

    /** Whether the product followed listing $listing_id on to a remainder Discogs made (0.7.7). */
    private function followed_split_from( $p, int $listing_id ): bool {
        if ( $listing_id <= 0 ) {
            return false;
        }
        $history = json_decode( (string) $p->get_meta( '_recordtoko_listing_history' ), true );
        foreach ( is_array( $history ) ? $history : array() as $entry ) {
            if ( is_array( $entry ) && (int) ( $entry['listing_id'] ?? 0 ) === $listing_id && (int) ( $entry['split_to'] ?? 0 ) > 0 ) {
                return true;
            }
        }
        return false;
    }

    /** Products per query in linkedProducts() (0.7.6: in portions, no upper bound). */
    const LINKED_PORTION = 1000;

    /** Sold listings back for sale left for the seller to link back (0.7.6, see RelinkFlagStore). */
    const RELINK_FLAGS = 'recordtoko_relink_flags';

    public function relinkFlags(): array {
        $flags = array();
        foreach ( (array) get_option( self::RELINK_FLAGS, array() ) as $listing_id => $flag ) {
            $listing_id = (int) $listing_id;
            if ( $listing_id <= 0 || ! is_array( $flag ) ) {
                continue;
            }
            $products = array_values( array_filter( array_map( 'intval', array_filter( (array) ( $flag['products'] ?? array() ), 'is_numeric' ) ) ) );
            $flags[ $listing_id ] = array( 'products' => $products, 'why' => (string) ( $flag['why'] ?? '' ) );
        }
        return $flags;
    }

    /** Not autoloaded: read once a day by the reconcile and on the Sync tab. */
    public function storeRelinkFlags( array $flags ): void {
        if ( array() === $flags ) {
            delete_option( self::RELINK_FLAGS );
            return;
        }
        update_option( self::RELINK_FLAGS, $flags, false );
    }

    /** The listing's Discogs status while it is not for sale (0.7.6, see ListingStatusStore). */
    const OFFLINE_META = '_recordtoko_discogs_offline';

    /**
     * See ListingStatusStore. Written only when it changed: the reconcile
     * calls this for every linked listing, every night.
     */
    public function setListingOffline( int $productId, string $status ): void {
        $status = sanitize_text_field( $status );
        if ( (string) get_post_meta( $productId, self::OFFLINE_META, true ) === $status ) {
            return;
        }
        if ( '' === $status ) {
            delete_post_meta( $productId, self::OFFLINE_META );
        } else {
            update_post_meta( $productId, self::OFFLINE_META, $status );
        }
    }

    /**
     * Every product linked to a Discogs listing (_recordtoko_listing_id set
     * and not empty), for the reconcile's missing-listing pass and the 0.6.0
     * repair. Trashed and auto-draft products are left out (post_status
     * 'any'), like everywhere else in this adapter.
     *
     * Read in portions of LINKED_PORTION products, in id order, until a
     * portion comes back short (0.7.6; before, the 5,000 lowest ids only, so
     * a listing deleted on Discogs for a newer record was never seen). Per
     * portion WP_Query fetches only the ids (it does not prime the meta cache
     * in 'ids' mode), then update_meta_cache() loads their postmeta in one
     * query, so the get_post_meta() reads below are served from memory. Meta
     * this list loaded itself leaves the cache again before the next portion,
     * so a big shop does not hold the postmeta of every record at once; meta
     * that was cached before stays. wc_get_product() per row
     * was rejected on purpose: thousands of product objects for four meta
     * values is far heavier than one meta query.
     *
     * sku is the product's own WooCommerce SKU; a linked product without one
     * (possible for a record listed from the shop) gets the RTK-{listing_id}
     * form instead, so findBySku() resolves every returned sku.
     *
     * @return array<int,array{id:int,sku:string,listing_id:int,stock:int}>
     */
    public function linkedProducts(): array {
        $out  = array();
        $seen = array();
        for ( $page = 1; ; $page++ ) {
            $query = new WP_Query(
                array(
                    'post_type'      => 'product',
                    'post_status'    => 'any', // every status except trash and auto-draft
                    'posts_per_page' => self::LINKED_PORTION,
                    'paged'          => $page,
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
            $portion = array_map( 'intval', (array) $query->posts );
            $ids     = array_values( array_diff( $portion, array_keys( $seen ) ) ); // a product deleted meanwhile shifts the pages
            if ( ! empty( $ids ) ) {
                // Meta another step of this request already holds (the reconcile reads its
                // products again after this list) stays; only what this list loads leaves.
                $loaded = array_values( array_filter( $ids, static function ( $id ) { return false === wp_cache_get( $id, 'post_meta' ); } ) );
                update_meta_cache( 'post', $ids );
                foreach ( $ids as $id ) {
                    $seen[ $id ] = true;
                    $row         = $this->linked_row( $id );
                    if ( null !== $row ) {
                        $out[] = $row;
                    }
                }
                foreach ( $loaded as $id ) {
                    wp_cache_delete( $id, 'post_meta' );
                }
            }
            if ( count( $portion ) < self::LINKED_PORTION ) {
                break;
            }
        }
        return $out;
    }

    /** One linkedProducts() row from the product's (cached) meta; null when the link is not a listing id. */
    private function linked_row( int $id ): ?array {
        $listing_id = (int) get_post_meta( $id, '_recordtoko_listing_id', true );
        if ( $listing_id <= 0 ) {
            return null; // non-numeric leftovers are not a link
        }
        $sku = (string) get_post_meta( $id, '_sku', true );
        if ( '' === $sku ) {
            $sku = 'RTK-' . $listing_id;
        }
        return array(
            'id'         => $id,
            'sku'        => $sku,
            'listing_id' => $listing_id,
            'stock'      => max( 0, (int) get_post_meta( $id, '_stock', true ) ),
            'managed'    => 'no' !== (string) get_post_meta( $id, '_manage_stock', true ),
            'in_stock'   => 'outofstock' !== (string) get_post_meta( $id, '_stock_status', true ),
        );
    }

    /** @var array<int,array<int,array{item:int,reduced:int,created:int}>>|null product id → unbooked order lines; read once per request. */
    private $unbooked_lines = null;

    /**
     * See ProductStore::unbookedShopSales(). An unbooked line is a line item
     * of an order that is not unpaid, cancelled, refunded or failed, that
     * WooCommerce took stock out for (_reduced_stock: a cancellation deletes
     * it, a refund with restock lowers it), and that the order listener never
     * saw (no _recordtoko_booked). Since 0.6.0 the listener marks every line
     * it books, linked product or not, so these are orders from before 0.5.0
     * — or lines of a product that was not linked yet under 0.5.x, which the
     * link bound (see link_bound()) leaves out.
     *
     * The first read asks for this once per listing, but after an upgrade
     * that can be every linked record in one reconcile, so all unbooked
     * lines of linked products are read in one query, with the order status
     * and date from the order table itself (HPOS or posts), and kept for the
     * request.
     */
    public function unbookedShopSales( int $id, ?string $since ): int {
        $count = 0;
        foreach ( $this->unbooked_for_link( $id, $since ) as $line ) {
            $count += $line['reduced'];
        }
        return $count;
    }

    public function markShopSalesBooked( int $id, ?string $since ): void {
        $listing = (int) get_post_meta( $id, '_recordtoko_listing_id', true );
        foreach ( $this->unbooked_for_link( $id, $since ) as $key => $line ) {
            wc_update_order_item_meta( $line['item'], '_recordtoko_booked', $line['reduced'] );
            wc_update_order_item_meta( $line['item'], '_recordtoko_booked_listing', $listing );
            unset( $this->unbooked_lines[ $id ][ $key ] );
        }
    }

    /** The unbooked lines of a product that belong to its current link. */
    private function unbooked_for_link( int $id, ?string $since ): array {
        if ( null === $this->unbooked_lines ) {
            $this->unbooked_lines = $this->load_unbooked_lines();
        }
        $bound = $this->link_bound( $id, $since );
        $lines = array();
        foreach ( $this->unbooked_lines[ $id ] ?? array() as $key => $line ) {
            if ( $bound > 0 && $line['created'] > 0 && $line['created'] < $bound ) {
                continue; // placed before the current link existed: not a sale of it
            }
            $lines[ $key ] = $line;
        }
        return $lines;
    }

    /**
     * From when the product's current link exists, as a timestamp (0 = since
     * the product itself: every order counts).
     *   - A record imported and linked since creation (no archived link, not
     *     listed from the shop): 0.
     *   - A relisted record: the moment its last link was archived.
     *   - A record listed from the shop: the moment that listing was created
     *     (the 'create-listing' log line), or else the date Discogs gives the
     *     listing ($since). That date is only a fallback: Discogs moves it
     *     when a Draft is put back on sale.
     * The later of the archive moment and the listing moment wins.
     */
    private function link_bound( int $id, ?string $since ): int {
        $bound   = 0;
        $history = json_decode( (string) get_post_meta( $id, '_recordtoko_listing_history', true ), true );
        foreach ( is_array( $history ) ? $history : array() as $entry ) {
            $t = isset( $entry['detached_at'] ) ? strtotime( (string) $entry['detached_at'] ) : false;
            if ( false !== $t && $t > $bound ) {
                $bound = $t;
            }
        }
        if ( '' === (string) get_post_meta( $id, '_recordtoko_listing_status', true ) ) {
            return $bound;
        }
        global $wpdb;
        $listing = (int) get_post_meta( $id, '_recordtoko_listing_id', true );
        $action  = 'create-listing';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own log table, indexed on (sku, action); first read only.
        $created = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(time) FROM {$wpdb->prefix}recordtoko_log WHERE sku = %s AND action = %s", 'RTK-' . $listing, $action ) );
        $t       = $created ? strtotime( get_gmt_from_date( (string) $created ) . ' UTC' ) : ( null !== $since && '' !== $since ? strtotime( $since ) : false );
        return false !== $t && $t > $bound ? (int) $t : $bound;
    }

    public function removedListing( int $listingId ): ?int {
        $open = (array) get_option( RecordToko_Auto_Import::REMOVED_OPEN, array() );
        if ( array_key_exists( $listingId, $open ) ) {
            return max( 0, (int) $open[ $listingId ] ); // removed from the shop; open removals then
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own meta keys; only asked before an import creates a product.
        // A product in the trash that still carries this link: its open removals now.
        $trashed = $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE( MAX( CAST( pd.meta_value AS SIGNED ) ), 0 ) FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             LEFT JOIN {$wpdb->postmeta} pd ON pd.post_id = pm.post_id AND pd.meta_key = %s
             WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_status = %s",
            '_recordtoko_pending',
            '_recordtoko_listing_id',
            (string) $listingId,
            'trash'
        ) );
        $in_trash = (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_status = %s LIMIT 1",
            '_recordtoko_listing_id',
            (string) $listingId,
            'trash'
        ) );
        $archived = (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( meta_value LIKE %s OR meta_value LIKE %s ) LIMIT 1",
            '_recordtoko_listing_history',
            '%' . $wpdb->esc_like( '"listing_id":' . $listingId . ',' ) . '%',
            '%' . $wpdb->esc_like( '"listing_id":' . $listingId . '}' ) . '%'
        ) );
        // phpcs:enable
        if ( $in_trash ) {
            return max( 0, (int) $trashed );
        }
        if ( $archived || in_array( $listingId, RecordToko_Auto_Import::skip_list(), true ) ) {
            return 0;
        }
        return null;
    }

    /** @return array<int,array<int,array{item:int,reduced:int,created:int}>> */
    private function load_unbooked_lines(): array {
        global $wpdb;
        $hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        // Every order the copy left the shop for: anything but unpaid, cancelled, refunded
        // or failed (custom statuses such as "shipped" included).
        $statuses = array( 'wc-pending', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-checkout-draft', 'trash', 'draft', 'auto-draft' );
        $in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- WooCommerce's own order item tables (no API filters on item meta); table names from $wpdb, the IN list is built from placeholders; read once per request.
        if ( $hpos ) {
            $sql = "SELECT pid.meta_value AS product_id, oi.order_item_id AS item_id, rs.meta_value AS reduced, o.date_created_gmt AS created
                FROM {$wpdb->prefix}woocommerce_order_items oi
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key = '_product_id'
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta rs ON rs.order_item_id = oi.order_item_id AND rs.meta_key = '_reduced_stock'
                INNER JOIN {$wpdb->postmeta} lk ON lk.post_id = pid.meta_value AND lk.meta_key = '_recordtoko_listing_id' AND lk.meta_value <> ''
                INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = oi.order_id AND o.type = 'shop_order'
                LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta bk ON bk.order_item_id = oi.order_item_id AND bk.meta_key = '_recordtoko_booked'
                WHERE oi.order_item_type = 'line_item' AND bk.meta_id IS NULL AND o.status NOT IN ($in)";
        } else {
            $sql = "SELECT pid.meta_value AS product_id, oi.order_item_id AS item_id, rs.meta_value AS reduced, o.post_date_gmt AS created
                FROM {$wpdb->prefix}woocommerce_order_items oi
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key = '_product_id'
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta rs ON rs.order_item_id = oi.order_item_id AND rs.meta_key = '_reduced_stock'
                INNER JOIN {$wpdb->postmeta} lk ON lk.post_id = pid.meta_value AND lk.meta_key = '_recordtoko_listing_id' AND lk.meta_value <> ''
                INNER JOIN {$wpdb->posts} o ON o.ID = oi.order_id AND o.post_type = 'shop_order'
                LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta bk ON bk.order_item_id = oi.order_item_id AND bk.meta_key = '_recordtoko_booked'
                WHERE oi.order_item_type = 'line_item' AND bk.meta_id IS NULL AND o.post_status NOT IN ($in)";
        }
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $statuses ), ARRAY_A );
        // phpcs:enable
        $out = array();
        foreach ( (array) $rows as $row ) {
            $reduced = max( 0, (int) $row['reduced'] );
            if ( 0 === $reduced ) {
                continue;
            }
            $created                            = strtotime( (string) $row['created'] . ' UTC' );
            $out[ (int) $row['product_id'] ][] = array(
                'item'    => (int) $row['item_id'],
                'reduced' => $reduced,
                'created' => false === $created ? 0 : (int) $created,
            );
        }
        return $out;
    }

    public function create( array $def ): int {
        $p = new WC_Product_Simple();
        $this->fill( $p, $def, true );
        // WooCommerce hands the title and both descriptions to wp_insert_post() as
        // they are, and wp_insert_post() unslashes what it gets: a backslash in the
        // notes, the title or a condition would be lost, and the Notes line would no
        // longer match the notes recorded with it. Slashed for this save only.
        $slash = static function ( $data ) {
            foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
                if ( isset( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
                    $data[ $field ] = wp_slash( $data[ $field ] );
                }
            }
            return $data;
        };
        add_filter( 'woocommerce_new_product_data', $slash, PHP_INT_MAX );
        try {
            $id = $this->save_quietly( $p );
        } finally {
            remove_filter( 'woocommerce_new_product_data', $slash, PHP_INT_MAX );
        }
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

    /**
     * A product title from Discogs data, as plain text (0.7.6). Artist, title
     * and format come from a Discogs release, which anyone can edit, and
     * themes print the title unescaped: no tag may reach it. An import that
     * runs in a signed-in admin's request is not filtered by WordPress
     * either. A "<" that opens no tag ("Love <3") is text and stays, as &lt;;
     * "&" and quotes stay as they are.
     */
    private static function plain_name( string $name ): string {
        return wp_strip_all_tags( (string) preg_replace( '~<(?![a-z/!?])~i', '&lt;', $name ), true );
    }

    private function fill( WC_Product_Simple $p, array $def, bool $is_new ): void {
        // Name and descriptions are set once at create time; later edits in the shop are the seller's (per-field ownership).
        if ( $is_new ) {
            $p->set_name( self::plain_name( (string) $def['name'] ) );
            $p->set_description( $def['description'] . '<p class="recordtoko-attribution">' . $def['attribution_html'] . '</p>' );
            $p->set_short_description( $def['short_description'] );
        }
        // A record listed from the shop (List tab; _recordtoko_listing_status
        // 'draft' → 'for_sale', a key the import never adds) is the seller's
        // own product, reached here through the listing-id fallback in
        // findBySku(): its SKU, price and categories are theirs, and while
        // the listing is still an unpublished Draft the import leaves status
        // and stock alone too — Discogs does not sell it yet, so drafting or
        // emptying it in the shop would be wrong.
        $listing_status   = ! $is_new ? (string) $p->get_meta( '_recordtoko_listing_status' ) : '';
        $listed_from_shop = '' !== $listing_status;
        // Only a row that is For Sale on Discogs ends the review, not a status the
        // import kept at 'publish' while the listing is still a Draft (0.7.6).
        $review_over      = 'draft' === $listing_status && 'publish' === $def['status']
            && 'For Sale' === (string) ( $def['discogs_status'] ?? 'For Sale' );
        $in_review        = 'draft' === $listing_status && ! $review_over;
        if ( $review_over ) {
            // The Draft was published on Discogs itself (0.7.6): its review is over here too.
            $p->update_meta_data( '_recordtoko_listing_status', 'for_sale' );
        }
        // SKU: set on creation, refreshed later only while it is one of ours
        // (RTK-…, e.g. a record relisted under a new listing id) or empty —
        // not when the record followed its listing to the remainder Discogs
        // made after a sale: it keeps its SKU (0.7.7).
        $current_sku = (string) $p->get_sku();
        if ( '' === $current_sku || ( 0 === strpos( $current_sku, 'RTK-' ) && ! $this->followed_split_from( $p, (int) substr( $current_sku, 4 ) ) ) ) {
            $p->set_sku( $def['sku'] );
        }
        // Price lock: a record whose price the seller fixed by hand (or set
        // themselves when listing it from the shop) keeps that price through
        // every re-import; only the rule-driven flow is skipped.
        $locked = ! $is_new && ( $listed_from_shop || '1' === (string) $p->get_meta( '_recordtoko_price_lock' ) );
        if ( null !== $def['price'] && ! $locked ) { $p->set_regular_price( (string) $def['price'] ); }
        if ( ! $in_review ) {
            $p->set_status( $def['status'] );
            // Drafted because the listing is not For Sale (0.7.6): the reconcile may
            // publish it again once it is (see publishImportDraft()).
            if ( 'draft' === $def['status'] ) {
                $p->update_meta_data( self::IMPORT_DRAFT_META, '1' );
            } else {
                $p->delete_meta_data( self::IMPORT_DRAFT_META );
            }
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
            // A record that comes back after it left the shop keeps its open shop sales.
            $p->update_meta_data( '_recordtoko_pending', max( 0, (int) ( $def['pending'] ?? 0 ) ) );
            // The notes the new description was written with: the reconcile follows them from here.
            if ( array_key_exists( 'notes', $def ) ) {
                $p->update_meta_data( self::NOTES_META, (string) $def['notes'] );
            }
        }
        if ( ! $listed_from_shop ) {
            $p->set_category_ids( $this->term_ids( $def['categories'] ) );
        }
        $p->update_meta_data( '_recordtoko_listing_id', substr( $def['sku'], 4 ) );
        $p->update_meta_data( '_recordtoko_discogs_url', $def['discogs_url'] );
        if ( ! empty( $def['release_id'] ) ) {
            $p->update_meta_data( '_recordtoko_release_id', (int) $def['release_id'] );
        }
        // Plain text, as the product screen saves them (the catalogue number is
        // release data anyone can edit on Discogs).
        foreach ( array( 'condition', 'sleeve_condition', 'catno' ) as $field ) {
            $value = ! empty( $def[ $field ] ) ? sanitize_text_field( (string) $def[ $field ] ) : '';
            // A grade an existing product already has stays (0.8.0): a change on Discogs comes with the
            // daily reconcile, from live data and in the text too; an export may be older than the change.
            $keep = ! $is_new && 'catno' !== $field && '' !== trim( (string) $p->get_meta( self::DETAIL_META[ $field ] ) );
            if ( '' !== $value && ! $keep ) {
                $p->update_meta_data( self::DETAIL_META[ $field ], $value );
            }
        }
        // The listing's own price on Discogs, refreshed with every import like discogs_url below.
        if ( null !== ( $def['discogs_price'] ?? null ) ) {
            $p->update_meta_data( self::DISCOGS_PRICE_META, (string) $def['discogs_price'] );
            // An export that does not name the currency (the 2024+ format) keeps the one
            // already known: it is the seller's Discogs currency, as after a price push.
            $currency = (string) ( $def['discogs_currency'] ?? '' );
            if ( '' !== $currency || '' === (string) $p->get_meta( self::DISCOGS_CURRENCY_META ) ) {
                $p->update_meta_data( self::DISCOGS_CURRENCY_META, $currency );
            }
        }
        // Where the record is stored (the seller's private Discogs location) and when the
        // listing was posted (0.7.6), for the scan app. null: the data does not say, so
        // what is known stays; an empty location is empty on Discogs too.
        if ( '' !== trim( (string) ( $def['label'] ?? '' ) ) ) {
            // The label, for "Label / location" in the scan app (0.7.7).
            $p->update_meta_data( '_recordtoko_label', sanitize_text_field( (string) $def['label'] ) );
        }
        if ( null !== ( $def['location'] ?? null ) ) {
            $p->update_meta_data( self::LOCATION_META, sanitize_text_field( (string) $def['location'] ) );
        }
        if ( null !== ( $def['posted'] ?? null ) ) {
            $p->update_meta_data( self::POSTED_META, sanitize_text_field( (string) $def['posted'] ) );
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
        $this->fill_format( $p, (string) ( $def['format'] ?? '' ) );
        // Reserve a per-item sync-channel toggle for a later milestone without
        // overwriting a value the user may already have set.
        if ( '' === (string) $p->get_meta( '_recordtoko_sync_to_discogs' ) ) {
            $p->update_meta_data( '_recordtoko_sync_to_discogs', '1' );
        }
    }

    /**
     * The record format as the shop's format attribute (0.7.7): the term for
     * the Discogs format (FormatTerm: LP, 12", 10", 7") of the attribute the
     * scan app filters stickers on. The rule is format_plan(), one for
     * every way a record gets its format.
     */
    private function fill_format( WC_Product $p, string $format ): void {
        $slug = \RecordToko\FormatTerm::slug( $format );
        if ( null === $slug ) {
            return; // a CD, a cassette, no format: nothing to fill, nothing to look up
        }
        $plan = $this->format_plan( $p, $slug );
        if ( self::FORMAT_FILL === $plan['state'] ) {
            $p->set_attributes( $plan['attributes'] );
        }
    }

    /**
     * The format of a record imported before 0.7.7 (they have none), read
     * from the title RecordToko gave it at import ("Artist – Title (Vinyl 7"
     * 45 RPM Single, 1975)", FormatTerm::fromTitle(); as stored, not as a
     * filter shows it), by the import's own rule (format_plan()). Only a
     * simple product RecordToko manages: one linked to a Discogs listing.
     *
     * $write: the format is saved — only the attributes, with the order
     * listener muted like every save RecordToko makes of its own, so nothing
     * is queued for Discogs (a product save reaches Discogs only through the
     * listener, and then only for a price or stock change). Otherwise only
     * told. Asks Discogs nothing.
     *
     * @return string one of the FORMAT_ constants: FORMAT_FILLED once saved, FORMAT_SKIP
     *         for a product that is not one of RecordToko's records
     */
    public function formatFromTitle( int $id, bool $write ): string {
        $p = wc_get_product( $id );
        if ( ! $p instanceof WC_Product || ! $p->is_type( 'simple' ) || (int) $p->get_meta( '_recordtoko_listing_id' ) <= 0 ) {
            return self::FORMAT_SKIP;
        }
        $plan = $this->format_plan( $p, \RecordToko\FormatTerm::fromTitle( (string) $p->get_name( 'edit' ) ) );
        if ( self::FORMAT_FILL !== $plan['state'] || ! $write ) {
            return $plan['state'];
        }
        $p->set_attributes( $plan['attributes'] );
        $this->save_quietly( $p );
        return self::FORMAT_FILLED;
    }

    /** formatFromTitle(): the format was saved. */
    const FORMAT_FILLED = 'filled';
    /** formatFromTitle(): not a record RecordToko manages, left alone. */
    const FORMAT_SKIP = 'skip';
    /** What format_plan() makes of a product: it gets the format … */
    const FORMAT_FILL = 'fill';
    /** … it has a format already (the seller's) … */
    const FORMAT_HAS = 'has';
    /** … its format is not known (a CD, or a title that does not say) … */
    const FORMAT_UNKNOWN = 'unknown';
    /** … the shop has no term for its format … */
    const FORMAT_NO_TERM = 'no-term';
    /** … or the shop has no format attribute at all. */
    const FORMAT_NO_ATTRIBUTE = 'no-attribute';

    /**
     * The one rule for a record's format (0.7.7). The attribute is the one
     * the scan app filters stickers on — "formaat", or "format" when only
     * that one exists, any other through the filter rtfs_format_taxonomy
     * (the same rule as RTFS_Products::format_taxonomy()). Only when the
     * shop has that attribute (a global WooCommerce one: of any other
     * taxonomy the term's number would be saved as a visible text) and the
     * term for $slug, and only while the product has no format yet: a format
     * the seller set — also as a text attribute of that product, "Formaat:
     * 2xLP", or as terms without an attribute row — is never overwritten or
     * doubled, and no attribute or term is created. Nothing is changed here.
     *
     * @param string|null $slug the FormatTerm slug, null when the format is not known
     * @return array{state:string,attributes:array|null} state: one of the FORMAT_ constants;
     *         attributes: the product's attributes with the format added, for FORMAT_FILL
     */
    private function format_plan( WC_Product $p, ?string $slug ): array {
        $default  = ! taxonomy_exists( 'pa_formaat' ) && taxonomy_exists( 'pa_format' ) ? 'pa_format' : 'pa_formaat';
        $taxonomy = (string) apply_filters( 'rtfs_format_taxonomy', $default ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- the scan module's own filter (rtfs_ = RecordToko Fair Scan).
        $attr_id  = taxonomy_exists( $taxonomy ) ? (int) wc_attribute_taxonomy_id_by_name( $taxonomy ) : 0;
        if ( $attr_id <= 0 ) {
            return array( 'state' => self::FORMAT_NO_ATTRIBUTE, 'attributes' => null );
        }
        $attributes = (array) $p->get_attributes();
        // A product's own text attribute is keyed by its name, as a slug ("Formaat" → formaat).
        $names = array( $taxonomy, (string) preg_replace( '/^pa_/', '', $taxonomy ), sanitize_title( (string) wc_attribute_label( $taxonomy ) ) );
        if ( array() !== array_intersect_key( $attributes, array_flip( $names ) ) ) {
            return array( 'state' => self::FORMAT_HAS, 'attributes' => null );
        }
        if ( $p->get_id() > 0 && array() !== (array) wc_get_product_terms( $p->get_id(), $taxonomy, array( 'fields' => 'ids' ) ) ) {
            return array( 'state' => self::FORMAT_HAS, 'attributes' => null ); // terms without the attribute row: the seller's, left alone
        }
        if ( null === $slug ) {
            return array( 'state' => self::FORMAT_UNKNOWN, 'attributes' => null );
        }
        $term = get_term_by( 'slug', $slug, $taxonomy );
        if ( ! is_object( $term ) || empty( $term->term_id ) ) {
            return array( 'state' => self::FORMAT_NO_TERM, 'attributes' => null );
        }
        $attribute = new WC_Product_Attribute();
        $attribute->set_id( $attr_id );
        $attribute->set_name( $taxonomy );
        $attribute->set_options( array( (int) $term->term_id ) );
        $attribute->set_position( count( $attributes ) );
        $attribute->set_visible( true );
        $attribute->set_variation( false );
        $attributes[ $taxonomy ] = $attribute;
        return array( 'state' => self::FORMAT_FILL, 'attributes' => $attributes );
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
