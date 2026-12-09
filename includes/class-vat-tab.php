<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * VAT tab under WooCommerce → Discogs Sync: settings (mode, country,
 * method, rate, mention, threshold), a margin report for the VAT return
 * (globalisation or per-item), a small-business turnover monitor and a
 * static per-country reference.
 *
 * RecordToko_Admin routes here: handle_actions() runs before any output
 * (so the CSV export can send headers), render() prints the tab body.
 * Every POST path verifies its own nonce and 'manage_woocommerce'.
 */
class RecordToko_Vat_Tab {

    const CAP          = 'manage_woocommerce';
    const REPORT_CAP   = 2000;
    const TURNOVER_CAP = 5000;

    /**
     * The CSV download must be hooked on admin_init: the tab router only
     * runs inside the page callback, which WordPress calls AFTER
     * admin-header.php has already sent output — too late for header().
     */
    public static function init(): void {
        add_action( 'admin_init', array( __CLASS__, 'maybe_stream_csv' ) );
    }

    /* ------------------------------------------------------------------ */
    /* POST handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Handles all VAT-tab form submissions. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string}>
     */
    public static function handle_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- isset() checks below only route to the matching handler; each handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_vat_settings_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_settings_save() );
        }
        if ( isset( $_POST['recordtoko_vat_carryover_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_carryover_save() );
        }
        if ( isset( $_POST['recordtoko_vat_export_nonce'] ) ) {
            $notices = array_merge( $notices, self::handle_csv_export() );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $notices;
    }

    private static function handle_settings_save(): array {
        check_admin_referer( 'recordtoko_save_vat_settings', 'recordtoko_vat_settings_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $mode = isset( $_POST['recordtoko_vat_mode'] ) ? sanitize_key( wp_unslash( $_POST['recordtoko_vat_mode'] ) ) : 'normal';
        $mode = in_array( $mode, array( 'normal', 'margin', 'exempt' ), true ) ? $mode : 'normal';

        $country = isset( $_POST['recordtoko_vat_country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['recordtoko_vat_country'] ) ) ) : 'NL';
        $country = in_array( $country, array( 'NL', 'BE', 'DE', 'FR', 'UK', 'EU' ), true ) ? $country : 'NL';

        $method = isset( $_POST['recordtoko_vat_method'] ) ? sanitize_key( wp_unslash( $_POST['recordtoko_vat_method'] ) ) : RecordToko_Vat::default_method( $country );
        $method = in_array( $method, array( 'global', 'item' ), true ) ? $method : RecordToko_Vat::default_method( $country );

        $rate = isset( $_POST['recordtoko_vat_rate'] ) ? (float) $_POST['recordtoko_vat_rate'] : RecordToko_Vat::default_rate( $country );
        $rate = max( 0.0, min( 30.0, $rate ) );

        $margin_default = isset( $_POST['recordtoko_vat_margin_default'] ) ? '1' : '0';

        $notice_text = isset( $_POST['recordtoko_vat_notice_text'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_vat_notice_text'] ) ) : '';

        $threshold = isset( $_POST['recordtoko_vat_kor_threshold'] ) ? (float) $_POST['recordtoko_vat_kor_threshold'] : 0.0;
        $threshold = max( 0.0, $threshold );

        update_option(
            RecordToko_Vat::OPTION,
            array(
                'mode'           => $mode,
                'country'        => $country,
                'method'         => $method,
                'rate'           => $rate,
                'margin_default' => $margin_default,
                'notice_text'    => $notice_text,
                'kor_threshold'  => $threshold,
            )
        );

        return array( array( 'type' => 'success', 'message' => __( 'VAT settings saved.', 'recordtoko' ) ) );
    }

    private static function handle_carryover_save(): array {
        check_admin_referer( 'recordtoko_save_vat_carryover', 'recordtoko_vat_carryover_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        // The carryover is the result of one month and only counts for the month after it.
        $month = isset( $_POST['recordtoko_vat_carryover_month'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_vat_carryover_month'] ) ) : '';
        if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Invalid report month: the carryover was not saved.', 'recordtoko' ) ) );
        }
        $value = isset( $_POST['recordtoko_vat_carryover_value'] ) ? (float) $_POST['recordtoko_vat_carryover_value'] : 0.0;
        $value = max( 0.0, $value );
        update_option(
            'recordtoko_margin_carryover',
            array(
                'from'   => $month,
                'amount' => $value,
            )
        );

        return array(
            array(
                'type'    => 'success',
                /* translators: %s: carryover amount saved for the next period */
                'message' => sprintf( __( 'Carryover of %s saved for the next period.', 'recordtoko' ), number_format_i18n( $value, 2 ) ),
            ),
        );
    }

    /**
     * Fallback branch of the tab router for the CSV export. The real
     * download is streamed from admin_init by maybe_stream_csv() (which
     * exits), so reaching this method means the download could not start:
     * an invalid month, or output that was already sent. Returns the
     * matching error notice.
     */
    private static function handle_csv_export(): array {
        check_admin_referer( 'recordtoko_vat_export_csv', 'recordtoko_vat_export_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', self::posted_export_month() ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Invalid report month for the CSV export.', 'recordtoko' ) ) );
        }

        return array( array( 'type' => 'error', 'message' => __( 'The CSV download could not start. Reload the page and try again.', 'recordtoko' ) ) );
    }

    /**
     * Streams the margin report for one month as a CSV download and exits.
     * Hooked on admin_init so the headers go out before admin-header.php
     * prints anything; on any failure it simply returns and the tab router
     * shows the matching error notice via handle_csv_export().
     */
    public static function maybe_stream_csv(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the isset() only routes to this handler; check_admin_referer() below verifies the nonce before anything else happens.
        if ( ! isset( $_POST['recordtoko_vat_export_nonce'] ) ) {
            return;
        }
        check_admin_referer( 'recordtoko_vat_export_csv', 'recordtoko_vat_export_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $month = self::posted_export_month();
        if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) || headers_sent() ) {
            return;
        }

        $report = self::collect_report( $month );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="recordtoko-margin-report-' . $month . '.csv"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a CSV download to php://output.
        $out = fopen( 'php://output', 'w' );
        fputcsv( $out, array( 'order', 'date', 'sku', 'item', 'sale', 'cost', 'margin' ), ',', '"', '' );
        foreach ( self::csv_rows( $report ) as $row ) {
            fputcsv( $out, $row, ',', '"', '' );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $out );
        exit;
    }

    /**
     * The CSV rows of a report (after the header): one per margin row, then a
     * marker row for each order the page names as left out or changed later,
     * with the order number and the reason in the item column (amounts empty),
     * so the file on its own does not look complete when it is not.
     *
     * @param array $report As collect_report() returns it.
     * @return array<int,array<int,string>>
     */
    private static function csv_rows( array $report ): array {
        $out = array();
        foreach ( $report['rows'] as $row ) {
            $out[] = array(
                self::csv_guard( (string) $row['order'] ),
                self::csv_guard( (string) $row['date'] ),
                self::csv_guard( (string) $row['sku'] ),
                self::csv_guard( (string) $row['item'] ),
                number_format( $row['sale'], 2, '.', '' ),
                null === $row['cost'] ? '' : number_format( $row['cost'], 2, '.', '' ),
                null === $row['cost'] ? '' : number_format( $row['sale'] - $row['cost'], 2, '.', '' ),
            );
        }

        $markers = array();
        if ( ! empty( $report['truncated'] ) ) {
            $markers[] = array(
                '',
                sprintf(
                    /* translators: %d: maximum number of orders the report can process */
                    __( 'Incomplete: more than %d orders in this period, the report was truncated.', 'recordtoko' ),
                    (int) self::REPORT_CAP
                ),
            );
        }
        $groups = array(
            'unknown'   => __( 'Not checked: product deleted permanently. If it was a margin sale, add it yourself.', 'recordtoko' ),
            'foreign'   => __( 'Not included: order in another currency. Add it yourself, in your shop currency.', 'recordtoko' ),
            'later'     => __( 'Refunded after this period: the refund is already taken off here.', 'recordtoko' ),
            'cancelled' => __( 'Not included: cancelled after this period.', 'recordtoko' ),
        );
        foreach ( $groups as $key => $reason ) {
            foreach ( array_unique( (array) ( $report[ $key ] ?? array() ) ) as $order ) {
                $markers[] = array( (string) $order, $reason );
            }
        }
        foreach ( $markers as $marker ) {
            $out[] = array( self::csv_guard( $marker[0] ), '', '', self::csv_guard( $marker[1] ), '', '', '' );
        }
        return $out;
    }

    /** The sanitized month ('YYYY-MM') posted with the CSV-export form, or ''. */
    private static function posted_export_month(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers verify the nonce via check_admin_referer() before calling this.
        return isset( $_POST['recordtoko_vat_month'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_vat_month'] ) ) : '';
    }

    /**
     * Neutralises spreadsheet formula injection: a field starting with
     * '=', '+', '-' or '@' is prefixed with a single quote, unless it is a
     * plain number (so negative amounts stay numeric).
     */
    private static function csv_guard( string $value ): string {
        if ( '' === $value || is_numeric( $value ) ) {
            return $value;
        }
        if ( in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
            return "'" . $value;
        }
        return $value;
    }

    /* ------------------------------------------------------------------ */
    /* Report data                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Collects the margin rows for one calendar month ('YYYY-MM') from paid
     * orders (processing/completed) paid in the month; an order without a
     * payment date counts in the month it was created. Hard-capped at
     * REPORT_CAP orders. Refunds are taken off the order's own month, also
     * when they were made later; 'later' names the orders with margin sales
     * refunded after the month (also fully refunded ones, which have no row).
     * 'cancelled': the paid orders with margin sales cancelled after the month
     * (no refund, so no longer in the report at all).
     *
     * 'live': lines from orders saved before the order line recorded its
     * margin status and purchase price (they follow the product as it is now).
     * 'unknown': per line that could not be checked (its product was deleted),
     * the order number. 'shipping': shipping charged on the orders with margin
     * sales, after refunds; not part of any row.
     *
     * @return array{rows:array<int,array{order:string,date:string,sku:string,item:string,sale:float,cost:float|null}>,orders:int,truncated:bool,live:int,unknown:array<int,string>,shipping:float,later:array<int,string>,foreign:array<int,string>,cancelled:array<int,string>}
     */
    private static function collect_report( string $month ): array {
        $start = $month . '-01';
        $end   = gmdate( 'Y-m-t', (int) strtotime( $month . '-15 12:00:00' ) );

        $selection = self::paid_orders( $start, $end, self::REPORT_CAP );
        $orders    = $selection['orders'];
        $truncated = $selection['truncated'];

        $rows     = array();
        $live     = 0;
        $unknown  = array();
        $shipping = 0.0;
        $later    = array();
        $foreign  = array();
        foreach ( $orders as $order ) {
            // Amounts in another currency cannot be added to the shop's own, nor set
            // against purchase prices in it: left out and named on the page.
            if ( self::foreign_currency( $order ) ) {
                $foreign[] = (string) $order->get_order_number();
                continue;
            }
            $paid    = $order->get_date_paid();
            $created = $order->get_date_created();
            $date    = $paid ? $paid->date( 'Y-m-d' ) : ( $created ? $created->date( 'Y-m-d' ) : '' );

            // A refund entered as an amount for the whole order (not tied to any line —
            // records, shipping or fees) is spread over the record lines still sold, in
            // proportion to what is left of each. Shipping and fee refunds are tied to
            // their own lines and never touch the records.
            $line_level     = 0.0;
            $remaining      = array();
            $order_shipping = 0.0;
            foreach ( array( 'line_item', 'shipping', 'fee' ) as $type ) {
                foreach ( $order->get_items( $type ) as $line ) {
                    $refund = (float) $order->get_total_refunded_for_item( (int) $line->get_id(), $type );
                    foreach ( array_keys( (array) ( $line->get_taxes()['total'] ?? array() ) ) as $tax_id ) {
                        $refund += (float) $order->get_tax_refunded_for_item( (int) $line->get_id(), $tax_id, $type );
                    }
                    $line_level += $refund;
                    if ( 'line_item' === $type ) {
                        $remaining[ (int) $line->get_id() ] = max( 0.0, (float) $line->get_total() + (float) $line->get_total_tax() - $refund );
                    } elseif ( 'shipping' === $type ) {
                        $order_shipping += max( 0.0, (float) $line->get_total() + (float) $line->get_total_tax() - $refund );
                    }
                }
            }
            $gross       = array_sum( $remaining );
            $order_level = max( 0.0, (float) $order->get_total_refunded() - $line_level );

            $order_rows   = 0;
            $margin_lines = 0;
            foreach ( $order->get_items( 'line_item' ) as $item ) {
                $line = self::margin_line( $item );
                if ( null === $line ) {
                    continue;
                }
                if ( $line['unknown'] ) {
                    $unknown[] = (string) $order->get_order_number();
                    continue;
                }
                $margin_lines++;

                // Refunds on this line lower both what was sold and what it cost:
                // a copy that came back is no margin sale.
                $item_id  = (int) $item->get_id();
                $qty      = max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) );
                $refunded = (float) $order->get_total_refunded_for_item( $item_id );
                foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? array() ) ) as $tax_id ) {
                    $refunded += (float) $order->get_tax_refunded_for_item( $item_id, $tax_id );
                }
                $line_gross = (float) $item->get_total() + (float) $item->get_total_tax();
                if ( $order_level > 0.0 && $gross > 0.0 ) {
                    $refunded += $order_level * ( $remaining[ $item_id ] ?? 0.0 ) / $gross;
                }
                $sale = $line_gross - $refunded;
                if ( 0 === $qty && $sale <= 0.0 ) {
                    continue; // fully refunded
                }
                if ( $line['live'] ) {
                    $live++;
                }
                $order_rows++;
                // Copies that came back are in stock again: they carry no cost here. What the
                // shop kept of a returned copy (a fee) is shown without a cost basis.
                $cost = $line['cost'];
                if ( null !== $cost ) {
                    $cost = round( $cost * $qty, 2 );
                }

                $rows[] = array(
                    'order' => (string) $order->get_order_number(),
                    'date'  => $date,
                    'sku'   => $line['sku'],
                    'item'  => (string) $item->get_name(),
                    'sale'  => round( $sale, 2 ),
                    'cost'  => $cost,
                );
            }
            // Shipping charged on an order with margin sales is shown apart; it is not in the margin.
            if ( $order_rows > 0 ) {
                $shipping += $order_shipping;
            }
            if ( $margin_lines > 0 && self::refunded_after( $order, $end ) ) {
                $later[] = (string) $order->get_order_number();
            }
        }

        // A fully refunded order is not in the report at all; if the refund came after
        // the period, the period no longer matches a report made before it: name it.
        $refunded = self::paid_orders( $start, $end, self::REPORT_CAP, array( 'refunded' ) );
        foreach ( $refunded['orders'] as $order ) {
            if ( self::foreign_currency( $order ) || ! self::refunded_after( $order, $end ) ) {
                continue;
            }
            if ( self::has_margin_line( $order ) ) {
                $later[] = (string) $order->get_order_number();
            }
        }

        // A paid order cancelled after the period (the money returned outside
        // WooCommerce, no refund) is not in the report any more either: name it.
        // An order never paid (a payment given up, cancelled by WooCommerce) was
        // never in the report, and is not named.
        $cancelled = array();
        $gone      = self::paid_orders( $start, $end, self::REPORT_CAP, array( 'cancelled' ) );
        foreach ( $gone['orders'] as $order ) {
            $modified = $order->get_date_modified();
            if ( ! $order->get_date_paid() || ! $modified || $modified->date( 'Y-m-d' ) <= $end || self::foreign_currency( $order ) ) {
                continue;
            }
            if ( self::has_margin_line( $order ) ) {
                $cancelled[] = (string) $order->get_order_number();
            }
        }

        return array(
            'rows'      => $rows,
            'orders'    => count( $orders ),
            'truncated' => $truncated,
            'live'      => $live,
            'unknown'   => $unknown,
            'shipping'  => round( $shipping, 2 ),
            'later'     => $later,
            'foreign'   => $foreign,
            'cancelled' => $cancelled,
        );
    }

    /** Whether the order has a line that is a margin sale (one that could be checked). */
    private static function has_margin_line( $order ): bool {
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $line = self::margin_line( $item );
            if ( null !== $line && ! $line['unknown'] ) {
                return true;
            }
        }
        return false;
    }

    /** Whether the order is in another currency than the shop's own. */
    private static function foreign_currency( $order ): bool {
        if ( ! function_exists( 'get_woocommerce_currency' ) || ! is_callable( array( $order, 'get_currency' ) ) ) {
            return false;
        }
        $currency = strtoupper( (string) $order->get_currency() );
        return '' !== $currency && strtoupper( (string) get_woocommerce_currency() ) !== $currency;
    }

    /**
     * Paid orders of a period (dates 'Y-m-d', inclusive), by the date they were
     * paid; an order without a payment date counts by the date it was created.
     * At most $cap orders.
     *
     * @param array<int,string> $statuses
     * @return array{orders:array<int,WC_Order>,truncated:bool}
     */
    private static function paid_orders( string $start, string $end, int $cap, array $statuses = array( 'processing', 'completed' ) ): array {
        $range = $start . '...' . $end;
        $found = array();

        // 'type' => 'shop_order': refunds carry status completed too, and are not orders.
        $paid = wc_get_orders(
            array(
                'type'      => 'shop_order',
                'status'    => $statuses,
                'date_paid' => $range,
                'limit'     => $cap + 1,
            )
        );
        foreach ( is_array( $paid ) ? $paid : array() as $order ) {
            $found[ (int) $order->get_id() ] = $order;
        }

        // Orders created in the period that were not found above: only those without
        // a payment date belong here (the others were paid in another period).
        $created = wc_get_orders(
            array(
                'type'         => 'shop_order',
                'status'       => $statuses,
                'date_created' => $range,
                'limit'        => -1,
                'return'       => 'ids',
            )
        );
        foreach ( is_array( $created ) ? $created : array() as $id ) {
            if ( count( $found ) > $cap ) {
                break;
            }
            if ( isset( $found[ (int) $id ] ) ) {
                continue;
            }
            $order = wc_get_order( $id );
            if ( $order && ! $order->get_date_paid() ) {
                $found[ (int) $id ] = $order;
            }
        }

        $orders    = array_values( $found );
        $truncated = count( $orders ) > $cap;
        if ( $truncated ) {
            $orders = array_slice( $orders, 0, $cap );
        }
        return array(
            'orders'    => $orders,
            'truncated' => $truncated,
        );
    }

    /** Whether any refund on the order was made after $end ('Y-m-d'). */
    private static function refunded_after( $order, string $end ): bool {
        if ( ! is_callable( array( $order, 'get_refunds' ) ) ) {
            return false;
        }
        foreach ( (array) $order->get_refunds() as $refund ) {
            $date = is_callable( array( $refund, 'get_date_created' ) ) ? $refund->get_date_created() : null;
            if ( $date && $date->date( 'Y-m-d' ) > $end ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an order line is a margin sale, with its purchase price per
     * copy and SKU. A line saved since this was recorded keeps what it was
     * sold with (RecordToko_Vat::ITEM_*): later edits of the product, its
     * margin flag or the VAT mode do not change a past month. Only a purchase
     * price that was unknown at the sale is read from the product now. Older
     * lines follow the product as it is now ('live'). A line without that
     * record whose product was deleted permanently cannot be checked:
     * 'unknown' (only in margin mode).
     *
     * @param mixed $item
     * @return array{cost:float|null,sku:string,live:bool,unknown:bool}|null Null: not a margin sale.
     */
    private static function margin_line( $item ): ?array {
        $product   = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
        $treatment = is_callable( array( $item, 'get_meta' ) ) ? (string) $item->get_meta( RecordToko_Vat::ITEM_VAT ) : '';

        if ( '' !== $treatment ) {
            if ( 'margin' !== $treatment ) {
                return null;
            }
            $cost = (string) $item->get_meta( RecordToko_Vat::ITEM_COST );
            $sku  = (string) $item->get_meta( RecordToko_Vat::ITEM_SKU );
            return array(
                'cost'    => '' !== $cost ? (float) $cost : ( $product ? RecordToko_Vat::get_cost( $product ) : null ),
                'sku'     => '' !== $sku ? $sku : ( $product ? (string) $product->get_sku() : '' ),
                'live'    => false,
                'unknown' => false,
            );
        }

        if ( ! $product ) {
            $settings = RecordToko_Vat::settings();
            if ( 'margin' !== $settings['mode'] ) {
                return null;
            }
            return array(
                'cost'    => null,
                'sku'     => '',
                'live'    => true,
                'unknown' => true,
            );
        }
        if ( ! RecordToko_Vat::is_margin_product( $product ) ) {
            return null;
        }
        return array(
            'cost'    => RecordToko_Vat::get_cost( $product ),
            'sku'     => (string) $product->get_sku(),
            'live'    => true,
            'unknown' => false,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Render                                                             */
    /* ------------------------------------------------------------------ */

    public static function render(): void {
        $settings = RecordToko_Vat::settings();
        self::render_settings_form( $settings );
        self::render_margin_report( $settings );
        if ( (float) $settings['kor_threshold'] > 0 ) {
            self::render_turnover_monitor( $settings );
        }
        self::render_reference();
    }

    /* -------------------- Block 1: settings --------------------------- */

    private static function render_settings_form( array $settings ): void {
        $countries = array(
            'NL' => __( 'Netherlands', 'recordtoko' ),
            'BE' => __( 'Belgium', 'recordtoko' ),
            'DE' => __( 'Germany', 'recordtoko' ),
            'FR' => __( 'France', 'recordtoko' ),
            'UK' => __( 'United Kingdom', 'recordtoko' ),
            'EU' => __( 'Other EU country', 'recordtoko' ),
        );
        ?>
        <h2><?php esc_html_e( 'VAT settings', 'recordtoko' ); ?></h2>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_save_vat_settings', 'recordtoko_vat_settings_nonce' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'VAT mode', 'recordtoko' ); ?></th>
                    <td>
                        <fieldset>
                            <label for="recordtoko_vat_mode_normal">
                                <input type="radio" id="recordtoko_vat_mode_normal" name="recordtoko_vat_mode" value="normal" <?php checked( $settings['mode'], 'normal' ); ?> />
                                <strong><?php esc_html_e( 'Normal VAT', 'recordtoko' ); ?></strong> &mdash; <?php esc_html_e( 'WooCommerce tax settings apply as usual.', 'recordtoko' ); ?>
                            </label><br />
                            <label for="recordtoko_vat_mode_margin">
                                <input type="radio" id="recordtoko_vat_mode_margin" name="recordtoko_vat_mode" value="margin" <?php checked( $settings['mode'], 'margin' ); ?> />
                                <strong><?php esc_html_e( 'Margin scheme', 'recordtoko' ); ?></strong> &mdash; <?php esc_html_e( 'second-hand records bought without deductible VAT — no VAT shown to customers, VAT paid over your margin.', 'recordtoko' ); ?>
                            </label><br />
                            <label for="recordtoko_vat_mode_exempt">
                                <input type="radio" id="recordtoko_vat_mode_exempt" name="recordtoko_vat_mode" value="exempt" <?php checked( $settings['mode'], 'exempt' ); ?> />
                                <strong><?php esc_html_e( 'Exempt', 'recordtoko' ); ?></strong> &mdash; <?php esc_html_e( 'small-business scheme (KOR / Kleinunternehmer): no VAT at all.', 'recordtoko' ); ?>
                            </label>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_vat_country"><?php esc_html_e( 'Country', 'recordtoko' ); ?></label></th>
                    <td>
                        <select id="recordtoko_vat_country" name="recordtoko_vat_country">
                            <?php foreach ( $countries as $code => $label ) : ?>
                                <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $settings['country'], $code ); ?>>
                                    <?php
                                    printf(
                                        /* translators: 1: country name, 2: standard VAT rate percentage */
                                        esc_html__( '%1$s (%2$s%% standard rate)', 'recordtoko' ),
                                        esc_html( $label ),
                                        esc_html( number_format_i18n( RecordToko_Vat::default_rate( $code ), 0 ) )
                                    );
                                    ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'Determines the default invoice mention, VAT rate and calculation method.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Calculation method', 'recordtoko' ); ?></th>
                    <td>
                        <fieldset>
                            <label for="recordtoko_vat_method_global">
                                <input type="radio" id="recordtoko_vat_method_global" name="recordtoko_vat_method" value="global" <?php checked( $settings['method'], 'global' ); ?> />
                                <strong><?php esc_html_e( 'Globalisation (period totals)', 'recordtoko' ); ?></strong> &mdash; <?php esc_html_e( 'VAT over total sales minus total purchases per period; a negative margin carries over to the next period. MANDATORY in the Netherlands for gramophone records.', 'recordtoko' ); ?>
                            </label><br />
                            <label for="recordtoko_vat_method_item">
                                <input type="radio" id="recordtoko_vat_method_item" name="recordtoko_vat_method" value="item" <?php checked( $settings['method'], 'item' ); ?> />
                                <strong><?php esc_html_e( 'Per item', 'recordtoko' ); ?></strong> &mdash; <?php esc_html_e( 'VAT per record over its own margin — the UK method (16.67% of the margin); a loss on one record does not offset profit on another.', 'recordtoko' ); ?>
                            </label>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_vat_rate"><?php esc_html_e( 'Standard VAT rate', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="number" step="0.1" min="0" max="30" id="recordtoko_vat_rate" name="recordtoko_vat_rate" value="<?php echo esc_attr( (string) (float) $settings['rate'] ); ?>" />
                        <p class="description"><?php esc_html_e( 'Vinyl is standard-rated everywhere — no country puts records in a reduced band.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Margin items', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_vat_margin_default">
                            <input type="checkbox" id="recordtoko_vat_margin_default" name="recordtoko_vat_margin_default" value="1" <?php checked( $settings['margin_default'], '1' ); ?> />
                            <?php esc_html_e( 'Products without their own setting are margin items', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'This covers every product in the shop, not only imported records. Turn "Margin-scheme item" off on products bought with deductible VAT, such as new stock.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_vat_notice_text"><?php esc_html_e( 'Invoice mention', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="text" class="large-text" id="recordtoko_vat_notice_text" name="recordtoko_vat_notice_text" value="<?php echo esc_attr( (string) $settings['notice_text'] ); ?>" placeholder="<?php echo esc_attr( RecordToko_Vat::default_notice( (string) $settings['country'] ) ); ?>" />
                        <p class="description"><?php esc_html_e( 'Shown with the price and on order confirmations; leave empty for the country default.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_vat_kor_threshold"><?php esc_html_e( 'Small-business turnover threshold', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="number" step="0.01" min="0" id="recordtoko_vat_kor_threshold" name="recordtoko_vat_kor_threshold" value="<?php echo esc_attr( (string) (float) $settings['kor_threshold'] ); ?>" />
                        <p class="description"><?php esc_html_e( 'Set to 0 to switch the turnover monitor off. Note: the FULL sales price counts towards the threshold, not the margin (EU Court C-388/18).', 'recordtoko' ); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Save VAT settings', 'recordtoko' ) ); ?>
        </form>
        <?php
    }

    /* -------------------- Block 2: margin report ----------------------- */

    private static function render_margin_report( array $settings ): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report parameters (month, carryover, purchases), no state change.
        $month = '';
        if ( isset( $_GET['recordtoko_vat_month'] ) ) {
            $candidate = sanitize_text_field( wp_unslash( $_GET['recordtoko_vat_month'] ) );
            if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $candidate ) ) {
                $month = $candidate;
            }
        }
        $typed = null;
        if ( isset( $_GET['recordtoko_vat_carryover'] ) && is_string( $_GET['recordtoko_vat_carryover'] ) && '' !== $_GET['recordtoko_vat_carryover'] ) {
            $typed = max( 0.0, (float) sanitize_text_field( wp_unslash( $_GET['recordtoko_vat_carryover'] ) ) );
        }
        // Global method only: the seller's own total of margin-goods purchases in the period.
        $purchases = null;
        if ( isset( $_GET['recordtoko_vat_purchases'] ) && is_string( $_GET['recordtoko_vat_purchases'] ) && '' !== $_GET['recordtoko_vat_purchases'] ) {
            $purchases = max( 0.0, (float) sanitize_text_field( wp_unslash( $_GET['recordtoko_vat_purchases'] ) ) );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $requested     = '' !== $month;
        $default_month = gmdate( 'Y-m', (int) strtotime( 'first day of previous month', (int) current_time( 'timestamp' ) ) );
        // An empty field takes the carryover saved for the month right before the one asked
        // for; so the field only shows what was typed, and never carries one month's value
        // to another.
        $saved     = self::saved_carryover( $requested ? $month : $default_month );
        $carryover = null !== $typed ? $typed : $saved['amount'];
        ?>
        <hr />
        <h2><?php esc_html_e( 'Margin report', 'recordtoko' ); ?></h2>
        <p class="description"><?php esc_html_e( 'A filing aid for your VAT return — not invoice data. Figures come from paid orders (processing or completed).', 'recordtoko' ); ?></p>
        <p class="description"><?php esc_html_e( 'Each order counts in the month it was paid (an order without a payment date: the month it was created). A refund is taken off the month of the order, also when it was made later.', 'recordtoko' ); ?></p>
        <p class="description"><?php echo esc_html( self::not_included_note() ); ?></p>
        <form method="get">
            <input type="hidden" name="page" value="<?php echo esc_attr( RecordToko_Admin::MENU_SLUG ); ?>" />
            <input type="hidden" name="tab" value="vat" />
            <label for="recordtoko_vat_month"><?php esc_html_e( 'Period', 'recordtoko' ); ?></label>
            <input type="month" id="recordtoko_vat_month" name="recordtoko_vat_month" value="<?php echo esc_attr( $requested ? $month : $default_month ); ?>" />
            <label for="recordtoko_vat_carryover"><?php esc_html_e( 'Carryover', 'recordtoko' ); ?></label>
            <input type="number" step="0.01" min="0" id="recordtoko_vat_carryover" name="recordtoko_vat_carryover" value="<?php echo esc_attr( null !== $typed ? number_format( $typed, 2, '.', '' ) : '' ); ?>" placeholder="<?php echo esc_attr( number_format( $saved['amount'], 2, '.', '' ) ); ?>" />
            <?php submit_button( __( 'Generate report', 'recordtoko' ), 'secondary', 'submit', false ); ?>
            <p class="description"><?php esc_html_e( 'Carryover: negative margin carried over from the previous period — global method only. Leave it empty to use the carryover saved for the month before.', 'recordtoko' ); ?></p>
            <?php if ( 'global' === $settings['method'] ) : ?>
                <p>
                    <label for="recordtoko_vat_purchases"><?php esc_html_e( 'Purchases this period', 'recordtoko' ); ?></label>
                    <input type="number" step="0.01" min="0" id="recordtoko_vat_purchases" name="recordtoko_vat_purchases" value="<?php echo esc_attr( null !== $purchases ? number_format( $purchases, 2, '.', '' ) : '' ); ?>" />
                </p>
                <p class="description"><?php esc_html_e( 'Optional: your total purchases of margin goods in this period, also what you have not sold yet. When filled in, it replaces the purchase price of the records sold.', 'recordtoko' ); ?></p>
            <?php endif; ?>
        </form>
        <?php
        if ( ! $requested ) {
            return;
        }

        if ( 'margin' !== $settings['mode'] ) {
            echo '<div class="notice notice-warning inline"><p>' .
                esc_html__( 'The VAT mode is not set to Margin scheme: only sales recorded as margin sales when they were ordered are shown.', 'recordtoko' ) .
                '</p></div>';
        }

        $report = self::collect_report( $month );
        $rows   = $report['rows'];
        $rate   = (float) $settings['rate'];

        $missing = 0;
        foreach ( $rows as $row ) {
            if ( null === $row['cost'] ) {
                $missing++;
            }
        }

        if ( $report['truncated'] ) {
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %d: maximum number of orders the report can process */
                        __( 'More than %d orders in this period — the report was truncated and is incomplete.', 'recordtoko' ),
                        (int) self::REPORT_CAP
                    )
                )
            );
        }

        if ( ! empty( $report['unknown'] ) ) {
            $count = count( $report['unknown'] );
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: 1: number of order lines, 2: comma-separated order numbers */
                        _n(
                            '%1$d order line could not be checked because its product was deleted permanently (order %2$s). If it was a margin sale, add it yourself.',
                            '%1$d order lines could not be checked because their products were deleted permanently (orders %2$s). If they were margin sales, add them yourself.',
                            $count,
                            'recordtoko'
                        ),
                        $count,
                        implode( ', ', array_unique( $report['unknown'] ) )
                    )
                )
            );
        }

        if ( ! empty( $report['foreign'] ) ) {
            $count = count( $report['foreign'] );
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: 1: number of orders, 2: comma-separated order numbers */
                        _n(
                            '%1$d order in another currency is not in this report (order %2$s). Add it yourself, in your shop currency.',
                            '%1$d orders in another currency are not in this report (orders %2$s). Add them yourself, in your shop currency.',
                            $count,
                            'recordtoko'
                        ),
                        $count,
                        implode( ', ', $report['foreign'] )
                    )
                )
            );
        }

        if ( ! empty( $report['later'] ) ) {
            $later = array_unique( $report['later'] );
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %s: comma-separated order numbers */
                        _n(
                            'Refunded after this period: order %s. Its refund is already taken off here, so this report differs from one made before the refund. Ask your accountant how to correct a return you already filed.',
                            'Refunded after this period: orders %s. Their refunds are already taken off here, so this report differs from one made before the refunds. Ask your accountant how to correct a return you already filed.',
                            count( $later ),
                            'recordtoko'
                        ),
                        implode( ', ', $later )
                    )
                )
            );
        }

        if ( ! empty( $report['cancelled'] ) ) {
            $cancelled = array_unique( $report['cancelled'] );
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %s: comma-separated order numbers */
                        _n(
                            'Cancelled after this period: order %s. It is no longer in this report.',
                            'Cancelled after this period: orders %s. They are no longer in this report.',
                            count( $cancelled ),
                            'recordtoko'
                        ),
                        implode( ', ', $cancelled )
                    )
                )
            );
        }

        if ( empty( $rows ) ) {
            echo '<p>' . esc_html__( 'No margin-scheme sales were found in this period.', 'recordtoko' ) . '</p>';
        }

        $calc = recordtoko_container()['margin'];

        if ( 'global' === $settings['method'] ) {
            $sales = 0.0;
            $costs = 0.0;
            foreach ( $rows as $row ) {
                $sales = round( $sales + $row['sale'], 2 );
                if ( null !== $row['cost'] ) {
                    $costs = round( $costs + $row['cost'], 2 );
                }
            }
            // By default the purchase price of the records sold is subtracted (not the
            // statutory figure, see the note below); purchases entered for the period replace it.
            $result = $calc->globalised( $sales, null !== $purchases ? $purchases : $costs, $carryover, $rate );
            ?>
            <div style="overflow-x:auto;">
                <table class="widefat striped" style="max-width:520px;">
                    <tbody>
                        <tr><th scope="row"><?php esc_html_e( 'Sales', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $sales, 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Purchase price of the records sold', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $costs, 2 ) ); ?></td></tr>
                        <?php if ( null !== $purchases ) : ?>
                            <tr><th scope="row"><?php esc_html_e( 'Purchases this period (entered)', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $purchases, 2 ) ); ?></td></tr>
                        <?php endif; ?>
                        <tr><th scope="row"><?php esc_html_e( 'Missing purchase prices', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $missing ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Carryover applied', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $carryover, 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Margin', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['margin'], 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'VAT due', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['vat'], 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'New carryover', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['carryover'], 2 ) ); ?></td></tr>
                        <?php self::render_shipping_row( (float) $report['shipping'] ); ?>
                    </tbody>
                </table>
            </div>
            <p class="description"><?php esc_html_e( 'Globalisation as the law describes it subtracts everything you bought for resale in the period, also what you have not sold yet. RecordToko only knows the purchase prices of the records sold: enter your total purchases under "Purchases this period" to use those instead.', 'recordtoko' ); ?></p>
            <?php self::render_carryover_note( $saved, null !== $typed ); ?>
            <form method="post" class="recordtoko-inline-form">
                <?php wp_nonce_field( 'recordtoko_save_vat_carryover', 'recordtoko_vat_carryover_nonce' ); ?>
                <input type="hidden" name="recordtoko_vat_carryover_value" value="<?php echo esc_attr( number_format( (float) $result['carryover'], 2, '.', '' ) ); ?>" />
                <input type="hidden" name="recordtoko_vat_carryover_month" value="<?php echo esc_attr( $month ); ?>" />
                <?php submit_button( __( 'Save carryover for next period', 'recordtoko' ), 'secondary', 'submit', false ); ?>
            </form>
            <?php
        } else {
            $calc_rows = array();
            foreach ( $rows as $row ) {
                $calc_rows[] = array(
                    'sale' => $row['sale'],
                    'cost' => $row['cost'],
                );
            }
            $result = $calc->perItem( $calc_rows, $rate );
            ?>
            <div style="overflow-x:auto;">
                <table class="widefat striped" style="max-width:520px;">
                    <tbody>
                        <tr><th scope="row"><?php esc_html_e( 'Items', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['items'] ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Sales', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['sales'], 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Purchase price of the records sold', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['costs'], 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Missing purchase prices', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['missing_cost'] ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Margin (profitable items)', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['margin'], 2 ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'VAT due', 'recordtoko' ); ?></th><td><?php echo esc_html( number_format_i18n( $result['vat'], 2 ) ); ?></td></tr>
                        <?php self::render_shipping_row( (float) $report['shipping'] ); ?>
                    </tbody>
                </table>
            </div>
            <p class="description">
                <?php
                printf(
                    /* translators: %s: VAT fraction of the margin as a percentage, e.g. 16.67 */
                    esc_html__( 'Under the per-item method VAT is %s%% of the margin; negative margins are not offset.', 'recordtoko' ),
                    esc_html( number_format_i18n( $calc->vatFraction( $rate ) * 100, 2 ) )
                );
                ?>
            </p>
            <?php
        }

        if ( $missing > 0 ) {
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %d: number of sold items without a stored purchase price */
                        _n(
                            '%d sold item has no purchase price. Add purchase prices on the product pages for a complete report.',
                            '%d sold items have no purchase price. Add purchase prices on the product pages for a complete report.',
                            $missing,
                            'recordtoko'
                        ),
                        (int) $missing
                    )
                )
            );
        }
        if ( $report['shipping'] > 0 ) {
            echo '<p class="description">' . esc_html__( 'In many countries shipping you charge counts as part of the selling price. The margin above leaves it out: ask your accountant whether to add it.', 'recordtoko' ) . '</p>';
        }

        if ( $report['live'] > 0 ) {
            printf(
                '<p class="description">%s</p>',
                esc_html(
                    sprintf(
                        /* translators: %d: number of report lines from orders placed before the purchase price was stored with the order */
                        _n(
                            '%d line comes from an order placed before RecordToko stored the purchase price and margin status with the order: it follows the product as it is now.',
                            '%d lines come from orders placed before RecordToko stored the purchase price and margin status with the order: they follow the product as it is now.',
                            (int) $report['live'],
                            'recordtoko'
                        ),
                        (int) $report['live']
                    )
                )
            );
        }
        ?>
        <form method="post" class="recordtoko-inline-form">
            <?php wp_nonce_field( 'recordtoko_vat_export_csv', 'recordtoko_vat_export_nonce' ); ?>
            <input type="hidden" name="recordtoko_vat_month" value="<?php echo esc_attr( $month ); ?>" />
            <?php submit_button( __( 'Export CSV', 'recordtoko' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
    }

    /**
     * The carryover saved for $month ('YYYY-MM'): only the result of the month
     * right before it counts. A value saved by an older version has no month
     * and is never applied by itself.
     *
     * @return array{amount:float,saved:float,from:string}
     */
    private static function saved_carryover( string $month ): array {
        $stored = get_option( 'recordtoko_margin_carryover', 0 );
        if ( ! is_array( $stored ) ) {
            return array(
                'amount' => 0.0,
                'saved'  => max( 0.0, (float) $stored ),
                'from'   => '',
            );
        }
        $from     = isset( $stored['from'] ) ? (string) $stored['from'] : '';
        $amount   = max( 0.0, (float) ( $stored['amount'] ?? 0 ) );
        $previous = gmdate( 'Y-m', (int) strtotime( $month . '-01 12:00:00 -1 month' ) );
        return array(
            'amount' => $previous === $from ? $amount : 0.0,
            'saved'  => $amount,
            'from'   => $from,
        );
    }

    /**
     * Says where the applied carryover came from, or why a saved one was not used.
     *
     * @param array{amount:float,saved:float,from:string} $saved
     */
    private static function render_carryover_note( array $saved, bool $typed ): void {
        if ( $typed || $saved['saved'] <= 0 ) {
            return;
        }
        if ( '' === $saved['from'] ) {
            $text = sprintf(
                /* translators: %s: carryover amount */
                __( 'A carryover of %s was saved by an earlier version, without its month. If it belongs to the month before this one, type it in under Carryover.', 'recordtoko' ),
                number_format_i18n( $saved['saved'], 2 )
            );
        } elseif ( $saved['amount'] > 0 ) {
            $text = sprintf(
                /* translators: %s: month the carryover was saved from, as YYYY-MM */
                __( 'Carryover saved from %s.', 'recordtoko' ),
                $saved['from']
            );
        } else {
            $text = sprintf(
                /* translators: 1: carryover amount, 2: month it was saved from, as YYYY-MM */
                __( 'A carryover of %1$s was saved from %2$s. It only counts for the month right after that: save the result of each month to carry it on.', 'recordtoko' ),
                number_format_i18n( $saved['saved'], 2 ),
                $saved['from']
            );
        }
        echo '<p class="description">' . esc_html( $text ) . '</p>';
    }

    /** A table row with the shipping charged on orders with margin sales, when there is any. */
    private static function render_shipping_row( float $shipping ): void {
        if ( $shipping <= 0 ) {
            return;
        }
        echo '<tr><th scope="row">' . esc_html__( 'Shipping charged on these orders (not in the margin)', 'recordtoko' ) . '</th><td>' . esc_html( number_format_i18n( $shipping, 2 ) ) . '</td></tr>';
    }

    /** What neither the margin report nor the turnover monitor can see. */
    private static function not_included_note(): string {
        return __( 'Not included: sales on Discogs and Fair-mode scans, because they are not WooCommerce orders. Add them yourself.', 'recordtoko' );
    }

    /* -------------------- Block 3: turnover monitor -------------------- */

    private static function render_turnover_monitor( array $settings ): void {
        $threshold = (float) $settings['kor_threshold'];
        $year      = gmdate( 'Y', (int) current_time( 'timestamp' ) );

        $selection = self::paid_orders( $year . '-01-01', $year . '-12-31', self::TURNOVER_CAP );
        $orders    = $selection['orders'];
        $truncated = $selection['truncated'];

        // What the customers paid, shipping and any VAT included, after refunds. Whether
        // VAT counts towards the threshold differs per country: the VAT part is shown apart.
        $turnover = 0.0;
        $vat      = 0.0;
        $foreign  = 0;
        foreach ( $orders as $order ) {
            if ( self::foreign_currency( $order ) ) {
                $foreign++;
                continue;
            }
            $turnover += (float) $order->get_total() - (float) $order->get_total_refunded();
            $vat      += (float) $order->get_total_tax() - (float) $order->get_total_tax_refunded();
        }
        $pct = min( 100.0, ( $turnover / $threshold ) * 100 );
        ?>
        <hr />
        <h2><?php esc_html_e( 'Turnover monitor', 'recordtoko' ); ?></h2>
        <p>
            <?php
            printf(
                /* translators: 1: turnover so far this calendar year, 2: configured small-business threshold */
                esc_html__( 'Turnover this year: %1$s of %2$s', 'recordtoko' ),
                esc_html( number_format_i18n( $turnover, 2 ) ),
                esc_html( number_format_i18n( $threshold, 2 ) )
            );
            ?>
        </p>
        <?php if ( $vat > 0 ) : ?>
            <p>
                <?php
                printf(
                    /* translators: %s: VAT charged on this year's orders */
                    esc_html__( 'Of which VAT charged: %s', 'recordtoko' ),
                    esc_html( number_format_i18n( $vat, 2 ) )
                );
                ?>
            </p>
        <?php endif; ?>
        <p class="description"><?php esc_html_e( 'Counted: webshop orders paid this year (processing or completed), including shipping and any VAT charged, after refunds. Check what your country counts towards the threshold.', 'recordtoko' ); ?></p>
        <p class="description"><?php echo esc_html( self::not_included_note() ); ?></p>
        <div style="background:#dcdcde;border:1px solid #c3c4c7;border-radius:3px;max-width:420px;height:20px;overflow:hidden;">
            <div style="height:100%;width:<?php echo esc_attr( number_format( $pct, 1, '.', '' ) ); ?>%;background:<?php echo esc_attr( $pct >= 90 ? '#d63638' : '#2271b1' ); ?>;"></div>
        </div>
        <?php if ( $truncated ) : ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %d: maximum number of orders the turnover monitor can count */
                    esc_html__( 'Only the first %d orders of this year were counted — the real turnover is higher.', 'recordtoko' ),
                    (int) self::TURNOVER_CAP
                );
                ?>
            </p>
        <?php endif; ?>
        <?php if ( $foreign > 0 ) : ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %d: number of orders in another currency than the shop's */
                    esc_html( _n( '%d order in another currency was not counted: the real turnover is higher.', '%d orders in another currency were not counted: the real turnover is higher.', $foreign, 'recordtoko' ) ),
                    (int) $foreign
                );
                ?>
            </p>
        <?php endif; ?>
        <?php if ( $pct >= 90 ) : ?>
            <div class="notice notice-error inline recordtoko-notice-prominent">
                <p><strong><?php esc_html_e( 'You are approaching the small-business threshold. Above it you must charge VAT — consult your accountant.', 'recordtoko' ); ?></strong></p>
            </div>
        <?php endif; ?>
        <?php
    }

    /* -------------------- Block 4: country reference ------------------- */

    private static function render_reference(): void {
        $reference = array(
            array(
                'country'   => __( 'Netherlands', 'recordtoko' ),
                'rate'      => '21%',
                'scheme'    => __( 'Margin scheme (margeregeling) — art. 28b–28i Wet OB 1968; globalisation method mandatory for gramophone records (art. 4c Uitv.besch. OB)', 'recordtoko' ),
                'mention'   => RecordToko_Vat::default_notice( 'NL' ),
                'threshold' => __( 'KOR: €20,000', 'recordtoko' ),
            ),
            array(
                'country'   => __( 'Belgium', 'recordtoko' ),
                'rate'      => '21%',
                'scheme'    => __( 'Margin scheme (margeregeling / régime de la marge) — art. 58 §4 W.btw + KB nr. 53', 'recordtoko' ),
                'mention'   => RecordToko_Vat::default_notice( 'BE' ),
                'threshold' => __( 'Small-business exemption: €25,000', 'recordtoko' ),
            ),
            array(
                'country'   => __( 'Germany', 'recordtoko' ),
                'rate'      => '19%',
                'scheme'    => __( 'Differenzbesteuerung — § 25a UStG', 'recordtoko' ),
                'mention'   => RecordToko_Vat::default_notice( 'DE' ),
                'threshold' => __( 'Kleinunternehmer (§ 19 UStG): €25,000 previous year / €100,000 current year', 'recordtoko' ),
            ),
            array(
                'country'   => __( 'France', 'recordtoko' ),
                'rate'      => '20%',
                'scheme'    => __( 'Régime de la marge — art. 297 A CGI', 'recordtoko' ),
                'mention'   => RecordToko_Vat::default_notice( 'FR' ),
                'threshold' => __( 'Franchise en base: €85,000', 'recordtoko' ),
            ),
            array(
                'country'   => __( 'United Kingdom', 'recordtoko' ),
                'rate'      => '20%',
                'scheme'    => __( 'Margin scheme — VAT Act 1994 s. 50A + VAT Notice 718 (16.67% of the margin, per item)', 'recordtoko' ),
                'mention'   => RecordToko_Vat::default_notice( 'UK' ),
                'threshold' => __( 'Registration threshold: £90,000', 'recordtoko' ),
            ),
        );
        ?>
        <hr />
        <h2><?php esc_html_e( 'Country reference', 'recordtoko' ); ?></h2>
        <div style="overflow-x:auto;">
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Country', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Standard rate', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Scheme and legal basis', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Mandatory invoice mention', 'recordtoko' ); ?></th>
                        <th><?php esc_html_e( 'Small-business threshold', 'recordtoko' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $reference as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( $row['country'] ); ?></td>
                            <td><?php echo esc_html( $row['rate'] ); ?></td>
                            <td><?php echo esc_html( $row['scheme'] ); ?></td>
                            <td><?php echo esc_html( $row['mention'] ); ?></td>
                            <td><?php echo esc_html( $row['threshold'] ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul class="ul-disc">
            <li><?php esc_html_e( 'Margin sales are excluded from the EU distance-selling/OSS rules — you charge your own country\'s margin VAT.', 'recordtoko' ); ?></li>
            <li><?php esc_html_e( 'Selling to UK consumers ≤ £135 requires UK VAT registration — many small EU shops exclude UK shipping.', 'recordtoko' ); ?></li>
            <li><?php esc_html_e( 'Exports outside the EU are zero-rated.', 'recordtoko' ); ?></li>
        </ul>
        <p class="description"><?php esc_html_e( 'This overview is general information, not tax advice. Rules change — verify with your tax office or accountant.', 'recordtoko' ); ?></p>
        <?php
    }
}
