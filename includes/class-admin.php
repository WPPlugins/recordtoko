<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Admin UI: settings screen + import wizard (mandatory dry-run) under
 * WooCommerce → Discogs Sync.
 *
 * Nonces + current_user_can( 'manage_woocommerce' ) guard every state
 * change (settings save, CSV upload, export request/download, confirm
 * import, AJAX progress poll).
 */
class RecordToko_Admin {

    const MENU_SLUG           = 'recordtoko-sync';
    const CAP                 = 'manage_woocommerce';
    const OPT_PENDING         = 'recordtoko_pending_import';
    const OPT_TOTAL           = 'recordtoko_import_total';
    const OPT_STARTED         = 'recordtoko_import_started';
    const OPT_BATCHES_EXPECTED = 'recordtoko_import_batches_expected';
    const OPT_BATCHES_DONE    = 'recordtoko_import_batches_done';
    /** Records the running import created so far (0.7.6): a reconcile follows when it is done. */
    const OPT_CREATED         = 'recordtoko_import_created';
    const BATCH_SIZE          = 25;
    const PREVIEW_ENRICH_LIMIT = 20;

    /** @var string admin_menu hook suffix, used to scope asset loading */
    private static $hook_suffix = '';

    public static function init(): void {
        $self = new self();
        add_action( 'admin_notices', array( $self, 'maybe_woocommerce_missing_notice' ) );
        add_action( 'admin_menu', array( $self, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $self, 'enqueue_assets' ) );
        add_action( 'wp_ajax_recordtoko_import_progress', array( $self, 'ajax_progress' ) );
        // Registered unconditionally: Action Scheduler's async worker requests
        // load the whole plugin stack, not just wp-admin, so this must not be
        // gated behind is_admin().
        add_action( 'recordtoko_import_batch', array( $self, 'handle_batch' ) );
    }

    public function maybe_woocommerce_missing_notice(): void {
        if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html__( 'RecordToko requires WooCommerce to be installed and active. The Discogs Sync screen is unavailable until WooCommerce is activated.', 'recordtoko' )
        );
    }

    public function register_menu(): void {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        self::$hook_suffix = add_submenu_page(
            'woocommerce',
            __( 'Discogs Sync', 'recordtoko' ),
            __( 'Discogs Sync', 'recordtoko' ),
            self::CAP,
            self::MENU_SLUG,
            array( $this, 'render_page' )
        );
    }

    public function enqueue_assets( string $hook ): void {
        if ( $hook !== self::$hook_suffix ) {
            return;
        }
        wp_enqueue_style( 'recordtoko-admin', plugins_url( 'assets/admin.css', RECORDTOKO_PLUGIN_FILE ), array(), RECORDTOKO_VERSION );
        wp_enqueue_script( 'recordtoko-admin', plugins_url( 'assets/admin.js', RECORDTOKO_PLUGIN_FILE ), array(), RECORDTOKO_VERSION, true );
        wp_localize_script(
            'recordtoko-admin',
            'recordtokoProgress',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'total'   => (int) get_option( self::OPT_TOTAL, 0 ),
                'since'   => (int) get_option( self::OPT_STARTED, 0 ),
                'nonce'   => wp_create_nonce( 'recordtoko_import_progress' ),
                /* translators: 1: rows processed so far, 2: total rows */
                'textTpl' => __( '%1$d of %2$d rows processed', 'recordtoko' ),
                'stoppedMsg' => __( 'Progress updates stopped — refresh the page to continue watching.', 'recordtoko' ),
                'doneHeading' => __( 'Import finished', 'recordtoko' ),
                /* translators: %d: rows processed */
                'doneTpl'     => __( '%d rows processed. Check a few products in your shop.', 'recordtoko' ),
            )
        );
        RecordToko_Format_Backfill::enqueue(); // the Import tab's "Fill the format" button (0.7.7)
    }

    /* ------------------------------------------------------------------ */
    /* Page render                                                        */
    /* ------------------------------------------------------------------ */

    public function render_page(): void {
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'recordtoko' ) );
        }

        $valid = array( 'settings', 'import', 'listings', 'orders', 'sync', 'vat' );
        $tab   = 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch, no state change.
        if ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], $valid, true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $tab = sanitize_key( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }
        switch ( $tab ) {
            case 'import':
                $notices = $this->maybe_handle_import_actions();
                break;
            case 'listings':
                $notices = RecordToko_Listings_Tab::handle_actions();
                break;
            case 'orders':
                $notices = RecordToko_Orders_Tab::handle_actions();
                break;
            case 'sync':
                $notices = RecordToko_Sync_Tab::handle_actions();
                break;
            case 'vat':
                $notices = RecordToko_Vat_Tab::handle_actions();
                break;
            default:
                $notices = $this->maybe_handle_settings_save();
        }

        echo '<div class="wrap recordtoko-wrap">';
        echo '<h1>' . esc_html__( 'Discogs Sync', 'recordtoko' ) . '</h1>';
        $this->render_tabs( $tab );

        if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
            echo '<div class="notice notice-warning"><p>' .
                esc_html__( 'No Discogs token is configured. The plugin works without one, but at a reduced rate limit (25 instead of 60 requests per minute). Add a token under Settings.', 'recordtoko' ) .
                '</p></div>';
        }

        // After the tab's own handling, so a token saved just now counts (the site-wide
        // notices are printed before this page and skip the RecordToko screen).
        RecordToko_Notices::render_account_notice( true );
        RecordToko_Notices::render_token_notice( true );

        foreach ( $notices as $notice ) {
            $class = 'notice notice-' . ( in_array( $notice['type'], array( 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'success' );
            if ( ! empty( $notice['prominent'] ) ) {
                $class .= ' recordtoko-notice-prominent';
            }
            printf( '<div class="%s"><p>%s</p></div>', esc_attr( $class ), esc_html( $notice['message'] ) );
        }

        switch ( $tab ) {
            case 'import':
                $this->render_import_tab();
                break;
            case 'listings':
                RecordToko_Listings_Tab::render();
                break;
            case 'orders':
                RecordToko_Orders_Tab::render();
                break;
            case 'sync':
                RecordToko_Sync_Tab::render();
                break;
            case 'vat':
                RecordToko_Vat_Tab::render();
                break;
            default:
                $this->render_settings_tab();
        }
        echo '</div>';
    }

    private function render_tabs( string $active ): void {
        $tabs = array(
            'settings' => __( 'Settings', 'recordtoko' ),
            'import'   => __( 'Import', 'recordtoko' ),
            'listings' => __( 'List on Discogs', 'recordtoko' ),
            'orders'   => __( 'Orders', 'recordtoko' ),
            'sync'     => __( 'Sync', 'recordtoko' ),
            'vat'      => __( 'VAT', 'recordtoko' ),
        );
        echo '<h2 class="nav-tab-wrapper">';
        foreach ( $tabs as $slug => $label ) {
            $url = add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => $slug ), admin_url( 'admin.php' ) );
            printf(
                '<a href="%s" class="nav-tab %s">%s</a>',
                esc_url( $url ),
                $slug === $active ? 'nav-tab-active' : '',
                esc_html( $label )
            );
        }
        echo '</h2>';
    }

    /* ------------------------------------------------------------------ */
    /* Settings tab                                                       */
    /* ------------------------------------------------------------------ */

    private function get_price_rule(): array {
        return wp_parse_args(
            (array) get_option( 'recordtoko_price_rule', array() ),
            array(
                'type'         => 'percent',
                'amount'       => 0,
                'floor'        => null,
                'rounding'     => 'none',
                'exempt_below' => null,
            )
        );
    }

    /**
     * Handles the settings form POST. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string}>
     */
    private function maybe_handle_settings_save(): array {
        $notices = array();
        if ( ! isset( $_POST['recordtoko_settings_nonce'] ) ) {
            return $notices;
        }
        check_admin_referer( 'recordtoko_save_settings', 'recordtoko_settings_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        // The saved token is never sent back to the browser: an empty field keeps it,
        // the remove box clears it. A new token is first checked with Discogs (one
        // identity call): one Discogs refuses is not saved, and the username it
        // belongs to is shown and kept (a different token may be another account).
        $token = sanitize_text_field( wp_unslash( $_POST['recordtoko_token'] ?? '' ) );
        $old   = (string) get_option( 'recordtoko_token', '' );
        if ( recordtoko_token_in_config() ) {
            $token = $old; // set in wp-config.php: the field is not shown and nothing is stored
        } elseif ( isset( $_POST['recordtoko_token_remove'] ) ) {
            $token = '';
        } elseif ( '' === $token ) {
            $token = $old;
        } elseif ( ! preg_match( '/^[A-Za-z0-9]{20,64}$/', $token ) ) {
            // Not a Discogs token (letters and digits only) — perhaps a password a browser
            // filled in. Never send that to Discogs: keep the saved token.
            $notices[] = array(
                'type'    => 'error',
                'message' => __( 'That does not look like a Discogs personal access token (letters and digits only), so the saved token was kept.', 'recordtoko' ),
            );
            $token = $old;
        }
        $username = '';
        if ( $token !== $old && '' !== $token ) {
            $check = RecordToko_Sync_Scheduler::check_token( $token );
            if ( 'refused' === $check['result'] ) {
                $notices[] = array(
                    'type'    => 'error',
                    /* translators: %d: HTTP status code Discogs answered with, e.g. 401 */
                    'message' => sprintf( __( 'Discogs does not accept this token (HTTP %d), so the saved token was kept. Copy the token again from discogs.com/settings/developers.', 'recordtoko' ), $check['status'] ),
                );
                $token = $old;
            } elseif ( 'ok' === $check['result'] ) {
                $username  = $check['username'];
                $notices[] = array(
                    'type'    => 'success',
                    /* translators: %s: Discogs username */
                    'message' => sprintf( __( 'Discogs accepted the token: it belongs to Discogs user %s.', 'recordtoko' ), $username ),
                );
            } else {
                $notices[] = array(
                    'type'    => 'warning',
                    /* translators: %s: what went wrong, as Discogs or the connection reported it */
                    'message' => sprintf( __( 'The token was saved, but Discogs could not be reached to check it (%s). RecordToko checks it again with the next sync.', 'recordtoko' ), $check['error'] ),
                );
            }
        }
        if ( $token !== $old ) {
            update_option( 'recordtoko_token', $token, false ); // not autoloaded: only read when needed
            RecordToko_Sync_Scheduler::token_saved( $token, $username );
        }

        update_option( 'recordtoko_listen_tab', isset( $_POST['recordtoko_listen_tab'] ) ? '1' : '0' );
        $scan_was_on = RecordToko_Fair_Scan_Module::enabled();
        RecordToko_Fair_Scan_Module::save( isset( $_POST['recordtoko_fair_scan'] ) );
        if ( ! $scan_was_on && RecordToko_Fair_Scan_Module::enabled() ) {
            $notices[] = RecordToko_Fair_Scan_Module::switched_on_notice(); // no menu page while the separate plugin runs
        }

        $type = isset( $_POST['recordtoko_price_type'] ) ? sanitize_key( wp_unslash( $_POST['recordtoko_price_type'] ) ) : 'percent';
        $type = in_array( $type, array( 'percent', 'fixed' ), true ) ? $type : 'percent';

        $amount = isset( $_POST['recordtoko_price_amount'] ) ? (float) $_POST['recordtoko_price_amount'] : 0.0;

        $floor_raw = isset( $_POST['recordtoko_price_floor'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_price_floor'] ) ) : '';
        $floor     = '' === $floor_raw ? null : (float) $floor_raw;

        $rounding = isset( $_POST['recordtoko_price_rounding'] ) ? sanitize_key( wp_unslash( $_POST['recordtoko_price_rounding'] ) ) : 'none';
        $rounding = in_array( $rounding, array( 'none', 'psychological', 'up_99', 'down_99' ), true ) ? $rounding : 'none';

        $exempt_below_raw = isset( $_POST['recordtoko_price_exempt_below'] ) ? sanitize_text_field( wp_unslash( $_POST['recordtoko_price_exempt_below'] ) ) : '';
        $exempt_below     = '' === $exempt_below_raw ? null : (float) $exempt_below_raw;

        update_option(
            'recordtoko_price_rule',
            array(
                'type'         => $type,
                'amount'       => $amount,
                'floor'        => $floor,
                'rounding'     => $rounding,
                'exempt_below' => $exempt_below,
            )
        );

        $notices[] = array(
            'type'    => 'success',
            'message' => __( 'Settings saved.', 'recordtoko' ),
        );
        return $notices;
    }

    private function render_settings_tab(): void {
        $token    = (string) get_option( 'recordtoko_token', '' );
        $rule     = $this->get_price_rule();
        $username = '' === $token ? '' : RecordToko_Sync_Scheduler::token_username();
        ?>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_save_settings', 'recordtoko_settings_nonce' ); ?>
            <h2><?php esc_html_e( 'Discogs personal access token', 'recordtoko' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="recordtoko_token"><?php esc_html_e( 'Access token', 'recordtoko' ); ?></label></th>
                    <td>
                        <?php if ( recordtoko_token_in_config() ) : ?>
                            <p><strong><?php echo esc_html( sprintf( /* translators: %s: last four characters of the token */ __( 'Set in wp-config.php (ends in %s). Change or remove it there.', 'recordtoko' ), substr( $token, -4 ) ) ); ?></strong></p>
                        <?php else : ?>
                        <input type="password" id="recordtoko_token" name="recordtoko_token" class="regular-text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other" value=""
                            placeholder="<?php echo esc_attr( '' === $token ? '' : sprintf( /* translators: %s: last four characters of the saved token */ __( 'Saved (ends in %s) — leave empty to keep it', 'recordtoko' ), substr( $token, -4 ) ) ); ?>" />
                        <?php if ( '' !== $token ) : ?>
                            <p><label for="recordtoko_token_remove"><input type="checkbox" id="recordtoko_token_remove" name="recordtoko_token_remove" value="1" /> <?php esc_html_e( 'Remove the saved token', 'recordtoko' ); ?></label></p>
                        <?php endif; ?>
                        <p class="description"><?php esc_html_e( 'Keep this token secret, like a password: it can change your Discogs listings. It is stored in your WordPress database. Safer: put it in wp-config.php instead (see Installation, "Keeping your token safe").', 'recordtoko' ); ?></p>
                        <?php endif; ?>
                        <?php if ( '' !== $username ) : ?>
                            <p><?php echo esc_html( sprintf( /* translators: %s: Discogs username the token belongs to */ __( 'Discogs account: %s', 'recordtoko' ), $username ) ); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <div class="recordtoko-help-box">
                <p><strong><?php esc_html_e( 'How to get your token', 'recordtoko' ); ?></strong></p>
                <ol>
                    <li><?php esc_html_e( 'Go to discogs.com/settings/developers.', 'recordtoko' ); ?></li>
                    <li><?php esc_html_e( 'Click "Generate new token".', 'recordtoko' ); ?></li>
                    <li><?php esc_html_e( 'Copy the token and paste it into the field above.', 'recordtoko' ); ?></li>
                </ol>
            </div>

            <h2><?php esc_html_e( 'Product page', 'recordtoko' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Listen tab', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_listen_tab">
                            <input type="checkbox" id="recordtoko_listen_tab" name="recordtoko_listen_tab" value="1" <?php checked( '1', (string) get_option( 'recordtoko_listen_tab', '1' ) ); ?> />
                            <?php esc_html_e( 'Show a "Listen" tab with YouTube previews from the Discogs release on product pages', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Videos load only after the visitor clicks a thumbnail (privacy-friendly). Untick to hide the tab everywhere.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Selling at a fair or in a shop', 'recordtoko' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Fair/Shop Scan', 'recordtoko' ); ?></th>
                    <td>
                        <label for="recordtoko_fair_scan">
                            <input type="checkbox" id="recordtoko_fair_scan" name="recordtoko_fair_scan" value="1" <?php checked( RecordToko_Fair_Scan_Module::enabled() ); ?> />
                            <?php esc_html_e( 'Sell records by scanning a QR sticker with your phone', 'recordtoko' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Print small QR stickers for your sleeves. At a fair or in your shop, scan the sticker and tap Sold: the shop stock goes down and RecordToko takes the Discogs listing offline, just like a shop sale. A customer who scans the same sticker sees the record on Discogs. Once switched on, the app and its settings are under WooCommerce → Fair/Shop Scan. Switching it off again keeps the stickers you printed working for customers.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Price rule', 'recordtoko' ); ?></h2>
            <?php RecordToko_Notices::render_tax_entry_notice(); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="recordtoko_price_type"><?php esc_html_e( 'Adjustment type', 'recordtoko' ); ?></label></th>
                    <td>
                        <select id="recordtoko_price_type" name="recordtoko_price_type">
                            <option value="percent" <?php selected( $rule['type'], 'percent' ); ?>><?php esc_html_e( 'Percent', 'recordtoko' ); ?></option>
                            <option value="fixed" <?php selected( $rule['type'], 'fixed' ); ?>><?php esc_html_e( 'Fixed amount', 'recordtoko' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_price_amount"><?php esc_html_e( 'Amount', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="number" step="0.01" id="recordtoko_price_amount" name="recordtoko_price_amount" value="<?php echo esc_attr( (string) $rule['amount'] ); ?>" />
                        <p class="description"><?php esc_html_e( 'May be negative. Percent adjusts the Discogs price by this percentage; fixed adds/subtracts this amount.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_price_floor"><?php esc_html_e( 'Floor price', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="number" step="0.01" id="recordtoko_price_floor" name="recordtoko_price_floor" value="<?php echo esc_attr( null === $rule['floor'] ? '' : (string) $rule['floor'] ); ?>" />
                        <p class="description"><?php esc_html_e( 'Optional. Leave empty for no minimum price.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_price_exempt_below"><?php esc_html_e( 'Exempt below', 'recordtoko' ); ?></label></th>
                    <td>
                        <input type="number" step="0.01" id="recordtoko_price_exempt_below" name="recordtoko_price_exempt_below" value="<?php echo esc_attr( null === $rule['exempt_below'] ? '' : (string) $rule['exempt_below'] ); ?>" />
                        <p class="description"><?php esc_html_e( 'Optional. Records whose Discogs price is lower than this amount get no discount and no rounding — the price stays exactly as listed on Discogs. Leave empty to exempt nothing.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recordtoko_price_rounding"><?php esc_html_e( 'Rounding', 'recordtoko' ); ?></label></th>
                    <td>
                        <select id="recordtoko_price_rounding" name="recordtoko_price_rounding">
                            <option value="none" <?php selected( $rule['rounding'], 'none' ); ?>><?php esc_html_e( 'None', 'recordtoko' ); ?></option>
                            <option value="psychological" <?php selected( $rule['rounding'], 'psychological' ); ?>><?php esc_html_e( 'Psychological (x.95, always rounds down)', 'recordtoko' ); ?></option>
                            <option value="up_99" <?php selected( $rule['rounding'], 'up_99' ); ?>><?php esc_html_e( 'Round up to x.99', 'recordtoko' ); ?></option>
                            <option value="down_99" <?php selected( $rule['rounding'], 'down_99' ); ?>><?php esc_html_e( 'Round down to x.99', 'recordtoko' ); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e( 'Psychological rounds down to x.95 and never raises a price. Round up to x.99 rounds up to the next x.99, which can raise the price slightly above the plain discount. Round down to x.99 does the opposite: it rounds down to the nearest x.99 at or below the computed price, so the real discount is always at least as large as the plain percentage.', 'recordtoko' ); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Save settings', 'recordtoko' ) ); ?>
        </form>
        <?php
    }

    /* ------------------------------------------------------------------ */
    /* Import tab                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Handles all Import-tab form submissions. Returns an array of notices.
     *
     * @return array<int,array{type:string,message:string,prominent?:bool}>
     */
    private function maybe_handle_import_actions(): array {
        $notices = array();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- isset() checks below only route to the matching handler; each handler verifies its own nonce via check_admin_referer() before processing anything.
        if ( isset( $_POST['recordtoko_upload_nonce'] ) ) {
            $notices = array_merge( $notices, $this->handle_csv_upload() );
        }
        if ( isset( $_POST['recordtoko_fetch_nonce'] ) ) {
            $notices = array_merge( $notices, $this->handle_fetch_export() );
        }
        if ( isset( $_POST['recordtoko_download_nonce'] ) ) {
            $notices = array_merge( $notices, $this->handle_download_export() );
        }
        if ( isset( $_POST['recordtoko_confirm_nonce'] ) ) {
            $notices = array_merge( $notices, $this->handle_confirm_import() );
        }
        if ( isset( $_POST['recordtoko_reset_nonce'] ) ) {
            $notices = array_merge( $notices, $this->handle_reset_import() );
        }
        if ( isset( $_POST['recordtoko_format_nonce'] ) ) {
            $notices = array_merge( $notices, RecordToko_Format_Backfill::handle_post() ); // "Fill the format" without JavaScript (0.7.7)
        }

        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return $notices;
    }

    private function handle_csv_upload(): array {
        check_admin_referer( 'recordtoko_upload_csv', 'recordtoko_upload_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        if ( empty( $_FILES['recordtoko_csv_file'] ) || ! isset( $_FILES['recordtoko_csv_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['recordtoko_csv_file']['error'] ) {
            return array( array( 'type' => 'error', 'message' => __( 'Please choose a CSV file to upload.', 'recordtoko' ) ) );
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name/size/name are validated below (is_uploaded_file, extension whitelist, size cap); content is parsed as CSV data, never executed or stored.
        $file = $_FILES['recordtoko_csv_file'];
        $ext  = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
        if ( 'csv' !== $ext ) {
            return array( array( 'type' => 'error', 'message' => __( 'Only .csv files are accepted.', 'recordtoko' ) ) );
        }
        if ( (int) $file['size'] > 10 * 1024 * 1024 ) {
            return array( array( 'type' => 'error', 'message' => __( 'The file is larger than the 10 MB limit.', 'recordtoko' ) ) );
        }
        if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'The uploaded file could not be read. Please try uploading it again.', 'recordtoko' ) ) );
        }

        $csv_text = (string) file_get_contents( $file['tmp_name'] );
        try {
            $rows = ( new \RecordToko\InventoryCsvParser() )->parse( $csv_text );
        } catch ( \RecordToko\CsvFormatException $e ) {
            return array( array( 'type' => 'error', 'message' => $e->getMessage() ) );
        } catch ( \Throwable $e ) {
            return array( array( 'type' => 'error', 'message' => __( 'The CSV could not be processed. Check that it is an unmodified Discogs inventory export.', 'recordtoko' ) ) );
        }

        if ( empty( $rows ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'The CSV contained no data rows (only a header). Nothing to import.', 'recordtoko' ) ) );
        }
        if ( ! $this->store_pending_rows( $rows ) ) {
            return array( $this->rows_not_saved_notice( count( $rows ) ) );
        }
        /* translators: %d: number of rows parsed from the uploaded CSV */
        return array( array( 'type' => 'success', 'message' => sprintf( __( 'Uploaded and parsed %d rows. Review the dry-run preview below.', 'recordtoko' ), count( $rows ) ) ) );
    }

    private function handle_fetch_export(): array {
        check_admin_referer( 'recordtoko_fetch_export', 'recordtoko_fetch_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        try {
            recordtoko_container()['client']->requestInventoryExport();
            return array( array( 'type' => 'success', 'message' => __( 'Export requested from Discogs. Preparing it can take a few minutes — click "Download prepared export" below once it is ready.', 'recordtoko' ) ) );
        } catch ( \RecordToko\RateLimitedException $e ) {
            return array( array( 'type' => 'error', 'prominent' => true, 'message' => $e->getMessage() ) );
        } catch ( \RuntimeException $e ) {
            return array( array( 'type' => 'error', 'message' => $e->getMessage() ) );
        }
    }

    private function handle_download_export(): array {
        check_admin_referer( 'recordtoko_download_export', 'recordtoko_download_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        try {
            $csv_text = recordtoko_container()['client']->downloadLatestInventoryExport();
        } catch ( \RecordToko\RateLimitedException $e ) {
            return array( array( 'type' => 'error', 'prominent' => true, 'message' => $e->getMessage() ) );
        } catch ( \RuntimeException $e ) {
            return array( array( 'type' => 'error', 'message' => $e->getMessage() ) );
        }

        try {
            $rows = ( new \RecordToko\InventoryCsvParser() )->parse( $csv_text );
        } catch ( \RecordToko\CsvFormatException $e ) {
            return array( array( 'type' => 'error', 'message' => $e->getMessage() ) );
        } catch ( \Throwable $e ) {
            return array( array( 'type' => 'error', 'message' => __( 'The CSV could not be processed. Check that it is an unmodified Discogs inventory export.', 'recordtoko' ) ) );
        }

        if ( empty( $rows ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'The export contained no data rows. Nothing to import.', 'recordtoko' ) ) );
        }
        if ( ! $this->store_pending_rows( $rows ) ) {
            return array( $this->rows_not_saved_notice( count( $rows ) ) );
        }
        /* translators: %d: number of rows parsed from the downloaded export */
        return array( array( 'type' => 'success', 'message' => sprintf( __( 'Downloaded and parsed %d rows. Review the dry-run preview below.', 'recordtoko' ), count( $rows ) ) ) );
    }

    /**
     * Keeps the parsed rows until the import runs (0.7.6, gap2.5-12): one
     * option, so a very large export can be refused by the database
     * (max_allowed_packet). The old rows go first, so a refused write never
     * leaves an older upload looking like the new one; the write is checked.
     */
    private function store_pending_rows( array $rows ): bool {
        delete_option( self::OPT_PENDING );
        if ( ! update_option( self::OPT_PENDING, $rows, false ) ) {
            return false;
        }
        return count( (array) get_option( self::OPT_PENDING, array() ) ) === count( $rows );
    }

    /** @return array{type:string,message:string} */
    private function rows_not_saved_notice( int $count ): array {
        return array(
            'type'    => 'error',
            'message' => sprintf(
                /* translators: %d: number of rows read from the export */
                __( 'The %d rows were read but could not be saved in the database, probably because the export is too large for it. Nothing was imported. Split the export into smaller CSV files (keep the header line in each) and upload them one after the other.', 'recordtoko' ),
                $count
            ),
        );
    }

    private function handle_confirm_import(): array {
        check_admin_referer( 'recordtoko_confirm_import', 'recordtoko_confirm_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $running_total = (int) get_option( self::OPT_TOTAL, 0 );
        if ( $running_total > 0 ) {
            $started = (int) get_option( self::OPT_STARTED, 0 );
            if ( $started > 0 && ( time() - $started ) > HOUR_IN_SECONDS ) {
                $rows = (array) get_option( self::OPT_PENDING, array() );
                $this->restore_high_water_if_incomplete();
                $this->clear_import_state();
                update_option( self::OPT_PENDING, $rows, false );
                recordtoko_container()['logger']->log( 'import', 'error', __( 'Stale import state (older than 1 hour) was cleared automatically.', 'recordtoko' ) );
            } else {
                return array( array( 'type' => 'error', 'message' => __( 'An import is already running. Wait for it to finish before starting another one.', 'recordtoko' ) ) );
            }
        }

        $rows  = (array) get_option( self::OPT_PENDING, array() );
        $total = count( $rows );

        if ( 0 === $total ) {
            return array( array( 'type' => 'error', 'message' => __( 'There is nothing to import — upload a CSV or fetch an export first.', 'recordtoko' ) ) );
        }
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return array( array( 'type' => 'error', 'message' => __( 'Action Scheduler is unavailable (it ships with WooCommerce) — the import cannot be queued.', 'recordtoko' ) ) );
        }

        $batches_expected = (int) ceil( $total / self::BATCH_SIZE );

        // Write the bookkeeping options *before* enqueueing so that even a
        // batch that starts executing immediately finds a consistent state.
        update_option( self::OPT_TOTAL, $total, false );
        update_option( self::OPT_STARTED, time(), false );
        update_option( self::OPT_BATCHES_EXPECTED, $batches_expected, false );
        update_option( self::OPT_BATCHES_DONE, 0, false );

        // Everything in this export counts as covered from now on: the
        // automatic import of new listings only looks at listings above it.
        // The mark as it was is kept, so a reset before the batches ran can
        // hand those listings back to the automatic import.
        update_option( RecordToko_Auto_Import::HIGH_WATER_BEFORE, RecordToko_Auto_Import::high_water(), false );
        $highest = 0;
        foreach ( $rows as $row ) {
            $highest = max( $highest, (int) ( $row['listing_id'] ?? 0 ) );
        }
        RecordToko_Auto_Import::raise_high_water( $highest );

        for ( $offset = 0; $offset < $total; $offset += self::BATCH_SIZE ) {
            as_enqueue_async_action( 'recordtoko_import_batch', array( 'offset' => $offset ), 'recordtoko' );
        }

        /* translators: 1: number of batches queued, 2: number of rows */
        return array( array( 'type' => 'success', 'message' => sprintf( __( 'Import queued: %1$d batch(es) for %2$d rows. See progress below.', 'recordtoko' ), $batches_expected, $total ) ) );
    }

    private function handle_reset_import(): array {
        check_admin_referer( 'recordtoko_reset_import', 'recordtoko_reset_nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }

        $this->restore_high_water_if_incomplete();
        $this->clear_import_state();
        return array( array( 'type' => 'success', 'message' => __( 'Import state cleared. You can start a new import.', 'recordtoko' ) ) );
    }

    /**
     * An import that is reset (or cleared as stale) before all its batches
     * ran: put the high-water mark back where it was, so the listings it
     * never reached stay candidates for the automatic import.
     *
     * 0.7.6 (import-15): not below the records the import did create. A
     * first import that died half way went back to 0, and a stored 0 is
     * never derived again, so the automatic import never added a new
     * listing. The mark is now derived from the shop again and kept at
     * least where it was; rows the import never reached that sit below the
     * new mark (and above the old one) go on the retry list instead.
     */
    private function restore_high_water_if_incomplete(): void {
        $before = get_option( RecordToko_Auto_Import::HIGH_WATER_BEFORE, false );
        if ( false === $before || (int) get_option( self::OPT_BATCHES_DONE, 0 ) >= (int) get_option( self::OPT_BATCHES_EXPECTED, 0 ) ) {
            return;
        }
        $before = (int) $before;
        delete_option( RecordToko_Auto_Import::HIGH_WATER );
        $derived = RecordToko_Auto_Import::high_water(); // from the RTK-… SKUs the import created
        RecordToko_Auto_Import::raise_high_water( $before );
        $mark = max( $before, $derived );
        if ( $mark <= $before ) {
            return; // nothing created above the old mark: the rows it never reached are above the mark
        }
        $below = array();
        foreach ( (array) get_option( self::OPT_PENDING, array() ) as $row ) {
            $id = (int) ( $row['listing_id'] ?? 0 );
            if ( $id > $before && $id <= $mark ) {
                $below[] = $id;
            }
        }
        foreach ( array_chunk( $below, 1000 ) as $ids ) {
            RecordToko_Auto_Import::add_retries( array_diff( $ids, RecordToko_Auto_Import::known_listing_ids( $ids ) ) );
        }
    }

    /**
     * Clear all import state options (called after import completes or is reset).
     */
    private function clear_import_state(): void {
        delete_option( self::OPT_PENDING );
        delete_option( self::OPT_TOTAL );
        delete_option( self::OPT_BATCHES_EXPECTED );
        delete_option( self::OPT_BATCHES_DONE );
        delete_option( self::OPT_STARTED );
        delete_option( self::OPT_CREATED );
        delete_option( RecordToko_Auto_Import::HIGH_WATER_BEFORE );
    }

    /**
     * Action Scheduler job handler for one batch of rows. Registered
     * unconditionally in init() so it also fires on Action Scheduler's own
     * async worker requests, not only inside wp-admin.
     *
     * Completion is tracked by a batches-done counter compared against the
     * batches-expected count computed at confirm time, NOT by offset
     * arithmetic — Action Scheduler batches can run concurrently or out of
     * order, and deleting recordtoko_pending_import as soon as the numerically-last
     * offset happens to finish first would silently drop rows still needed
     * by other in-flight batches. The counter increment is a plain
     * read-then-write and is not perfectly atomic under true concurrency,
     * but ImportRunner is SKU-idempotent, so any resulting skew only biases
     * toward LATE cleanup (an extra poll cycle before the pending option is
     * removed), never early/silent row loss.
     *
     * @param int $offset
     */
    public function handle_batch( $offset ): void {
        $offset = (int) $offset;
        $rows   = (array) get_option( self::OPT_PENDING, array() );

        if ( empty( $rows ) ) {
            // Fail loudly rather than silently no-op: this should not happen
            // under the counter-based cleanup below, so if it does, someone
            // (or something) deleted recordtoko_pending_import prematurely.
            $message = sprintf(
                /* translators: %d: batch offset that could not find its pending rows */
                __( 'batch %d: no pending rows found — possible premature cleanup', 'recordtoko' ),
                $offset
            );
            recordtoko_container()['logger']->log( 'batch-' . $offset, 'error', $message );
            return;
        }

        $slice = array_slice( $rows, $offset, self::BATCH_SIZE );
        if ( ! empty( $slice ) ) {
            // The slice sits below the raised high-water mark: it goes on the retry list first,
            // so rows a dying batch never reaches stay candidates for the automatic import,
            // and comes off again for every row that did get processed without an error.
            $ids = array_map( static function ( $row ) { return (int) ( $row['listing_id'] ?? 0 ); }, $slice );
            RecordToko_Auto_Import::add_retries( $ids );
            $result = recordtoko_container()['runner']->run( $slice, false );
            $failed = array_map( static function ( $sku ) { return (int) substr( (string) $sku, 4 ); }, array_keys( $result['errors'] ) );
            RecordToko_Auto_Import::remove_retries( array_diff( $ids, $failed ) );
            if ( (int) ( $result['create'] ?? 0 ) > 0 ) {
                update_option( self::OPT_CREATED, (int) get_option( self::OPT_CREATED, 0 ) + (int) $result['create'], false );
            }
        }

        $batches_done = ( (int) get_option( self::OPT_BATCHES_DONE, 0 ) ) + 1;
        update_option( self::OPT_BATCHES_DONE, $batches_done, false );

        $batches_expected = (int) get_option( self::OPT_BATCHES_EXPECTED, 0 );
        if ( $batches_expected > 0 && $batches_done >= $batches_expected ) {
            $created = (int) get_option( self::OPT_CREATED, 0 );
            $this->clear_import_state();
            if ( $created > 0 ) {
                // The export may be older than the latest Discogs sales: a full reconcile reads
                // Discogs live and takes a record that sold since out of the shop (0.7.6).
                $queued = RecordToko_Sync_Scheduler::reconcile_after_import( $created );
                recordtoko_container()['logger']->log( '-', 'import', sprintf(
                    'import finished: %d records created — %s',
                    $created,
                    $queued
                        ? 'a full reconcile is queued to check them against Discogs now, in case the export is older than the latest sales'
                        : 'sync from Discogs is off, so nothing checks them against Discogs: if the export is older than the latest sales, records sold since stay for sale'
                ) );
            }
        }
    }

    private function render_import_tab(): void {
        $pending       = (array) get_option( self::OPT_PENDING, array() );
        $running_total = (int) get_option( self::OPT_TOTAL, 0 );

        $this->render_import_step1();

        if ( $running_total > 0 ) {
            $this->render_progress_section( $running_total );
        } elseif ( ! empty( $pending ) ) {
            $this->render_dry_run_preview( $pending );
            $this->render_confirm_form();
        }

        // The format of records imported before 0.7.7, the way an import gives it now.
        RecordToko_Format_Backfill::render_section();
    }

    private function render_import_step1(): void {
        ?>
        <h2><?php esc_html_e( 'Step 1: choose a source', 'recordtoko' ); ?></h2>

        <div class="recordtoko-source-box">
            <h3><?php esc_html_e( 'Upload a Discogs inventory-export CSV', 'recordtoko' ); ?></h3>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'recordtoko_upload_csv', 'recordtoko_upload_nonce' ); ?>
                <input type="file" name="recordtoko_csv_file" accept=".csv" required />
                <?php submit_button( __( 'Upload and preview', 'recordtoko' ), 'secondary', 'submit', false ); ?>
                <p class="description"><?php esc_html_e( 'Only .csv files up to 10 MB are accepted.', 'recordtoko' ); ?></p>
            </form>
        </div>

        <div class="recordtoko-source-box">
            <h3><?php esc_html_e( 'Fetch from Discogs', 'recordtoko' ); ?></h3>
            <div class="notice notice-warning inline">
                <p><?php esc_html_e( 'These buttons place an export request directly with Discogs. CSV upload (above) is the recommended way to sync your inventory — only use this if you specifically need a fresh Discogs-generated export.', 'recordtoko' ); ?></p>
            </div>
            <form method="post" class="recordtoko-inline-form">
                <?php wp_nonce_field( 'recordtoko_fetch_export', 'recordtoko_fetch_nonce' ); ?>
                <?php submit_button( __( 'Request export from Discogs', 'recordtoko' ), 'secondary', 'submit', false ); ?>
            </form>
            <form method="post" class="recordtoko-inline-form">
                <?php wp_nonce_field( 'recordtoko_download_export', 'recordtoko_download_nonce' ); ?>
                <?php submit_button( __( 'Download prepared export', 'recordtoko' ), 'secondary', 'submit', false ); ?>
            </form>
            <p class="description"><?php esc_html_e( 'Discogs prepares the export asynchronously. Request it first, wait a few minutes, then download it.', 'recordtoko' ); ?></p>
        </div>
        <?php
    }

    private function render_dry_run_preview( array $rows ): void {
        // Compute counts without API: for each row, generate SKU and check if it exists.
        // The same decisions as ImportRunner, without Discogs calls.
        $store  = recordtoko_container()['store'];
        $create = 0;
        $update = 0;
        $skip   = 0;
        $check  = 0;
        $seen   = array();
        foreach ( $rows as $row ) {
            $sku = 'RTK-' . $row['listing_id'];
            if ( isset( $seen[ $sku ] ) ) {
                // Duplicaat in het CSV: de echte run maakt hem één keer aan en werkt daarna bij.
                $update++;
                continue;
            }
            $seen[ $sku ] = true;
            $existing = $store->findBySku( $sku );
            if ( null === $existing ) {
                if ( 'Sold' === ( $row['status'] ?? '' ) ) {
                    $skip++;
                } elseif ( null !== $store->removedListing( (int) $row['listing_id'] ) ) {
                    $check++; // left the shop before: created only if Discogs, read live, shows it for sale
                } else {
                    $create++;
                }
            } elseif ( empty( $existing['owned'] ) || ( ! empty( $existing['listing_id'] ) && (int) $existing['listing_id'] !== (int) $row['listing_id'] ) ) {
                $skip++;
            } else {
                $update++;
            }
        }

        // Build the preview table by running the real dry-run on only the first PREVIEW_ENRICH_LIMIT rows.
        $preview_slice = array_slice( $rows, 0, self::PREVIEW_ENRICH_LIMIT );
        $result = recordtoko_container()['runner']->run( $preview_slice, true );
        $preview = array_slice( $result['preview'], 0, 200 );
        ?>
        <h2><?php esc_html_e( 'Step 2: preview (dry run)', 'recordtoko' ); ?></h2>
        <p>
            <?php
            printf(
                /* translators: 1: create count, 2: update count, 3: rows left alone, 4: rows checked on Discogs first */
                esc_html__( 'To create: %1$d — To update: %2$d — Left alone: %3$d — Checked on Discogs first (they left the shop before): %4$d', 'recordtoko' ),
                (int) $create,
                (int) $update,
                (int) $skip,
                (int) $check
            );
            ?>
        </p>
        <table class="widefat striped recordtoko-preview-table">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Action', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'SKU', 'recordtoko' ); ?></th>
                    <th><?php esc_html_e( 'Name', 'recordtoko' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $preview as $row ) : ?>
                <tr>
                    <td><?php echo esc_html( $row['action'] ); ?></td>
                    <td><?php echo esc_html( $row['sku'] ); ?></td>
                    <td><?php echo esc_html( $row['name'] ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ( count( $rows ) > self::PREVIEW_ENRICH_LIMIT ) : ?>
            <p class="description">
                <?php
                printf(
                    /* translators: 1: preview limit, 2: total number of rows */
                    esc_html__( 'Preview shows the first %1$d of %2$d rows; totals are based on a catalogue-free check. Full enrichment happens during the real import.', 'recordtoko' ),
                    (int) self::PREVIEW_ENRICH_LIMIT,
                    (int) count( $rows )
                );
                ?>
            </p>
        <?php endif; ?>
        <?php
    }

    private function render_confirm_form(): void {
        ?>
        <h2><?php esc_html_e( 'Step 3: confirm', 'recordtoko' ); ?></h2>
        <form method="post">
            <?php wp_nonce_field( 'recordtoko_confirm_import', 'recordtoko_confirm_nonce' ); ?>
            <?php submit_button( __( 'Run import for real', 'recordtoko' ), 'primary', 'submit', false ); ?>
        </form>
        <?php
    }

    private function render_progress_section( int $total ): void {
        ?>
        <h2 id="recordtoko-progress-heading"><?php esc_html_e( 'Import in progress', 'recordtoko' ); ?></h2>
        <div class="recordtoko-progress-bar" data-total="<?php echo (int) $total; ?>" data-since="<?php echo (int) get_option( self::OPT_STARTED, 0 ); ?>">
            <div id="recordtoko-progress-bar-inner" class="recordtoko-progress-bar-inner" style="width:0%;"></div>
        </div>
        <p>
            <span id="recordtoko-progress-text">
                <?php
                printf(
                    /* translators: %d: total number of rows queued for import */
                    esc_html__( '0 of %d rows processed', 'recordtoko' ),
                    (int) $total
                );
                ?>
            </span>
        </p>
        <ul id="recordtoko-log-tail" class="recordtoko-log-tail"></ul>
        <form method="post" class="recordtoko-reset-form">
            <?php wp_nonce_field( 'recordtoko_reset_import', 'recordtoko_reset_nonce' ); ?>
            <?php submit_button( __( 'Reset stuck import', 'recordtoko' ), 'delete', 'submit', false ); ?>
        </form>
        <?php
    }

    /* ------------------------------------------------------------------ */
    /* AJAX progress                                                      */
    /* ------------------------------------------------------------------ */

    public function ajax_progress(): void {
        check_ajax_referer( 'recordtoko_import_progress', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'recordtoko' ) ), 403 );
        }

        global $wpdb;
        $since = isset( $_POST['since'] ) ? (int) $_POST['since'] : 0;
        // recordtoko_log.time is written via current_time( 'mysql' ), i.e. site-local
        // time, not UTC — convert the client's UTC timestamp to site-local
        // before comparing, otherwise this drifts by the site's UTC offset.
        $since_mysql = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $since ) );
        $table       = $wpdb->prefix . 'recordtoko_log';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table built from $wpdb->prefix; live progress data must not be cached; values go through $wpdb->prepare().
        $count_since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE time >= %s", $since_mysql ) );
        $log_rows    = $wpdb->get_results( $wpdb->prepare( "SELECT time, sku, action, detail FROM {$table} ORDER BY id DESC LIMIT %d", 5 ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $total_pending = count( (array) get_option( self::OPT_PENDING, array() ) );

        wp_send_json_success(
            array(
                'total'       => $total_pending,
                'count_since' => $count_since,
                'log'         => is_array( $log_rows ) ? $log_rows : array(),
            )
        );
    }
}
