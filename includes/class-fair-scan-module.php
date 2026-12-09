<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Switches the Fair/Shop Scan module (modules/fair-scan/) on and off.
 *
 * The module sells a record by scanning the QR sticker on its sleeve: the
 * shop stock goes down and RecordToko takes the Discogs side, exactly like a
 * shop sale. It was the separate plugin "RecordToko Fair Scan" before 0.7.0.
 * While that plugin is still active it keeps running and the module stays
 * out (both would serve the same routes): a notice says so. The module keeps
 * the plugin's routes, REST namespace, hooks, options and meta unchanged, so
 * switching from the plugin to the module needs no migration.
 *
 * Off by default. Switching it off drops the app's routes on the next
 * request; its settings and scan log stay until RecordToko is uninstalled.
 * The customer address /Q/<code> on stickers already printed keeps working
 * once the module has been on: those stickers are on sleeves out there.
 */
class RecordToko_Fair_Scan_Module {
    /** '1' = module on (Settings tab). */
    const OPTION = 'recordtoko_fair_scan';
    /** The separate plugin's main file, for the "still active" notice. */
    const STANDALONE = 'recordtoko-fairscan/recordtoko-fairscan.php';
    /** '1' once the module has been switched on: from then on /Q/ always works. */
    const USED = 'recordtoko_fair_scan_used';
    /** WP-cron event (daily, 0.7.6): scans older than 30 days leave the scan log. */
    const PRUNE_HOOK = 'rtfs_prune_scan_log';

    /** Set when the module was switched on but the separate plugin is active. */
    private static $blocked = false;

    /** Set when the separate plugin was running as this request started. */
    private static $standalone = false;

    public static function init(): void {
        // Before the module's own boot (plugins_loaded 20); after every plugin file is read,
        // so the separate plugin's constants exist when it is active.
        add_action( 'plugins_loaded', array( __CLASS__, 'load' ), 15 );
        add_action( 'admin_notices', array( __CLASS__, 'notice_standalone' ) );
        add_action( 'init', array( __CLASS__, 'schedule_prune' ) );
        add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune_scan_log' ) );
    }

    public static function enabled(): bool {
        return '1' === (string) get_option( self::OPTION, '0' );
    }

    /** The module's directory (assets, includes). */
    public static function dir(): string {
        return dirname( RECORDTOKO_PLUGIN_FILE ) . '/modules/fair-scan';
    }

    public static function load(): void {
        if ( defined( 'RTFS_VERSION' ) || class_exists( 'RTFS_App', false ) ) {
            self::$standalone = true;
            self::$blocked    = self::enabled(); // the separate plugin runs (and serves /Q/); never serve the same routes twice
            return;
        }
        if ( ! self::enabled() ) {
            if ( '1' === (string) get_option( self::USED, '0' ) ) {
                self::load_qr_only();
            }
            return;
        }
        define( 'RTFS_VERSION', RECORDTOKO_VERSION ); // asset URLs, service worker cache and route flush follow RecordToko's version
        define( 'RTFS_DIR', self::dir() );
        define( 'RTFS_PLUGIN_FILE', RECORDTOKO_PLUGIN_FILE );
        self::load_libraries();
        require_once self::dir() . '/includes/bootstrap.php';
    }

    /**
     * Module off after having been on: only the customer redirect /Q/<code>,
     * so printed stickers keep leading to the record. No app, no REST, no
     * settings page.
     */
    private static function load_qr_only(): void {
        require_once self::dir() . '/includes/class-rtfs-products.php';
        require_once self::dir() . '/includes/class-rtfs-routes.php';
        RTFS_Routes::init_qr_only();
    }

    /**
     * Plans the daily clean-up of the scan log once the module has been on.
     * It keeps running while the module is off again: the log names the
     * staff account behind each sale, and the privacy text says 30 days.
     * While the separate plugin runs, the log is that plugin's own.
     */
    public static function schedule_prune(): void {
        if ( self::$standalone ) {
            return;
        }
        if ( ! self::enabled() && '1' !== (string) get_option( self::USED, '0' ) ) {
            return;
        }
        if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
        }
    }

    /** The daily job: also runs with the module off (QR-only), so it loads the sales code itself. */
    public static function prune_scan_log(): void {
        if ( self::$standalone ) {
            return;
        }
        if ( ! class_exists( 'RTFS_Sales', false ) ) {
            require_once self::dir() . '/includes/class-rtfs-sales.php';
        }
        RTFS_Sales::prune_log();
    }

    /**
     * The QR (chillerlan/php-qrcode) and PDF (FPDF) libraries, as RecordToko's
     * own prefixed copies in modules/fair-scan/vendor-prefixed/ (bin/scope-libs.php): they
     * never clash with another plugin that ships the same library.
     */
    private static function load_libraries(): void {
        $autoload = self::dir() . '/vendor-prefixed/autoload.php';
        if ( is_readable( $autoload ) ) {
            require_once $autoload;
        }
    }

    public static function libraries_ready(): bool {
        return class_exists( '\\RecordToko\\Vendor\\chillerlan\\QRCode\\QRCode' ) && class_exists( 'RecordToko_Vendor_FPDF' );
    }

    /**
     * Saves the Settings tab checkbox. Switching off removes the module's
     * rewrite rules on the next request; switching on adds them on the next
     * page load (the module flushes once per version).
     */
    public static function save( bool $on ): void {
        $was = self::enabled();
        update_option( self::OPTION, $on ? '1' : '0', false );
        if ( $on ) {
            update_option( self::USED, '1', false );
        }
        if ( $was !== $on ) {
            self::forget_routes(); // rebuilt on the next request: the app's routes, or only /Q/
        }
    }

    /** Rebuilds the stored rewrite rules on the next request, without /Q/ and the app path. */
    public static function forget_routes(): void {
        delete_option( 'rtfs_rewrite_version' );
        update_option( 'rewrite_rules', '' );
    }

    /**
     * True when the separate plugin "RecordToko Fair Scan" was running as
     * this request started: the module then stays out, switched on or not.
     */
    public static function standalone_active(): bool {
        return self::$standalone;
    }

    /**
     * The notice after the Settings tab has switched the module on. While the
     * separate plugin runs, the module waits until that plugin is deactivated,
     * so there is no menu page yet. (save() sets USED in that case too: the
     * plugin's stickers carry the same /Q/ codes.)
     *
     * @return array{type:string,message:string}
     */
    public static function switched_on_notice(): array {
        if ( self::$standalone ) {
            return array(
                'type'    => 'warning',
                'message' => self::standalone_message(),
            );
        }
        return array(
            'type'    => 'success',
            'message' => __( 'Fair/Shop Scan is on. Its page, WooCommerce → Fair/Shop Scan, appears in the menu from the next page you open.', 'recordtoko' ),
        );
    }

    public static function notice_standalone(): void {
        if ( ! self::$blocked || ! current_user_can( 'activate_plugins' ) ) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html( self::standalone_message() ) . '</p></div>';
    }

    private static function standalone_message(): string {
        return __( 'Fair/Shop Scan is switched on in RecordToko, but the separate plugin "RecordToko Fair Scan" is still active, so that plugin keeps running. Deactivate it under Plugins to use the built-in Fair/Shop Scan; your stickers, settings and scan history carry over.', 'recordtoko' );
    }
}
