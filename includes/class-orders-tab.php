<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Orders tab under WooCommerce → Discogs Sync: a read-only dashboard that
 * combines the latest Discogs orders and shop orders in one list, shows
 * simple 30/90-day insights per channel, and lists the ten longest-standing
 * listed records (slow movers).
 *
 * RecordToko_Admin routes here: handle_actions() (POST processing, returns
 * notices) runs before render() (output). The single POST path verifies its
 * own nonce plus current_user_can( 'manage_woocommerce' ).
 *
 * Discogs data is cached for 5 minutes (well inside the 6-hour ToS ceiling);
 * the refresh button simply drops that cache.
 */
class RecordToko_Orders_Tab {

    const CAP = 'manage_woocommerce';

    /** Transient holding the latest Discogs orders. */
    const CACHE_KEY = 'recordtoko_orders_cache';

    /** Dashboard cache: 5 minutes (ToS ceiling is 6 hours — we stay far under it). */
    const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    /** Held by the cache instead of orders when Discogs could not be reached (0.7.6). */
    const UNREACHABLE = 'unreachable';

    /** How long a failed fetch is remembered; "Refresh Discogs orders" forgets it at once. */
    const FAIL_TTL = 2 * MINUTE_IN_SECONDS;

    /** Seconds a page load waits for Discogs at most. */
    const FETCH_TIMEOUT = 8;

    /** How many recent orders we ask each side for. */
    const DISCOGS_FETCH = 25;
    const SHOP_FETCH    = 25;

    /** Cap on the combined recent-orders table. */
    const MAX_ROWS = 30;

    /** Hard cap on the insights order queries. */
    const INSIGHTS_CAP = 1000;

    public static function init(): void {}

    /* ------------------------------------------------------------------ */
    /* POST handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Handles the Orders-tab form submissions. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string}>
     */
    public static function handle_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the isset() check below only routes to the matching handler; the handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_orders_refresh_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_refresh() );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $notices;
    }

    /**
     * "Refresh Discogs orders": drop the order cache so render() fetches fresh.
     *
     * @return array<int,array{type:string,message:string}>
     */
    private static function handle_refresh(): array {
        check_admin_referer( 'recordtoko_orders_refresh', 'recordtoko_orders_refresh_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        delete_transient( self::CACHE_KEY );

        return array(
            array(
                'type'    => 'success',
                'message' => __( 'Cache cleared — showing fresh Discogs orders.', 'recordtoko' ),
            ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public static function render(): void {
        $has_token     = '' !== (string) get_option( 'recordtoko_token', '' );
        $discogs_error = false;
        $discogs       = $has_token ? self::discogs_orders( $discogs_error ) : array();

        self::render_recent_orders( $discogs, $has_token, $discogs_error );
        self::render_insights( $discogs, $has_token, $discogs_error );
        self::render_slow_movers();
    }

    /**
     * The latest Discogs orders, from the 5-minute transient when present.
     * A failure is remembered for FAIL_TTL, so reloading the tab while
     * Discogs is busy or down does not ask (and wait) again (0.7.6).
     *
     * @param bool $error Set to true when Discogs could not be reached.
     * @return array<int,array> order arrays (only the fields the tab shows), newest first
     */
    private static function discogs_orders( bool &$error ): array {
        $cached = get_transient( self::CACHE_KEY );
        if ( is_array( $cached ) ) {
            return $cached;
        }
        if ( self::UNREACHABLE === $cached ) {
            $error = true;
            return array();
        }

        try {
            $orders = self::shown_fields( self::page_client()->getRecentOrders( self::DISCOGS_FETCH ) );
        } catch ( \Throwable $e ) {
            set_transient( self::CACHE_KEY, self::UNREACHABLE, self::FAIL_TTL );
            $error = true;
            return array();
        }

        set_transient( self::CACHE_KEY, $orders, self::CACHE_TTL );
        return $orders;
    }

    /**
     * Only what this tab shows (0.7.6): order number, date, total, status,
     * the buyer's Discogs name and the item titles. Discogs also sends the
     * shipping address and messages; without an object cache the transient
     * is a database row, so those never go into it.
     *
     * @param array<int,mixed> $orders Raw orders from the API.
     * @return array<int,array>
     */
    private static function shown_fields( array $orders ): array {
        $kept = array();
        foreach ( $orders as $order ) {
            if ( ! is_array( $order ) ) {
                continue;
            }
            $items = array();
            foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
                $items[] = array( 'release' => array( 'description' => is_array( $item ) ? (string) ( $item['release']['description'] ?? '' ) : '' ) );
            }
            $row = array_intersect_key( $order, array( 'id' => 1, 'created' => 1, 'status' => 1 ) );
            $row['items'] = $items;
            if ( isset( $order['total'] ) && is_array( $order['total'] ) ) {
                $row['total'] = array_intersect_key( $order['total'], array( 'value' => 1, 'currency' => 1 ) );
            }
            if ( isset( $order['buyer']['username'] ) ) {
                $row['buyer'] = array( 'username' => $order['buyer']['username'] );
            }
            $kept[] = $row;
        }
        return $kept;
    }

    /**
     * A Discogs client for this page load only (0.7.6): one attempt with a
     * short timeout. The shared client pauses up to 61 seconds for the rate
     * limit and retries a busy server, which held the whole page; here a
     * rate limit or a server error ends the attempt at once.
     */
    private static function page_client(): \RecordToko\DiscogsClient {
        $client = new \RecordToko\DiscogsClient(
            new RecordToko_WP_Transport( self::FETCH_TIMEOUT ),
            (string) get_option( 'recordtoko_token', '' ),
            'RecordToko/' . RECORDTOKO_VERSION . ' +https://wordpress.org/plugins/recordtoko/',
            static function (): void {
                throw new \RuntimeException( 'Discogs asked to wait; the Orders tab does not wait.' );
            }
        );
        if ( class_exists( 'RecordToko_Sync_Scheduler' ) && class_exists( 'RecordToko_Sync_State_Store' ) ) {
            RecordToko_Sync_Scheduler::guard_client( $client, new RecordToko_Sync_State_Store() ); // a token of another account waits for the seller here too
        }
        return $client;
    }

    /* ------------------------------------------------------------------ */
    /* Block 1: recent orders                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Combined read-only table of the latest Discogs and shop orders.
     *
     * @param array<int,array> $discogs       Raw Discogs orders.
     * @param bool             $has_token     Whether a Discogs token is configured.
     * @param bool             $discogs_error Whether the Discogs fetch failed.
     */
    private static function render_recent_orders( array $discogs, bool $has_token, bool $discogs_error ): void {
        ?>
        <h2><?php esc_html_e( 'Recent orders', 'recordtoko' ); ?></h2>
        <?php
        if ( ! $has_token ) {
            $settings_url = add_query_arg(
                array(
                    'page' => RecordToko_Admin::MENU_SLUG,
                    'tab'  => 'settings',
                ),
                admin_url( 'admin.php' )
            );
            printf(
                '<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__( 'Discogs orders need a Discogs access token — showing shop orders only.', 'recordtoko' ),
                esc_url( $settings_url ),
                esc_html__( 'Add one on the Settings tab.', 'recordtoko' )
            );
        } elseif ( $discogs_error ) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__( 'Discogs did not answer right away — showing shop orders only. Use "Refresh Discogs orders" to try again.', 'recordtoko' )
            );
        }

        if ( $has_token ) {
            ?>
            <form method="post" class="recordtoko-inline-form">
                <?php wp_nonce_field( 'recordtoko_orders_refresh', 'recordtoko_orders_refresh_nonce' ); ?>
                <?php submit_button( __( 'Refresh Discogs orders', 'recordtoko' ), 'secondary', 'submit', false ); ?>
            </form>
            <p class="description"><?php esc_html_e( 'Discogs orders are cached for 5 minutes.', 'recordtoko' ); ?></p>
            <?php
        }

        $rows = self::combined_rows( $discogs );
        if ( empty( $rows ) ) {
            ?>
            <p><?php esc_html_e( 'No orders yet — this overview fills up as orders come in.', 'recordtoko' ); ?></p>
            <?php
            return;
        }

        $date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
        ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Date', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Channel', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Order', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Buyer', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Items', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Total', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $rows as $row ) : ?>
                <tr>
                    <td><?php echo esc_html( $row['ts'] > 0 ? wp_date( $date_format, $row['ts'] ) : '—' ); ?></td>
                    <td><?php self::render_channel_badge( $row['channel'] ); ?></td>
                    <td>
                        <?php if ( '' !== $row['url'] ) : ?>
                            <a href="<?php echo esc_url( $row['url'] ); ?>"<?php echo 'discogs' === $row['channel'] ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $row['label'] ); ?></a>
                        <?php else : ?>
                            <?php echo esc_html( $row['label'] ); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php echo esc_html( $row['buyer'] ); ?></td>
                    <td><?php echo esc_html( $row['items'] ); ?></td>
                    <td>
                        <?php
                        if ( 'shop' === $row['channel'] ) {
                            echo wp_kses_post( $row['total'] );
                        } else {
                            echo esc_html( $row['total'] );
                        }
                        ?>
                    </td>
                    <td><?php echo esc_html( $row['status'] ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description"><?php esc_html_e( 'Read-only overview — manage Discogs orders on Discogs, shop orders in WooCommerce.', 'recordtoko' ); ?></p>
        <?php
    }

    /** Small colored channel badge (Discogs light yellow, Shop light blue). */
    private static function render_channel_badge( string $channel ): void {
        if ( 'discogs' === $channel ) {
            ?>
            <span style="display: inline-block; padding: 1px 8px; border-radius: 3px; font-size: 11px; background: #fcf9e8; border: 1px solid #dba617;"><?php esc_html_e( 'Discogs', 'recordtoko' ); ?></span>
            <?php
            return;
        }
        ?>
        <span style="display: inline-block; padding: 1px 8px; border-radius: 3px; font-size: 11px; background: #e5f5fa; border: 1px solid #72aee6;"><?php esc_html_e( 'Shop', 'recordtoko' ); ?></span>
        <?php
    }

    /**
     * Merges Discogs and shop orders into one list, newest first, capped.
     *
     * @param array<int,array> $discogs Raw Discogs orders.
     * @return array<int,array{ts:int,channel:string,url:string,label:string,buyer:string,items:string,total:string,status:string}>
     */
    private static function combined_rows( array $discogs ): array {
        $rows = array();

        foreach ( $discogs as $order ) {
            if ( ! is_array( $order ) ) {
                continue;
            }
            $rows[] = self::discogs_row( $order );
        }

        foreach ( self::recent_shop_orders() as $order ) {
            $rows[] = self::shop_row( $order );
        }

        usort(
            $rows,
            static function ( array $a, array $b ): int {
                return $b['ts'] <=> $a['ts'];
            }
        );

        return array_slice( $rows, 0, self::MAX_ROWS );
    }

    /**
     * The latest shop orders (HPOS-safe: CRUD only).
     *
     * @return array<int,WC_Order>
     */
    private static function recent_shop_orders(): array {
        $orders = wc_get_orders(
            array(
                'type'    => 'shop_order', // refunds are no orders (and carry status completed)
                'limit'   => self::SHOP_FETCH,
                'orderby' => 'date',
                'order'   => 'DESC',
                'status'  => array( 'processing', 'completed', 'on-hold', 'pending' ),
            )
        );

        return array_filter(
            is_array( $orders ) ? $orders : array(),
            static function ( $order ): bool {
                return $order instanceof WC_Order;
            }
        );
    }

    /**
     * Maps a raw Discogs order onto a display row.
     *
     * @param array $order Raw order array from the API.
     * @return array{ts:int,channel:string,url:string,label:string,buyer:string,items:string,total:string,status:string}
     */
    private static function discogs_row( array $order ): array {
        $id = (string) ( $order['id'] ?? '' );
        $ts = strtotime( (string) ( $order['created'] ?? '' ) );

        $total    = '—';
        $currency = (string) ( $order['total']['currency'] ?? '' );
        if ( isset( $order['total']['value'] ) ) {
            $total = trim( number_format_i18n( (float) $order['total']['value'], 2 ) . ' ' . $currency );
        }

        return array(
            'ts'      => false === $ts ? 0 : (int) $ts,
            'channel' => 'discogs',
            'url'     => '' !== $id ? 'https://www.discogs.com/sell/order/' . rawurlencode( $id ) : '',
            'label'   => '' !== $id ? $id : '—',
            'buyer'   => (string) ( $order['buyer']['username'] ?? '—' ),
            'items'   => self::discogs_items_label( (array) ( $order['items'] ?? array() ) ),
            'total'   => $total,
            'status'  => (string) ( $order['status'] ?? '—' ),
        );
    }

    /**
     * Maps a shop order onto a display row.
     *
     * @return array{ts:int,channel:string,url:string,label:string,buyer:string,items:string,total:string,status:string}
     */
    private static function shop_row( WC_Order $order ): array {
        $created = $order->get_date_created();
        $buyer   = trim( (string) $order->get_formatted_billing_full_name() );

        return array(
            'ts'      => null !== $created ? $created->getTimestamp() : 0,
            'channel' => 'shop',
            'url'     => (string) $order->get_edit_order_url(),
            'label'   => '#' . $order->get_order_number(),
            'buyer'   => '' !== $buyer ? $buyer : '—',
            'items'   => self::shop_items_label( $order ),
            'total'   => (string) wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ),
            'status'  => (string) wc_get_order_status_name( $order->get_status() ),
        );
    }

    /**
     * "First release description +N more" for a Discogs order.
     *
     * @param array<int,mixed> $items Raw order items.
     */
    private static function discogs_items_label( array $items ): string {
        $items = array_values( $items );
        $first = '';
        if ( isset( $items[0] ) && is_array( $items[0] ) ) {
            $first = (string) ( $items[0]['release']['description'] ?? '' );
        }
        return self::items_label( $first, count( $items ) );
    }

    /** "First line-item name +N more" for a shop order. */
    private static function shop_items_label( WC_Order $order ): string {
        $items = array_values( $order->get_items() );
        $first = isset( $items[0] ) ? (string) $items[0]->get_name() : '';
        return self::items_label( $first, count( $items ) );
    }

    /** Shared "+N more" suffix logic for the items column. */
    private static function items_label( string $first, int $count ): string {
        if ( '' === $first ) {
            return '—';
        }
        if ( $count > 1 ) {
            /* translators: %d: number of additional items in the order beyond the first */
            $first .= ' ' . sprintf( __( '+%d more', 'recordtoko' ), $count - 1 );
        }
        return $first;
    }

    /* ------------------------------------------------------------------ */
    /* Block 2: insights                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Order counts and revenue per channel over the last 30 and 90 days.
     *
     * @param array<int,array> $discogs       Raw Discogs orders (latest 25 at most).
     * @param bool             $has_token     Whether a Discogs token is configured.
     * @param bool             $discogs_error Whether the Discogs fetch failed.
     */
    private static function render_insights( array $discogs, bool $has_token, bool $discogs_error ): void {
        $shop_30 = self::shop_window_stats( 30 );
        $shop_90 = self::shop_window_stats( 90 );

        $show_discogs = $has_token && ! $discogs_error;
        $discogs_30   = $show_discogs ? self::discogs_window_stats( $discogs, 30 ) : null;
        $discogs_90   = $show_discogs ? self::discogs_window_stats( $discogs, 90 ) : null;
        ?>
        <h2><?php esc_html_e( 'Insights', 'recordtoko' ); ?></h2>
        <table class="widefat striped" style="max-width: 640px;">
            <thead>
                <tr>
                    <th></th>
                    <th><?php esc_html_e( 'Last 30 days', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Last 90 days', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Shop orders', 'recordtoko' ); ?></th>
                    <td><?php echo esc_html( number_format_i18n( $shop_30['count'] ) ); ?></td>
                    <td><?php echo esc_html( number_format_i18n( $shop_90['count'] ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Shop revenue', 'recordtoko' ); ?></th>
                    <td><?php echo wp_kses_post( wc_price( $shop_30['total'] ) ); ?></td>
                    <td><?php echo wp_kses_post( wc_price( $shop_90['total'] ) ); ?></td>
                </tr>
                <?php if ( $show_discogs ) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Discogs orders', 'recordtoko' ); ?></th>
                    <td><?php echo esc_html( number_format_i18n( $discogs_30['count'] ) ); ?></td>
                    <td><?php echo esc_html( number_format_i18n( $discogs_90['count'] ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Discogs revenue', 'recordtoko' ); ?></th>
                    <td><?php echo esc_html( self::format_discogs_revenue( $discogs_30 ) ); ?></td>
                    <td><?php echo esc_html( self::format_discogs_revenue( $discogs_90 ) ); ?></td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php
        if ( $show_discogs && count( $discogs ) >= self::DISCOGS_FETCH ) {
            ?>
            <p class="description"><?php esc_html_e( 'Discogs numbers are based on the latest 25 Discogs orders — the true totals over these windows may be higher.', 'recordtoko' ); ?></p>
            <?php
        }
        ?>
        <p class="description"><?php esc_html_e( 'Shop numbers count processing and completed orders.', 'recordtoko' ); ?></p>
        <?php if ( $show_discogs ) : ?>
        <p class="description"><?php esc_html_e( 'Discogs numbers leave out cancelled and merged orders.', 'recordtoko' ); ?></p>
        <?php endif; ?>
        <?php
    }

    /**
     * Shop order count and revenue since N days ago (HPOS-safe, capped at 1000).
     *
     * @return array{count:int,total:float}
     */
    private static function shop_window_stats( int $days ): array {
        $orders = wc_get_orders(
            array(
                // Hard cap instead of -1: never load an unbounded set.
                'type'         => 'shop_order',
                'limit'        => self::INSIGHTS_CAP,
                'status'       => array( 'processing', 'completed' ),
                'date_created' => '>' . ( time() - $days * DAY_IN_SECONDS ),
            )
        );

        $count = 0;
        $total = 0.0;
        foreach ( is_array( $orders ) ? $orders : array() as $order ) {
            if ( ! $order instanceof WC_Order ) {
                continue;
            }
            $count++;
            $total += (float) $order->get_total() - (float) $order->get_total_refunded();
        }

        return array(
            'count' => $count,
            'total' => $total,
        );
    }

    /**
     * Discogs order count and revenue within the window, from the cached
     * recent orders only. Cancelled orders are no sale, and a merged order
     * lives on in the order it was merged into (0.7.6): both are left out.
     *
     * @param array<int,array> $discogs Raw Discogs orders.
     * @return array{count:int,total:float,currency:string}
     */
    private static function discogs_window_stats( array $discogs, int $days ): array {
        $since    = time() - $days * DAY_IN_SECONDS;
        $count    = 0;
        $total    = 0.0;
        $currency = '';

        foreach ( $discogs as $order ) {
            if ( ! is_array( $order ) ) {
                continue;
            }
            $status = (string) ( $order['status'] ?? '' );
            if ( 0 === strpos( $status, 'Cancelled' ) || 'Merged' === $status ) {
                continue;
            }
            $ts = strtotime( (string) ( $order['created'] ?? '' ) );
            if ( false === $ts || $ts < $since ) {
                continue;
            }
            $count++;
            $total += (float) ( $order['total']['value'] ?? 0 );
            if ( '' === $currency && isset( $order['total']['currency'] ) ) {
                $currency = (string) $order['total']['currency'];
            }
        }

        return array(
            'count'    => $count,
            'total'    => $total,
            'currency' => $currency,
        );
    }

    /**
     * Formats a Discogs revenue figure ("12.50 EUR", "0" when empty).
     *
     * @param array{count:int,total:float,currency:string} $stats Window stats.
     */
    private static function format_discogs_revenue( array $stats ): string {
        if ( 0 === $stats['count'] ) {
            return '0';
        }
        return trim( number_format_i18n( $stats['total'], 2 ) . ' ' . $stats['currency'] );
    }

    /* ------------------------------------------------------------------ */
    /* Block 3: slow movers                                               */
    /* ------------------------------------------------------------------ */

    /** The ten oldest in-stock records that are listed on Discogs. */
    private static function render_slow_movers(): void {
        $query = new WP_Query(
            array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => 10,
                'orderby'        => 'date',
                'order'          => 'ASC',
                'no_found_rows'  => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small capped dashboard query, runs once per page view.
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        'key'     => '_recordtoko_listing_id',
                        'compare' => 'EXISTS',
                    ),
                    array(
                        'key'     => '_stock',
                        'value'   => 0,
                        'compare' => '>',
                        'type'    => 'NUMERIC',
                    ),
                ),
            )
        );
        ?>
        <h2><?php esc_html_e( 'Slow movers', 'recordtoko' ); ?></h2>
        <?php
        if ( empty( $query->posts ) ) {
            ?>
            <p><?php esc_html_e( 'No listed records in stock yet — nothing to show.', 'recordtoko' ); ?></p>
            <?php
            return;
        }

        $date_format = get_option( 'date_format' );
        ?>
        <p class="description"><?php esc_html_e( 'Your ten longest-standing records — consider a price drop or a promotion.', 'recordtoko' ); ?></p>
        <table class="widefat striped" style="max-width: 800px;">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Record', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Price', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'In stock since', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Age', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $query->posts as $post ) : ?>
                    <?php
                    $product = wc_get_product( $post->ID );
                    if ( ! $product ) {
                        continue;
                    }
                    $ts       = (int) get_post_time( 'U', true, $post );
                    $edit_url = get_edit_post_link( $post->ID );
                    $price    = $product->get_price();
                    ?>
                <tr>
                    <td>
                        <?php if ( $edit_url ) : ?>
                            <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
                        <?php else : ?>
                            <?php echo esc_html( $product->get_name() ); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php echo '' !== (string) $price ? wp_kses_post( wc_price( (float) $price ) ) : '&mdash;'; ?></td>
                    <td><?php echo esc_html( $ts > 0 ? wp_date( $date_format, $ts ) : '—' ); ?></td>
                    <td><?php echo esc_html( $ts > 0 ? human_time_diff( $ts ) : '—' ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
