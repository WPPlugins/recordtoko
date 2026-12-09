<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Site-identity guard (0.7.6). A staging site or a local copy made from the
 * live database carries the same Discogs token, settings and listing links,
 * so a test order there would take the real listing offline (or delete it),
 * and a cancelled test order could put a record sold in the live shop back
 * on sale.
 *
 * The addresses of the live shop are kept in OPTION, without the scheme and
 * "www." (a move to https or to www is the same site): the one the token was
 * saved on, plus any address confirmed later. Each is kept as its md5
 * fingerprint, which is what is compared, with the address itself beside it
 * only for the notice: a staging copy is often made with a search-replace of
 * the bare domain over the whole database, which rewrites a stored address
 * along with WordPress' own and would make the copy pass for the live shop.
 * On any other address every Discogs write runs in practice mode —
 * recordtoko_container() builds the one DiscogsWriter with practice() — so
 * it is only logged, also for a push that was queued before the copy was
 * made. An admin notice says why, with
 * a button to confirm that this is the live shop (after a move to a new
 * address, or a shop reachable under a second name) and one to keep the
 * copy in practice mode for good. Reading from Discogs (order check,
 * reconcile) goes on as before: it only changes this site's own stock.
 *
 * The address is WordPress' own (the 'home' option), not home_url():
 * language plugins add /en/ and the like to that per page. Saving a token
 * starts the list again with this address; an install from before 0.7.6
 * takes its address at the first check once it has a token.
 */
class RecordToko_Site_Guard {

    const OPTION = 'recordtoko_site_address';
    const CAP    = 'manage_woocommerce';

    public static function init(): void {
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
        add_action( 'admin_post_recordtoko_site_confirm', array( __CLASS__, 'handle_confirm' ) );
        add_action( 'admin_post_recordtoko_site_practice', array( __CLASS__, 'handle_keep_practice' ) );
        add_action( 'add_option_recordtoko_token', array( __CLASS__, 'token_added' ), 10, 2 );
        add_action( 'update_option_recordtoko_token', array( __CLASS__, 'token_updated' ), 10, 2 );
    }

    /** This site's address: WordPress' stored home address without scheme, "www." and trailing slash, in lower case. */
    public static function address(): string {
        $url = strtolower( trim( (string) get_option( 'home', '' ) ) );
        $url = (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://#', '', $url );
        $url = (string) preg_replace( '#^www\.#', '', $url );
        return rtrim( $url, '/' );
    }

    /** How an address is stored: its fingerprint, and the address itself for the notice. */
    private static function entry( string $address ): array {
        return array( 'hash' => md5( $address ), 'label' => $address );
    }

    /**
     * The addresses of the live shop, the one the token was saved on first.
     * An address stored as plain text (by an earlier 0.7.6 build, or by hand)
     * is fingerprinted at the first read; an entry without a valid
     * fingerprint is dropped, so it never makes a site the live shop.
     *
     * @return array<int,array{hash:string,label:string}>
     */
    public static function entries(): array {
        $stored  = self::stored();
        $entries = array();
        foreach ( $stored as $item ) {
            if ( is_array( $item ) ) {
                $hash  = is_scalar( $item['hash'] ?? null ) ? strtolower( (string) $item['hash'] ) : '';
                $label = is_scalar( $item['label'] ?? null ) ? (string) $item['label'] : '';
                if ( preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
                    $entries[] = array( 'hash' => $hash, 'label' => $label );
                }
            } elseif ( is_scalar( $item ) && '' !== (string) $item ) {
                $entries[] = self::entry( (string) $item );
            }
        }
        // Stored back once fingerprinted; a list with nothing usable in it is left as it
        // is, so the site stays a copy until a token is saved or the address confirmed.
        if ( $entries !== $stored && array() !== $entries ) {
            update_option( self::OPTION, $entries, false );
        }
        return $entries;
    }

    /** What OPTION holds, without empty items. */
    private static function stored(): array {
        return array_values( array_filter( (array) get_option( self::OPTION, array() ) ) );
    }

    /** The fingerprints of the live shop's addresses. @return string[] */
    private static function hashes(): array {
        return array_column( self::entries(), 'hash' );
    }

    /**
     * The address the Discogs token was saved on; '' when none is recorded
     * yet, or when the stored address no longer matches its fingerprint
     * (rewritten by a search-replace): it is then not known.
     */
    public static function recorded(): string {
        $first = self::entries()[0] ?? null;
        return null !== $first && md5( $first['label'] ) === $first['hash'] ? $first['label'] : '';
    }

    /** The recorded address for a log line (English, as the log is). */
    private static function recorded_for_log(): string {
        $recorded = self::recorded();
        return '' !== $recorded ? $recorded : 'another address';
    }

    /** A token was saved here: this site's address is the live shop's, and only that one. */
    public static function record(): void {
        $here = self::address();
        if ( '' !== $here ) {
            update_option( self::OPTION, array( self::entry( $here ) ), false );
        }
    }

    /** "This is my live shop": this site's address joins the live shop's addresses. */
    public static function confirm(): void {
        $here    = self::address();
        $entries = self::entries();
        if ( '' !== $here && ! in_array( md5( $here ), array_column( $entries, 'hash' ), true ) ) {
            $entries[] = self::entry( $here );
            update_option( self::OPTION, $entries, false );
        }
    }

    /**
     * True when this site is not the one the Discogs token was saved on:
     * Discogs writes are then only logged. Without a recorded address the
     * first check with a token records this one (installs from before 0.7.6).
     */
    public static function is_copy(): bool {
        $here = self::address();
        if ( '' === $here ) {
            return false;
        }
        if ( array() === self::stored() ) {
            if ( '' !== (string) get_option( 'recordtoko_token', '' ) ) {
                self::record();
            }
            return false;
        }
        return ! in_array( md5( $here ), self::hashes(), true );
    }

    /** Practice mode for Discogs writes: the setting, or always on a copy. */
    public static function practice( array $settings ): bool {
        return '1' === (string) ( $settings['practice'] ?? '1' ) || self::is_copy();
    }

    /** The sync settings as they work on this site: Discogs practice mode on for a copy. */
    public static function effective( array $settings ): array {
        $settings['practice'] = self::practice( $settings ) ? '1' : '0';
        return $settings;
    }

    /** add_option_recordtoko_token: the first token saved on this site. */
    public static function token_added( $option, $value ): void {
        self::token_saved( $value );
    }

    /** update_option_recordtoko_token: a new token saved on this site (not its removal). */
    public static function token_updated( $old_value, $value ): void {
        self::token_saved( $value );
    }

    private static function token_saved( $value ): void {
        if ( '' !== trim( (string) $value ) ) {
            self::record();
        }
    }

    /**
     * Shown on every admin page, also RecordToko's own, while this site is a
     * copy and its own Discogs practice setting is off (with it on, nothing
     * would be sent from here anyway).
     */
    public static function render_notice(): void {
        if ( ! current_user_can( self::CAP ) ) {
            return;
        }
        $settings = RecordToko_Sync_Scheduler::sync_settings();
        if ( '1' === (string) $settings['practice'] || ! self::is_copy() ) {
            return;
        }
        $post_url = admin_url( 'admin-post.php' );
        $confirm  = __( 'Send changes to Discogs from this site from now on? Only do this on your live shop.', 'recordtoko' );
        ?>
        <div class="notice notice-error recordtoko-notice-prominent">
            <p><strong><?php esc_html_e( 'RecordToko: nothing is sent to Discogs from this site.', 'recordtoko' ); ?></strong></p>
            <p>
                <?php
                $recorded = self::recorded();
                echo esc_html(
                    '' !== $recorded
                        ? sprintf(
                            /* translators: 1: the address the Discogs token was saved on, 2: this site's address */
                            __( 'The Discogs token was saved on %1$s, but this site is %2$s. It looks like a copy of your shop, such as a staging site, so Discogs writes are in practice mode here: they are only logged. Has your live shop moved to this address? Then confirm it.', 'recordtoko' ),
                            $recorded,
                            self::address()
                        )
                        // The stored address was rewritten (a search-replace of the domain): it is not known.
                        : sprintf(
                            /* translators: %s: this site's address */
                            __( 'The Discogs token was saved on another address, but this site is %s. It looks like a copy of your shop, such as a staging site, so Discogs writes are in practice mode here: they are only logged. Has your live shop moved to this address? Then confirm it.', 'recordtoko' ),
                            self::address()
                        )
                );
                ?>
            </p>
            <div style="margin: 0 0 10px;">
                <form method="post" action="<?php echo esc_url( $post_url ); ?>" style="display: inline-block; margin: 0 8px 0 0;">
                    <input type="hidden" name="action" value="recordtoko_site_confirm" />
                    <?php wp_nonce_field( 'recordtoko_site_confirm' ); ?>
                    <button type="submit" class="button button-primary" onclick="return confirm('<?php echo esc_js( $confirm ); ?>');"><?php esc_html_e( 'This is my live shop now', 'recordtoko' ); ?></button>
                </form>
                <form method="post" action="<?php echo esc_url( $post_url ); ?>" style="display: inline-block;">
                    <input type="hidden" name="action" value="recordtoko_site_practice" />
                    <?php wp_nonce_field( 'recordtoko_site_practice' ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Keep practice mode on this copy', 'recordtoko' ); ?></button>
                </form>
            </div>
        </div>
        <?php
    }

    /** "This is my live shop now": Discogs writes are sent from this address too. */
    public static function handle_confirm(): void {
        check_admin_referer( 'recordtoko_site_confirm' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        self::confirm();
        ( new RecordToko_WP_Change_Logger() )->log( '-', 'site-address', sprintf(
            'confirmed as the live shop: Discogs writes are sent from %1$s too (the token was saved on %2$s)',
            self::address(),
            self::recorded_for_log()
        ) );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }

    /**
     * "Keep practice mode on this copy": switches this site's own Discogs
     * practice setting on, so the copy stays harmless even after a confirm
     * by mistake. The other settings are stored as they work now.
     */
    public static function handle_keep_practice(): void {
        check_admin_referer( 'recordtoko_site_practice' );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'recordtoko' ) );
        }
        $settings             = RecordToko_Sync_Scheduler::sync_settings();
        $settings['practice'] = '1';
        update_option( 'recordtoko_sync_settings', $settings, false );
        ( new RecordToko_WP_Change_Logger() )->log( '-', 'site-address', sprintf(
            'kept as a copy of %1$s: Discogs writes are only logged on %2$s',
            self::recorded_for_log(),
            self::address()
        ) );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }
}
