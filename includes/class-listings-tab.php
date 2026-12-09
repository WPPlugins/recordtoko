<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "List on Discogs" tab under WooCommerce → Discogs Sync: pick shop records
 * that are not on Discogs yet, link them to a Discogs release, grade them,
 * price them (with per-condition Discogs price suggestions) and create the
 * listings — always as Draft first. Publishing (Draft → For Sale) is a
 * separate, deliberate step in its own section.
 *
 * RecordToko_Admin routes here: handle_actions() (POST processing, returns
 * notices) runs before render() (output). Every POST path verifies its own
 * nonce plus current_user_can( 'manage_woocommerce' ).
 */
class RecordToko_Listings_Tab {

    const CAP      = 'manage_woocommerce';
    const PER_PAGE = 20;

    /** Hard cap on how many records one bulk-queue action may collect. */
    const BULK_CAP = 2000;

    /** Hard ToS cache ceiling for price suggestions: 6 hours, never longer. */
    const SUGGESTION_TTL = 6 * HOUR_IN_SECONDS;

    /** Release search results are only kept for the duration of the flow. */
    const SEARCH_TTL = 10 * MINUTE_IN_SECONDS;

    /** Cap on the drafts-ready-to-publish overview. */
    const DRAFTS_CAP = 100;

    /** Background action that publishes one queued Draft (0.7.6). */
    const PUBLISH_HOOK = 'recordtoko_publish_draft';

    public static function init(): void {
        add_action( self::PUBLISH_HOOK, array( __CLASS__, 'handle_publish' ) );
    }

    /* ------------------------------------------------------------------ */
    /* POST handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Handles all Listings-tab form submissions. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string,prominent?:bool}>
     */
    public static function handle_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- isset() checks below only route to the matching handler; each handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_do_save'] ) ) {
            $notices = array_merge( $notices, self::handle_save_details() );
        }
        if ( isset( $_POST['recordtoko_do_suggest'] ) ) {
            $notices = array_merge( $notices, self::handle_price_suggestions() );
        }
        if ( isset( $_POST['recordtoko_do_create'] ) ) {
            $notices = array_merge( $notices, self::handle_create_drafts() );
        }
        if ( isset( $_POST['recordtoko_do_bulk'] ) ) {
            $notices = array_merge( $notices, self::handle_bulk_queue() );
        }
        if ( isset( $_POST['recordtoko_listings_publish_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_publish_drafts() );
        }
        if ( isset( $_POST['recordtoko_listings_search_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_release_search() );
        }
        if ( isset( $_POST['recordtoko_listings_use_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_use_release() );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $notices;
    }

    /** "Save details": store the per-row form data without listing anything. */
    private static function handle_save_details(): array {
        check_admin_referer( 'recordtoko_listings_save', 'recordtoko_listings_save_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $saved = self::save_posted_rows();
        if ( 0 === $saved ) {
            return array( array( 'type' => 'error', 'message' => __( 'No records were found in the submitted form — nothing was saved.', 'recordtoko' ) ) );
        }
        return array(
            array(
                'type'    => 'success',
                /* translators: %d: number of records whose listing details were saved */
                'message' => sprintf( _n( 'Details saved for %d record.', 'Details saved for %d records.', $saved, 'recordtoko' ), $saved ),
            ),
        );
    }

    /** "Get price suggestions": fetch per-condition suggestions for the (selected) rows with a release. */
    private static function handle_price_suggestions(): array {
        check_admin_referer( 'recordtoko_listings_suggest', 'recordtoko_listings_suggest_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $rows = self::posted_rows();
        $ids  = self::posted_selection( 'recordtoko_selected' );
        if ( empty( $ids ) ) {
            $ids = array_keys( $rows );
        }

        // Persist the rows first (same as "Save details", limited to the rows
        // in play): without this a release id typed straight into the form
        // would be fetched below but lost on re-render, and the suggestion
        // cell — keyed on the stored id — could not show the result.
        self::save_posted_rows( $ids );

        $releases = array();
        foreach ( $ids as $product_id ) {
            if ( ! wc_get_product( $product_id ) ) {
                continue;
            }
            $release_id = self::resolve_release_id( $product_id, $rows[ $product_id ] ?? array() );
            if ( $release_id > 0 ) {
                $releases[ $release_id ] = true;
            }
        }
        $releases = array_keys( $releases );

        if ( empty( $releases ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'None of these records have a Discogs release linked yet — add a release ID first.', 'recordtoko' ) ) );
        }

        $client   = recordtoko_container()['client'];
        $fetched  = 0;
        $failed   = 0;
        $notices  = array();
        foreach ( $releases as $release_id ) {
            try {
                $suggestions = $client->getPriceSuggestions( (int) $release_id );
                set_transient( 'recordtoko_pricesug_' . (int) $release_id, $suggestions, self::SUGGESTION_TTL );
                $fetched++;
            } catch ( \RecordToko\RateLimitedException $e ) {
                $failed++;
                $notices[] = array( 'type' => 'error', 'prominent' => true, 'message' => $e->getMessage() );
                break; // hard rate-limit: stop hammering, the rest would fail too.
            } catch ( \RuntimeException $e ) {
                $failed++;
            }
        }

        $notices[] = array(
            'type'    => $failed > 0 ? 'error' : 'success',
            /* translators: 1: number of releases with fetched price suggestions, 2: number of failed releases */
            'message' => sprintf( __( 'Price suggestions fetched for %1$d release(s); %2$d failed.', 'recordtoko' ), $fetched, $failed ),
        );
        return $notices;
    }

    /** "Create Discogs drafts for selected": save the rows, compose, then create Draft listings. */
    private static function handle_create_drafts(): array {
        check_admin_referer( 'recordtoko_listings_create', 'recordtoko_listings_create_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $selected = self::posted_selection( 'recordtoko_selected' );
        if ( empty( $selected ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Select at least one record first.', 'recordtoko' ) ) );
        }

        // The create action always starts with the same save as "Save details",
        // so whatever is on screen is exactly what gets listed.
        self::save_posted_rows( $selected );

        $container = recordtoko_container();
        $composer  = $container['composer'];
        $writer    = $container['writer'];

        $created  = 0;
        $practice = 0;
        $invalid  = 0;
        $failed   = 0;
        $skipped  = 0;
        $notices  = array();

        foreach ( $selected as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }
            if ( '' !== (string) get_post_meta( $product_id, '_recordtoko_listing_id', true ) ) {
                $skipped++; // already on Discogs — never create a duplicate.
                continue;
            }
            if ( ! $product->is_type( 'simple' ) ) {
                // A sale of a variation never reaches the parent a link would sit on (0.7.6).
                $invalid++;
                $notices[] = array(
                    'type'    => 'error',
                    /* translators: %s: product name */
                    'message' => sprintf( __( '%s: only a simple product can be listed on Discogs. RecordToko follows the stock of one simple product per listing.', 'recordtoko' ), $product->get_name() ),
                );
                continue;
            }

            $price_raw = (string) get_post_meta( $product_id, '_recordtoko_target_price', true );
            $price     = '' !== $price_raw ? (float) $price_raw : (float) $product->get_regular_price();

            $composed = $composer->compose(
                array(
                    'release_id'       => (int) get_post_meta( $product_id, '_recordtoko_release_id', true ),
                    'condition'        => (string) get_post_meta( $product_id, '_recordtoko_media_condition', true ),
                    'sleeve_condition' => (string) get_post_meta( $product_id, '_recordtoko_sleeve_condition', true ),
                    'price'            => $price,
                )
            );

            if ( ! empty( $composed['errors'] ) ) {
                $invalid++;
                $notices[] = array(
                    'type'    => 'error',
                    /* translators: 1: product name, 2: the validation errors for that product */
                    'message' => sprintf( __( '%1$s: %2$s', 'recordtoko' ), $product->get_name(), implode( ' ', $composed['errors'] ) ),
                );
                continue;
            }

            try {
                $result = $writer->createListing( $composed['payload'], $product_id );
            } catch ( \RecordToko\RateLimitedException $e ) {
                $failed++;
                $notices[] = array( 'type' => 'error', 'prominent' => true, 'message' => $e->getMessage() );
                break; // hard rate-limit: abort the whole batch, do not keep hammering.
            }

            if ( 'ok' === $result['outcome'] ) {
                update_post_meta( $product_id, '_recordtoko_listing_id', (int) $result['listing_id'] );
                update_post_meta( $product_id, '_recordtoko_listing_status', 'draft' );
                RecordToko_Order_Listener::prepare_linked_product( $product_id, (float) $composed['payload']['price'] );
                $created++;
            } elseif ( 'practice' === $result['outcome'] ) {
                $practice++;
            } else {
                $failed++;
                $notices[] = array(
                    'type'    => 'error',
                    /* translators: %s: product name */
                    'message' => sprintf( __( '%s: creating the Discogs listing failed — see the log on the Sync tab for details.', 'recordtoko' ), $product->get_name() ),
                );
            }
        }

        if ( $skipped > 0 ) {
            $notices[] = array(
                'type'    => 'success',
                /* translators: %d: number of records skipped because they already have a Discogs listing */
                'message' => sprintf( _n( '%d record already has a Discogs listing and was skipped.', '%d records already have a Discogs listing and were skipped.', $skipped, 'recordtoko' ), $skipped ),
            );
        }
        if ( $practice > 0 ) {
            $notices[] = array(
                'type'    => 'success',
                /* translators: %d: number of Draft listings that would have been created */
                'message' => sprintf( _n( 'Practice mode: would create %d Draft listing — nothing was actually created on Discogs.', 'Practice mode: would create %d Draft listings — nothing was actually created on Discogs.', $practice, 'recordtoko' ), $practice ),
            );
        }
        $notices[] = array(
            'type'    => ( $failed > 0 || $invalid > 0 ) ? 'error' : 'success',
            /* translators: 1: created count, 2: practice count, 3: invalid count, 4: failed count */
            'message' => sprintf( __( 'Create drafts finished: %1$d created, %2$d practice, %3$d invalid, %4$d failed.', 'recordtoko' ), $created, $practice, $invalid, $failed ),
        );
        return $notices;
    }

    /** "Queue drafts for ALL listable records": push every eligible record into the background queue. */
    private static function handle_bulk_queue(): array {
        check_admin_referer( 'recordtoko_listings_bulk', 'recordtoko_listings_bulk_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        // Same set as the "Records not yet on Discogs" overview, unpaginated
        // (hard cap of BULK_CAP records), narrowed to records that already
        // have a Discogs release linked — without a release the composer
        // cannot build a listing anyway.
        $meta_query   = self::unlisted_meta_query();
        $meta_query[] = array(
            'relation' => 'AND',
            array(
                'key'     => '_recordtoko_release_id',
                'compare' => 'EXISTS',
            ),
            array(
                'key'     => '_recordtoko_release_id',
                'value'   => '',
                'compare' => '!=',
            ),
        );

        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => self::BULK_CAP,
                'orderby'        => 'title',
                'order'          => 'ASC',
                'fields'         => 'ids',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only bulk action; filtering on the plugin's own meta is the point.
                'meta_query'     => $meta_query,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- admin-only bulk action; see unlisted_type_query().
                'tax_query'      => self::unlisted_type_query(),
            )
        );

        $ids = array_map( 'intval', $query->posts );
        if ( empty( $ids ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'No listable records with a Discogs release linked were found — nothing was queued.', 'recordtoko' ) ) );
        }

        $queued = RecordToko_Bulk_Lister::queue( $ids );
        if ( 0 === $queued ) {
            return array( array( 'type' => 'success', 'message' => __( 'Everything eligible is already queued or listed — nothing new was added to the queue.', 'recordtoko' ) ) );
        }

        return array(
            array(
                'type'    => 'success',
                /* translators: %d: number of records queued for background Draft creation */
                'message' => sprintf( _n( '%d record queued for Draft creation — it is processed in the background at Discogs\' speed limits; follow progress here and in the change log.', '%d records queued for Draft creation — they are processed in the background at Discogs\' speed limits; follow progress here and in the change log.', $queued, 'recordtoko' ), $queued ),
            ),
        );
    }

    /**
     * "Publish selected drafts": Draft → For Sale, one background action per
     * draft (0.7.6, gap2.5-8), as the bulk Draft creation does. Each draft
     * costs three Discogs requests (read, publish, read again); inside the
     * page request a large selection ran into the rate limit's 61-second
     * pause and the web server's timeout, and was cut off half way. Checked
     * here against what the shop knows only; the action checks again and
     * asks Discogs (handle_publish()).
     */
    private static function handle_publish_drafts(): array {
        check_admin_referer( 'recordtoko_listings_publish', 'recordtoko_listings_publish_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $selected = self::posted_selection( 'recordtoko_publish_selected' );
        if ( empty( $selected ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Select at least one draft first.', 'recordtoko' ) ) );
        }
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Action Scheduler is unavailable (it ships with WooCommerce) — the drafts cannot be queued for publishing.', 'recordtoko' ) ) );
        }

        $queued  = 0;
        $already = 0;
        $skipped = 0;
        $failed  = 0;
        $notices = array();

        foreach ( $selected as $product_id ) {
            $product = wc_get_product( $product_id );
            $blocker = self::publish_blocker( (int) $product_id, $product );
            if ( 'sold' === $blocker ) {
                // Sold since the Draft was made (a shop order, a sale at home): nothing left to
                // put on sale. Publishing would offer a record the shop knows is gone.
                $skipped++;
                $notices[] = array(
                    'type'    => 'warning',
                    /* translators: %s: product name */
                    'message' => sprintf( __( '%s: not published — it sold since the draft was made (no copy left in the shop).', 'recordtoko' ), $product->get_name() ),
                );
                continue;
            }
            if ( '' !== $blocker ) {
                $skipped++;
                continue;
            }
            $args = array( (int) $product_id );
            if ( as_has_scheduled_action( self::PUBLISH_HOOK, $args, RecordToko_Sync_Scheduler::GROUP ) ) {
                $already++;
                continue;
            }
            if ( as_enqueue_async_action( self::PUBLISH_HOOK, $args, RecordToko_Sync_Scheduler::GROUP ) ) {
                $queued++;
            } else {
                $failed++;
            }
        }

        $notices[] = array(
            'type'    => $failed > 0 ? 'error' : 'success',
            'message' => sprintf(
                /* translators: 1: drafts queued now, 2: drafts already queued, 3: drafts skipped, 4: drafts that could not be queued */
                _n(
                    '%1$d draft queued for publishing, %2$d already queued, %3$d skipped, %4$d could not be queued. Queued drafts go For Sale in the background at Discogs\' speed limits; reload this page to see them leave this list. The log on the Sync tab shows each one.',
                    '%1$d drafts queued for publishing, %2$d already queued, %3$d skipped, %4$d could not be queued. Queued drafts go For Sale in the background at Discogs\' speed limits; reload this page to see them leave this list. The log on the Sync tab shows each one.',
                    $queued,
                    'recordtoko'
                ),
                $queued,
                $already,
                $skipped,
                $failed
            ),
        );
        return $notices;
    }

    /**
     * Why a selected record is not published: 'not-draft' (gone, unlinked, or
     * no longer a Draft here), 'sold' (no copy left in the shop), '' = go.
     *
     * @param WC_Product|false|null $product
     */
    private static function publish_blocker( int $product_id, $product ): string {
        $listing_id = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
        $status     = (string) get_post_meta( $product_id, '_recordtoko_listing_status', true );
        if ( ! $product || $listing_id <= 0 || 'draft' !== $status ) {
            return 'not-draft';
        }
        $open = max( 0, (int) get_post_meta( $product_id, '_recordtoko_pending', true ) );
        return (int) $product->get_stock_quantity() - $open < 1 ? 'sold' : '';
    }

    /**
     * Background action (0.7.6, gap2.5-8): publishes one queued Draft. Checked
     * again first, as things may have changed since the click: still a Draft
     * here, still a copy left in the shop. A hard Discogs rate limit tries it
     * again in 15 minutes; every other outcome is in the change log
     * (DiscogsWriter::resumeListing()).
     *
     * @param int $product_id
     */
    public static function handle_publish( $product_id ): void {
        $product_id = (int) $product_id;
        $product    = wc_get_product( $product_id );
        $blocker    = self::publish_blocker( $product_id, $product );
        if ( 'not-draft' === $blocker ) {
            return;
        }
        $listing_id = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
        $c          = recordtoko_container();
        if ( 'sold' === $blocker ) {
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', sprintf( 'Draft %d not published: "%s" sold since it was queued (no copy left in the shop)', $listing_id, $product->get_name() ) );
            return;
        }
        try {
            $outcome = $c['writer']->resumeListing( $listing_id, $product_id );
        } catch ( \RecordToko\RateLimitedException $e ) {
            if ( function_exists( 'as_schedule_single_action' ) ) {
                as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, self::PUBLISH_HOOK, array( $product_id ), RecordToko_Sync_Scheduler::GROUP );
            }
            $c['logger']->log( 'RTK-' . $listing_id, 'sync-skip', 'Draft not published yet: Discogs asked for a long pause — tried again in 15 minutes' );
            return;
        }
        // 'for-sale': the seller already published the Draft on Discogs itself (0.7.6).
        if ( 'ok' === $outcome || 'for-sale' === $outcome ) {
            update_post_meta( $product_id, '_recordtoko_listing_status', 'for_sale' );
        }
    }

    /** Drafts still waiting in the background queue to be published. */
    public static function publish_pending(): int {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return 0;
        }
        $ids = as_get_scheduled_actions(
            array( 'hook' => self::PUBLISH_HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500 ),
            'ids'
        );
        return count( (array) $ids );
    }

    /** "Find release" search: query Discogs and stash the results for render(). */
    private static function handle_release_search(): array {
        check_admin_referer( 'recordtoko_listings_search', 'recordtoko_listings_search_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $product_id = isset( $_POST['recordtoko_search_product'] ) ? (int) $_POST['recordtoko_search_product'] : 0;
        if ( $product_id <= 0 || ! wc_get_product( $product_id ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Unknown product for the release search.', 'recordtoko' ) ) );
        }

        $query = isset( $_POST['recordtoko_search_query'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_search_query'] ) ) : '';
        if ( '' === $query ) {
            return array( array( 'type' => 'error', 'message' => __( 'Enter a search term first — artist and title work best.', 'recordtoko' ) ) );
        }

        try {
            $results = recordtoko_container()['client']->searchReleases( $query );
        } catch ( \RecordToko\RateLimitedException $e ) {
            return array( array( 'type' => 'error', 'prominent' => true, 'message' => $e->getMessage() ) );
        } catch ( \RuntimeException $e ) {
            return array( array( 'type' => 'error', 'message' => $e->getMessage() ) );
        }

        set_transient( 'recordtoko_search_' . $product_id, $results, self::SEARCH_TTL );

        if ( empty( $results ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'No releases found for that search — try fewer words.', 'recordtoko' ) ) );
        }
        return array(
            array(
                'type'    => 'success',
                /* translators: %d: number of Discogs releases found */
                'message' => sprintf( _n( '%d release found — pick the right pressing below.', '%d releases found — pick the right pressing below.', count( $results ), 'recordtoko' ), count( $results ) ),
            ),
        );
    }

    /** "Use this release": link a search result to the product. */
    private static function handle_use_release(): array {
        check_admin_referer( 'recordtoko_listings_use', 'recordtoko_listings_use_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $product_id = isset( $_POST['recordtoko_use_product'] ) ? (int) $_POST['recordtoko_use_product'] : 0;
        $release_id = isset( $_POST['recordtoko_use_release'] ) ? (int) $_POST['recordtoko_use_release'] : 0;
        $product    = $product_id > 0 ? wc_get_product( $product_id ) : false;
        if ( ! $product || $release_id <= 0 ) {
            return array( array( 'type' => 'error', 'message' => __( 'Invalid product or release for linking.', 'recordtoko' ) ) );
        }

        update_post_meta( $product_id, '_recordtoko_release_id', $release_id );
        delete_transient( 'recordtoko_search_' . $product_id );

        return array(
            array(
                'type'    => 'success',
                /* translators: 1: Discogs release id, 2: product name */
                'message' => sprintf( __( 'Release %1$d linked to "%2$s".', 'recordtoko' ), $release_id, $product->get_name() ),
            ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* POST helpers                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * The posted per-row form data, keyed by (int) product id.
     *
     * @return array<int,array<string,string>>
     */
    private static function posted_rows(): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every caller verifies its nonce via check_admin_referer() first; each field is whitelisted/sanitized per use in save_posted_rows()/resolve_release_id().
        $raw = isset( $_POST['recordtoko_listing'] ) && is_array( $_POST['recordtoko_listing'] ) ? wp_unslash( $_POST['recordtoko_listing'] ) : array();

        $rows = array();
        foreach ( $raw as $product_id => $row ) {
            $product_id = (int) $product_id;
            if ( $product_id > 0 && is_array( $row ) ) {
                $rows[ $product_id ] = array_map( 'sanitize_text_field', array_map( 'strval', $row ) );
            }
        }
        return $rows;
    }

    /**
     * The posted checkbox selection for the given field name, as unique ints.
     *
     * @return array<int,int>
     */
    private static function posted_selection( string $field ): array {
        $raw = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? array_map( 'absint', wp_unslash( $_POST[ $field ] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every caller verifies its nonce via check_admin_referer() first; absint() sanitizes every element.

        $ids = array();
        foreach ( $raw as $value ) {
            $id = (int) $value;
            if ( $id > 0 ) {
                $ids[ $id ] = $id;
            }
        }
        return array_values( $ids );
    }

    /**
     * Saves the posted rows to product meta. Never lists anything.
     *
     * @param array<int,int>|null $only_ids Limit the save to these product ids (null = all posted rows).
     * @return int number of products saved
     */
    private static function save_posted_rows( ?array $only_ids = null ): int {
        $saved = 0;
        foreach ( self::posted_rows() as $product_id => $row ) {
            if ( null !== $only_ids && ! in_array( $product_id, $only_ids, true ) ) {
                continue;
            }
            if ( ! wc_get_product( $product_id ) ) {
                continue;
            }

            $release_id = isset( $row['release_id'] ) ? (int) $row['release_id'] : 0;
            update_post_meta( $product_id, '_recordtoko_release_id', $release_id > 0 ? $release_id : '' );

            $media = (string) ( $row['media'] ?? '' );
            if ( '' === $media || in_array( $media, \RecordToko\ListingComposer::mediaConditions(), true ) ) {
                update_post_meta( $product_id, '_recordtoko_media_condition', $media );
            }

            $sleeve = (string) ( $row['sleeve'] ?? '' );
            if ( '' === $sleeve || in_array( $sleeve, \RecordToko\ListingComposer::sleeveConditions(), true ) ) {
                update_post_meta( $product_id, '_recordtoko_sleeve_condition', $sleeve );
            }

            $price = wc_format_decimal( (string) ( $row['price'] ?? '' ) );
            if ( '' === $price || (float) $price <= 0 ) {
                $price = '';
            }
            update_post_meta( $product_id, '_recordtoko_target_price', $price );

            $saved++;
        }
        return $saved;
    }

    /**
     * The Discogs release id for a product: the posted row value first, then
     * the stored meta, then the release parsed from the legacy Discogs URL.
     *
     * @param array<string,string> $row posted row data (may be empty)
     */
    private static function resolve_release_id( int $product_id, array $row ): int {
        $release_id = isset( $row['release_id'] ) ? (int) $row['release_id'] : 0;
        if ( $release_id > 0 ) {
            return $release_id;
        }
        $release_id = (int) get_post_meta( $product_id, '_recordtoko_release_id', true );
        if ( $release_id > 0 ) {
            return $release_id;
        }
        return self::release_from_url( $product_id );
    }

    /** Release id parsed from the legacy _recordtoko_discogs_url meta (pre-0.3.0 products), or 0. */
    private static function release_from_url( int $product_id ): int {
        $url = (string) get_post_meta( $product_id, '_recordtoko_discogs_url', true );
        if ( '' !== $url && preg_match( '#/release/(\d+)#', $url, $m ) ) {
            return (int) $m[1];
        }
        return 0;
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public static function render(): void {
        $settings = RecordToko_Sync_Scheduler::sync_settings();

        self::render_practice_banner( $settings );
        self::render_requirement_checks();
        ?>
        <p class="description">
            <?php esc_html_e( 'New listings are ALWAYS created as Draft first — review them here or on Discogs, then publish them deliberately. Practice mode prevents even the draft from being created.', 'recordtoko' ); ?>
        </p>
        <?php
        self::maybe_render_search_panel();
        self::render_unlisted_section();
        self::render_drafts_section();
    }

    /** Prominent yellow banner while practice mode is on (always on a copy of the shop); subtle green line when live. */
    private static function render_practice_banner( array $settings ): void {
        if ( RecordToko_Site_Guard::practice( $settings ) ) {
            ?>
            <div class="notice notice-warning" style="border-left-width: 6px; border-left-color: #dba617; background: #fcf9e8; padding: 12px 16px;">
                <p style="font-size: 14px; margin: 0;">
                    <strong><?php esc_html_e( 'Practice mode is ON.', 'recordtoko' ); ?></strong>
                    <?php esc_html_e( 'Creating and publishing listings is only logged — nothing is sent to Discogs. Switch practice mode off on the Sync tab when you are ready to list for real.', 'recordtoko' ); ?>
                </p>
            </div>
            <?php
            return;
        }
        ?>
        <p style="color: #008a20; font-weight: 600;"><?php esc_html_e( 'Live mode — listings are created on Discogs for real.', 'recordtoko' ); ?></p>
        <?php
    }

    /** Warns when the Discogs token is missing (creating listings needs seller auth). */
    private static function render_requirement_checks(): void {
        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            $settings_url = add_query_arg(
                array(
                    'page' => RecordToko_Admin::MENU_SLUG,
                    'tab'  => 'settings',
                ),
                admin_url( 'admin.php' )
            );
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'Listing on Discogs needs a Discogs access token.', 'recordtoko' ),
                esc_url( $settings_url ),
                esc_html__( 'Add one on the Settings tab.', 'recordtoko' )
            );
        }
        // The shop price goes to Discogs as it is (0.7.6): say so when WooCommerce adds tax on top.
        RecordToko_Notices::render_tax_entry_notice();
    }

    /* -------------------- Find-release panel --------------------------- */

    private static function maybe_render_search_panel(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view switch (which product to search a release for), no state change.
        $product_id = isset( $_GET['find_release'] ) ? (int) $_GET['find_release'] : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( $product_id <= 0 ) {
            return;
        }
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- prefill only: re-show the term the user just searched for; the search itself was nonce-checked in handle_release_search().
        $prefill = isset( $_POST['recordtoko_search_query'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_search_query'] ) ) : $product->get_name();
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        ?>
        <h2>
            <?php
            printf(
                /* translators: %s: product name */
                esc_html__( 'Find the Discogs release for "%s"', 'recordtoko' ),
                esc_html( $product->get_name() )
            );
            ?>
        </h2>
        <form method="post" class="recordtoko-inline-form">
            <?php wp_nonce_field( 'recordtoko_listings_search', 'recordtoko_listings_search_nonce' ); ?>
            <input type="hidden" name="recordtoko_search_product" value="<?php echo (int) $product_id; ?>" />
            <input type="text" name="recordtoko_search_query" class="regular-text" value="<?php echo esc_attr( $prefill ); ?>" />
            <?php submit_button( __( 'Search Discogs', 'recordtoko' ), 'secondary', 'submit', false ); ?>
        </form>
        <p>
            <a href="<?php echo esc_url( remove_query_arg( 'find_release' ) ); ?>"><?php esc_html_e( 'Close search', 'recordtoko' ); ?></a>
        </p>
        <?php
        $results = get_transient( 'recordtoko_search_' . $product_id );
        if ( ! is_array( $results ) || empty( $results ) ) {
            return;
        }
        ?>
        <div style="overflow-x:auto;">
            <table class="widefat striped" style="max-width: 900px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Title', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Year', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Format', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Cat#', 'recordtoko' ); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $results as $result ) : ?>
                        <?php
                        if ( ! is_array( $result ) ) {
                            continue;
                        }
                        $release_id = (int) ( $result['id'] ?? 0 );
                        if ( $release_id <= 0 ) {
                            continue;
                        }
                        $format = $result['format'] ?? '';
                        $format = is_array( $format ) ? implode( ', ', array_map( 'strval', $format ) ) : (string) $format;
                        ?>
                        <tr>
                            <td>
                                <a href="<?php echo esc_url( 'https://www.discogs.com/release/' . $release_id ); ?>" target="_blank" rel="noopener noreferrer">
                                    <?php echo esc_html( (string) ( $result['title'] ?? '' ) ); ?>
                                </a>
                            </td>
                            <td><?php echo esc_html( (string) ( $result['year'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( $format ); ?></td>
                            <td><?php echo esc_html( (string) ( $result['catno'] ?? '' ) ); ?></td>
                            <td>
                                <form method="post" class="recordtoko-inline-form">
                                    <?php wp_nonce_field( 'recordtoko_listings_use', 'recordtoko_listings_use_nonce' ); ?>
                                    <input type="hidden" name="recordtoko_use_product" value="<?php echo (int) $product_id; ?>" />
                                    <input type="hidden" name="recordtoko_use_release" value="<?php echo (int) $release_id; ?>" />
                                    <?php submit_button( __( 'Use this release', 'recordtoko' ), 'secondary small', 'submit', false ); ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /* -------------------- Records not yet on Discogs -------------------- */

    /**
     * The meta_query selecting in-stock records that are offered for Discogs
     * but have no listing yet — shared by the overview table and the bulk
     * queue action so both always work from exactly the same set.
     *
     * @return array<int|string,mixed>
     */
    private static function unlisted_meta_query(): array {
        return array(
            'relation' => 'AND',
            // Offered for listing: flag missing or anything but '0'.
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_recordtoko_sync_to_discogs',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_recordtoko_sync_to_discogs',
                    'value'   => '0',
                    'compare' => '!=',
                ),
            ),
            // Not on Discogs yet: listing id missing or empty.
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_recordtoko_listing_id',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_recordtoko_listing_id',
                    'value'   => '',
                    'compare' => '=',
                ),
            ),
            // In stock: managed stock above zero, or unmanaged but marked in stock.
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_stock',
                    'value'   => 0,
                    'compare' => '>',
                    'type'    => 'NUMERIC',
                ),
                array(
                    'relation' => 'AND',
                    array(
                        'key'     => '_stock_status',
                        'value'   => 'instock',
                        'compare' => '=',
                    ),
                    array(
                        'relation' => 'OR',
                        array(
                            'key'     => '_stock',
                            'compare' => 'NOT EXISTS',
                        ),
                        array(
                            'key'     => '_stock',
                            'value'   => '',
                            'compare' => '=',
                        ),
                    ),
                ),
            ),
        );
    }

    /**
     * Only simple products can be listed (0.7.6): RecordToko follows the
     * stock of one simple product per listing, and a sale of a variation
     * never reaches the parent a link would sit on. The other core types are
     * left out; a product without a type term is simple to WooCommerce and
     * stays in.
     *
     * @return array<int|string,mixed>
     */
    private static function unlisted_type_query(): array {
        return array(
            array(
                'taxonomy' => 'product_type',
                'field'    => 'slug',
                'terms'    => array( 'variable', 'grouped', 'external' ),
                'operator' => 'NOT IN',
            ),
        );
    }

    private static function render_unlisted_section(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only pagination parameter, no state change.
        $page = isset( $_GET['listpage'] ) ? max( 1, (int) $_GET['listpage'] ) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => self::PER_PAGE,
                'paged'          => $page,
                'orderby'        => 'title',
                'order'          => 'ASC',
                'fields'         => 'ids',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin-only overview screen; the whole point is filtering on the plugin's own meta.
                'meta_query'     => self::unlisted_meta_query(),
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- an admin-only overview screen; see unlisted_type_query().
                'tax_query'      => self::unlisted_type_query(),
            )
        );
        ?>
        <h2><?php esc_html_e( 'Records not yet on Discogs', 'recordtoko' ); ?></h2>
        <p class="description"><?php esc_html_e( 'A listing created here holds one copy. For a record with more copies in the shop, raise the quantity on Discogs after publishing; until then RecordToko keeps your shop stock and reminds you in the Sync log.', 'recordtoko' ); ?></p>
        <?php
        self::render_bulk_pending_notice();
        if ( empty( $query->posts ) ) {
            ?>
            <p><?php esc_html_e( 'Every in-stock record is already on Discogs — nothing to list.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_listings_save', 'recordtoko_listings_save_nonce' ); ?>
            <?php wp_nonce_field( 'recordtoko_listings_suggest', 'recordtoko_listings_suggest_nonce' ); ?>
            <?php wp_nonce_field( 'recordtoko_listings_create', 'recordtoko_listings_create_nonce' ); ?>
            <div style="overflow-x:auto;">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <td style="width: 24px;"></td>
                            <th><?php esc_html_e( 'Record', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'SKU', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Shop price', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Discogs release', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Media', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Sleeve', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Discogs price', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Suggestion', 'recordtoko' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $query->posts as $product_id ) : ?>
                            <?php
                            $product = wc_get_product( $product_id );
                            if ( ! $product ) {
                                continue;
                            }
                            self::render_unlisted_row( (int) $product_id, $product );
                            ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p>
                <?php submit_button( __( 'Save details', 'recordtoko' ), 'secondary', 'recordtoko_do_save', false ); ?>
                <?php submit_button( __( 'Get price suggestions', 'recordtoko' ), 'secondary', 'recordtoko_do_suggest', false ); ?>
                <?php submit_button( __( 'Create Discogs drafts for selected', 'recordtoko' ), 'primary', 'recordtoko_do_create', false ); ?>
            </p>
            <p class="description"><?php esc_html_e( 'Price suggestions are cached for at most 6 hours. Leave the Discogs price empty to list at the shop price.', 'recordtoko' ); ?></p>
        </form>
        <?php
        self::render_bulk_form();
        self::render_pagination( $page, (int) $query->max_num_pages );
    }

    /** Blue info block while the background queue is still working through a bulk run. */
    private static function render_bulk_pending_notice(): void {
        $pending = RecordToko_Bulk_Lister::pending();
        if ( $pending <= 0 ) {
            return;
        }
        ?>
        <div class="notice notice-info inline">
            <p>
                <?php
                printf(
                    /* translators: %d: number of Draft creations still waiting in the background queue */
                    esc_html( _n( 'Bulk run in progress: %d draft still queued. This page refreshes the count on reload.', 'Bulk run in progress: %d drafts still queued. This page refreshes the count on reload.', $pending, 'recordtoko' ) ),
                    (int) $pending
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
     * The bulk "queue everything" button in its own small form — deliberately
     * separate from the big per-row form (own nonce, no row data), so it can
     * never be confused with the row-level actions.
     */
    private static function render_bulk_form(): void {
        $settings = RecordToko_Sync_Scheduler::sync_settings();
        ?>
        <form method="post" style="margin: 12px 0;">
            <?php wp_nonce_field( 'recordtoko_listings_bulk', 'recordtoko_listings_bulk_nonce' ); ?>
            <?php submit_button( __( 'Queue drafts for ALL listable records', 'recordtoko' ), 'secondary', 'recordtoko_do_bulk', false ); ?>
            <p class="description">
                <?php esc_html_e( 'Creates Drafts for every listable record that has a Discogs release linked — records without a release or with \'do not offer on Discogs\' are skipped and logged. Nothing is published automatically.', 'recordtoko' ); ?>
                <?php if ( RecordToko_Site_Guard::practice( $settings ) ) : ?>
                    <?php esc_html_e( 'Practice mode is ON: the queue only produces log entries — nothing is created on Discogs.', 'recordtoko' ); ?>
                <?php endif; ?>
            </p>
        </form>
        <?php
    }

    /** One row of the not-yet-on-Discogs table. */
    private static function render_unlisted_row( int $product_id, WC_Product $product ): void {
        $release_id = (int) get_post_meta( $product_id, '_recordtoko_release_id', true );
        if ( $release_id <= 0 ) {
            // Legacy product: show the release parsed from the Discogs URL as a
            // proposal in the input — writing it back to meta is a POST action,
            // never something render() does.
            $release_id = self::release_from_url( $product_id );
        }

        $media  = (string) get_post_meta( $product_id, '_recordtoko_media_condition', true );
        $sleeve = (string) get_post_meta( $product_id, '_recordtoko_sleeve_condition', true );
        $target = (string) get_post_meta( $product_id, '_recordtoko_target_price', true );

        $shop_price = (string) $product->get_regular_price();
        $field      = 'recordtoko_listing[' . $product_id . ']';
        ?>
        <tr>
            <td>
                <input type="checkbox" name="recordtoko_selected[]" value="<?php echo (int) $product_id; ?>" />
            </td>
            <td>
                <a href="<?php echo esc_url( (string) get_edit_post_link( $product_id ) ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
            </td>
            <td><?php echo esc_html( $product->get_sku() ); ?></td>
            <td><?php echo '' !== $shop_price ? wp_kses_post( wc_price( (float) $shop_price ) ) : '&mdash;'; ?></td>
            <td>
                <input type="number" min="1" step="1" style="width: 8em;" name="<?php echo esc_attr( $field ); ?>[release_id]" value="<?php echo $release_id > 0 ? (int) $release_id : ''; ?>" />
                <?php if ( $release_id > 0 ) : ?>
                    <a href="<?php echo esc_url( 'https://www.discogs.com/release/' . $release_id ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'view', 'recordtoko' ); ?></a>
                <?php else : ?>
                    <a href="<?php echo esc_url( add_query_arg( 'find_release', $product_id ) ); ?>"><?php esc_html_e( 'Find release', 'recordtoko' ); ?></a>
                <?php endif; ?>
            </td>
            <td><?php self::render_condition_select( $field . '[media]', $media, \RecordToko\ListingComposer::mediaConditions() ); ?></td>
            <td><?php self::render_condition_select( $field . '[sleeve]', $sleeve, \RecordToko\ListingComposer::sleeveConditions() ); ?></td>
            <td>
                <input type="number" min="0" step="0.01" style="width: 7em;" name="<?php echo esc_attr( $field ); ?>[price]" value="<?php echo esc_attr( $target ); ?>" placeholder="<?php echo esc_attr( $shop_price ); ?>" />
            </td>
            <td><?php self::render_suggestion_cell( $release_id, $media ); ?></td>
        </tr>
        <?php
    }

    /** Condition dropdown: full grading value as option value, short label on screen. */
    private static function render_condition_select( string $name, string $current, array $options ): void {
        ?>
        <select name="<?php echo esc_attr( $name ); ?>">
            <option value="">&mdash;</option>
            <?php foreach ( $options as $option ) : ?>
                <option value="<?php echo esc_attr( $option ); ?>" <?php selected( $current, $option ); ?>><?php echo esc_html( self::condition_abbrev( $option ) ); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    /** The cached Discogs price suggestion for the chosen media condition, or a dash. */
    private static function render_suggestion_cell( int $release_id, string $media ): void {
        $suggestions = $release_id > 0 ? get_transient( 'recordtoko_pricesug_' . $release_id ) : false;
        if ( ! is_array( $suggestions ) || '' === $media || ! isset( $suggestions[ $media ] ) || ! is_array( $suggestions[ $media ] ) ) {
            echo '&mdash;';
            return;
        }
        $value    = (float) ( $suggestions[ $media ]['value'] ?? 0 );
        $currency = (string) ( $suggestions[ $media ]['currency'] ?? '' );
        if ( $value <= 0 ) {
            echo '&mdash;';
            return;
        }
        printf(
            /* translators: 1: currency code, 2: suggested amount, 3: media condition abbreviation */
            esc_html__( 'Discogs suggests %1$s %2$s for %3$s', 'recordtoko' ),
            esc_html( $currency ),
            esc_html( number_format_i18n( $value, 2 ) ),
            esc_html( self::condition_abbrev( $media ) )
        );
    }

    /** 'Very Good Plus (VG+)' → 'VG+'; values without parentheses stay as-is. */
    private static function condition_abbrev( string $condition ): string {
        if ( preg_match( '/\(([^()]+)\)\s*$/', $condition, $m ) ) {
            return $m[1];
        }
        return $condition;
    }

    /** Numbered pagination links for the unlisted table (&listpage=N). */
    private static function render_pagination( int $current, int $total ): void {
        if ( $total <= 1 ) {
            return;
        }
        $links = paginate_links(
            array(
                'base'    => add_query_arg( 'listpage', '%#%' ),
                'format'  => '',
                'current' => $current,
                'total'   => $total,
            )
        );
        if ( ! is_string( $links ) || '' === $links ) {
            return;
        }
        echo '<p class="recordtoko-pagination">' . wp_kses_post( $links ) . '</p>';
    }

    /* -------------------- Drafts ready to publish ----------------------- */

    private static function render_drafts_section(): void {
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => self::DRAFTS_CAP,
                'orderby'        => 'title',
                'order'          => 'ASC',
                'fields'         => 'ids',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin-only overview screen; the whole point is filtering on the plugin's own meta.
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'value'   => '',
                        'compare' => '!=',
                    ),
                    array(
                        'key'     => '_recordtoko_listing_status',
                        'value'   => 'draft',
                        'compare' => '=',
                    ),
                ),
            )
        );
        ?>
        <hr />
        <h2><?php esc_html_e( 'Drafts ready to publish', 'recordtoko' ); ?></h2>
        <?php
        $publishing = self::publish_pending();
        if ( $publishing > 0 ) {
            ?>
            <div class="notice notice-info inline">
                <p>
                    <?php
                    printf(
                        /* translators: %d: number of drafts still waiting in the background queue to be published */
                        esc_html( _n( 'Publishing in progress: %d draft still queued. Reload this page to update the list.', 'Publishing in progress: %d drafts still queued. Reload this page to update the list.', $publishing, 'recordtoko' ) ),
                        (int) $publishing
                    );
                    ?>
                </p>
            </div>
            <?php
        }
        if ( empty( $query->posts ) ) {
            ?>
            <p><?php esc_html_e( 'No drafts waiting.', 'recordtoko' ); ?></p>
            <?php
            return;
        }
        ?>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_listings_publish', 'recordtoko_listings_publish_nonce' ); ?>
            <div style="overflow-x:auto;">
                <table class="widefat striped" style="max-width: 900px;">
                    <thead>
                        <tr>
                            <td style="width: 24px;"></td>
                            <th><?php esc_html_e( 'Record', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Discogs listing', 'recordtoko' ); ?></th>
                            <th><?php esc_html_e( 'Price', 'recordtoko' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $query->posts as $product_id ) : ?>
                            <?php
                            $product = wc_get_product( $product_id );
                            if ( ! $product ) {
                                continue;
                            }
                            $listing_id = (int) get_post_meta( $product_id, '_recordtoko_listing_id', true );
                            $target     = (string) get_post_meta( $product_id, '_recordtoko_target_price', true );
                            $price      = '' !== $target ? $target : (string) $product->get_regular_price();
                            ?>
                            <tr>
                                <td>
                                    <input type="checkbox" name="recordtoko_publish_selected[]" value="<?php echo (int) $product_id; ?>" />
                                </td>
                                <td>
                                    <a href="<?php echo esc_url( (string) get_edit_post_link( (int) $product_id ) ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
                                </td>
                                <td>
                                    <a href="<?php echo esc_url( 'https://www.discogs.com/sell/item/' . $listing_id ); ?>" target="_blank" rel="noopener noreferrer">
                                        <?php
                                        printf(
                                            /* translators: %d: Discogs listing id */
                                            esc_html__( 'Draft #%d', 'recordtoko' ),
                                            (int) $listing_id
                                        );
                                        ?>
                                    </a>
                                </td>
                                <td><?php echo '' !== $price ? wp_kses_post( wc_price( (float) $price ) ) : '&mdash;'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p><?php submit_button( __( 'Publish selected drafts (For Sale)', 'recordtoko' ), 'primary', 'submit', false ); ?></p>
        </form>
        <?php
    }
}
