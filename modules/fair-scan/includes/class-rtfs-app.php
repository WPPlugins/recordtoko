<?php
/**
 * Serves the app under /scanner/ (until 0.1.7: /beursscan/, which now moves here):
 *   /scanner/                the app shell (login + recordtoko_scan, see RTFS_Rest)
 *   /scanner/sw.js           service worker (scope /scanner/)
 *   /scanner/manifest.json   web app manifest
 *   /scanner/v<ver>/<file>   versioned static assets (JS modules, CSS, jsQR, icons)
 *
 * Assets go through this route instead of the plugin URL so the version sits
 * in the path: the JS modules import each other relatively and stay in step.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RTFS_App {
	const SLUG        = \RecordToko\FairScan\AppPath::SLUG; // the default address; see slug()
	const SLUG_OPTION = 'rtfs_app_slug';          // the address chosen on the settings page
	const OLD_SLUGS   = 'rtfs_app_slug_previous'; // addresses used before, still redirected
	const LOCALE_META = 'rtfs_locale'; // user meta: the app language chosen with the NL/EN button
	const HOME_OPTION = 'rtfs_home_history'; // the shop addresses stickers were printed under (0.7.6)
	const DOMAIN      = 'recordtoko'; // the app's texts are part of RecordToko's translations

	/** Published file => [path inside the plugin, content type]. */
	private static function files(): array {
		return array(
			'app.js'           => array( 'assets/js/app.js', 'text/javascript' ),
			'queue.js'         => array( 'assets/js/queue.js', 'text/javascript' ),
			'net.js'           => array( 'assets/js/net.js', 'text/javascript' ),
			'scan-parse.js'    => array( 'assets/js/scan-parse.js', 'text/javascript' ),
			'product-info.js'  => array( 'assets/js/product-info.js', 'text/javascript' ),
			'sticker-queue.js' => array( 'assets/js/sticker-queue.js', 'text/javascript' ),
			'sticker-layout.js' => array( 'assets/js/sticker-layout.js', 'text/javascript' ),
			'fetch-now.js'     => array( 'assets/js/fetch-now.js', 'text/javascript' ),
			'availability.js'  => array( 'assets/js/availability.js', 'text/javascript' ),
			'idb-store.js'     => array( 'assets/js/idb-store.js', 'text/javascript' ),
			'scanner.js'       => array( 'assets/js/scanner.js', 'text/javascript' ),
			'jsQR.js'          => array( 'assets/vendor/jsQR.js', 'text/javascript' ),
			'app.css'          => array( 'assets/css/app.css', 'text/css' ),
			'icon-180.png'     => array( 'assets/icons/icon-180.png', 'image/png' ),
			'icon-192.png'     => array( 'assets/icons/icon-192.png', 'image/png' ),
			'icon-512.png'     => array( 'assets/icons/icon-512.png', 'image/png' ),
		);
	}

	/** Will a scan reach Discogs, and does RecordToko delete instead of Draft? */
	public static function recordtoko_state(): array {
		$active   = defined( 'RECORDTOKO_VERSION' ) && class_exists( 'RecordToko_Sync_Scheduler' );
		$settings = $active ? RecordToko_Sync_Scheduler::sync_settings() : array();
		if ( $active && class_exists( 'RecordToko_Site_Guard' ) ) {
			$settings = RecordToko_Site_Guard::effective( $settings ); // a copy of the shop writes nothing to Discogs (0.7.6)
		}
		return \RecordToko\FairScan\RecordTokoState::from(
			$active,
			$settings,
			'' !== (string) get_option( 'recordtoko_token', '' ),
			function_exists( 'as_enqueue_async_action' )
		);
	}

	/**
	 * Where translations of RecordToko can live, the one that wins first:
	 * wp-content/languages/recordtoko/ (your own files; updates never touch
	 * them), wp-content/languages/plugins/ (language packs from
	 * translate.wordpress.org), the plugin's own languages/ (development).
	 */
	private static function translation_dirs(): array {
		return array( WP_LANG_DIR . '/recordtoko', WP_LANG_DIR . '/plugins', dirname( RECORDTOKO_PLUGIN_FILE ) . '/languages' );
	}

	/** English plus every language RecordToko has a translation for. */
	public static function locales(): array {
		$files = array();
		foreach ( self::translation_dirs() as $dir ) {
			foreach ( array( '.mo', '.l10n.php' ) as $ext ) {
				$found = glob( $dir . '/' . self::DOMAIN . '-*' . $ext );
				$files = array_merge( $files, false === $found ? array() : $found );
			}
		}
		return \RecordToko\FairScan\AppLocale::available( $files );
	}

	/** The user's NL/EN choice, else the site language (or English). */
	public static function app_locale(): string {
		$saved = (string) get_user_meta( get_current_user_id(), self::LOCALE_META, true );
		return \RecordToko\FairScan\AppLocale::pick( $saved, determine_locale(), self::locales() );
	}

	/** Render the app in $locale, whatever the site or admin language is. */
	private static function use_locale( string $locale ): void {
		if ( $locale !== determine_locale() ) {
			switch_to_locale( $locale );
		}
		unload_textdomain( self::DOMAIN );
		// Every file found is loaded; for a text found in several, the first one wins.
		// load_textdomain() takes the .l10n.php next to a .mo path by itself (WP 6.5+).
		foreach ( self::translation_dirs() as $dir ) {
			$mo = $dir . '/' . self::DOMAIN . '-' . $locale . '.mo';
			if ( is_readable( $mo ) || is_readable( substr( $mo, 0, -3 ) . '.l10n.php' ) ) {
				load_textdomain( self::DOMAIN, $mo, $locale );
			}
		}
	}

	/** The app's address on this shop (default "scanner"). */
	public static function slug(): string {
		$slug = \RecordToko\FairScan\AppPath::clean( (string) get_option( self::SLUG_OPTION, self::SLUG ) );
		return null === $slug ? self::SLUG : $slug;
	}

	/**
	 * Every address of this shop that QR stickers carry, as the app compares
	 * them (QrUrl::base()): the current one, the ones stickers were printed
	 * under before (remember_home()), and any the filter rtfs_home_addresses
	 * adds, for stickers printed before 0.7.6 under an earlier address.
	 *
	 * @return string[]
	 */
	public static function home_addresses(): array {
		$homes = \RecordToko\FairScan\QrUrl::remember( (array) get_option( self::HOME_OPTION, array() ), home_url( '/' ) );
		$out   = array();
		foreach ( (array) apply_filters( 'rtfs_home_addresses', $homes ) as $home ) {
			$base = is_string( $home ) ? \RecordToko\FairScan\QrUrl::base( $home ) : '';
			if ( '' !== $base ) {
				$out[] = $base;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Remembers the shop's current address: stickers printed now carry it,
	 * and the app keeps taking them as its own after the shop moves to
	 * another domain or drops "www.". Written only when it is new.
	 */
	public static function remember_home(): void {
		$known = (array) get_option( self::HOME_OPTION, array() );
		$homes = \RecordToko\FairScan\QrUrl::remember( $known, home_url( '/' ) );
		if ( $homes !== $known ) {
			update_option( self::HOME_OPTION, $homes, false );
		}
	}

	/** Earlier addresses that redirect to the current one. */
	public static function legacy_slugs(): array {
		return \RecordToko\FairScan\AppPath::legacy( self::slug(), (array) get_option( self::OLD_SLUGS, array() ) );
	}

	/** The app's full URL. */
	public static function url(): string {
		return home_url( '/' . self::slug() . '/' );
	}

	public static function base_path(): string {
		return (string) wp_parse_url( self::url(), PHP_URL_PATH );
	}

	public static function asset_url( string $file ): string {
		return self::base_path() . 'v' . self::asset_version() . '/' . $file;
	}

	/**
	 * The version in the file URLs: the plugin version and a fingerprint of
	 * the files (AssetVersion), so a fix under the same version reaches
	 * phones that keep the old URLs for good (0.7.6).
	 */
	public static function asset_version(): string {
		static $version = null;
		if ( null === $version ) {
			$paths = array();
			foreach ( self::files() as $file ) {
				$paths[] = dirname( __DIR__ ) . '/' . $file[0];
			}
			$version = \RecordToko\FairScan\AssetVersion::of( RTFS_VERSION, $paths );
		}
		return $version;
	}

	/** Is this the URL version of the files as they are now (cached for good), not an older one? */
	public static function current_assets( string $version ): bool {
		return self::asset_version() === $version;
	}

	/**
	 * The app's stylesheet, config and scripts, printed through WordPress's
	 * own APIs: the shell is a page of its own without wp_head()/wp_footer().
	 * The URLs stay exactly the versioned asset URLs (no ?ver: the version is
	 * in the path), so they match the service worker's precache list and the
	 * JS modules keep importing each other relatively under the same version.
	 * Order as before: config, jsQR (classic, deferred: window.jsQR), app.js.
	 */
	public static function print_assets( array $config ): void {
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the version is in the path (v<version>/).
		wp_register_style( 'rtfs-app', self::asset_src( 'app.css' ), array(), null );
		wp_styles()->do_items( array( 'rtfs-app' ) );
		wp_print_inline_script_tag( 'window.RTFS = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ';' );
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the version is in the path (v<version>/).
		wp_register_script( 'rtfs-jsqr', self::asset_src( 'jsQR.js' ), array(), null, array( 'strategy' => 'defer' ) );
		wp_scripts()->do_items( array( 'rtfs-jsqr' ) );
		wp_register_script_module( 'rtfs-app', self::asset_src( 'app.js' ), array(), null );
		wp_enqueue_script_module( 'rtfs-app' );
		wp_script_modules()->print_enqueued_script_modules();
	}

	/**
	 * The same asset as a full URL on the home address. WordPress would put
	 * a path-only src behind site_url(), which differs from the home address
	 * when WordPress lives in a subfolder.
	 */
	public static function asset_src( string $file ): string {
		return home_url( '/' . self::slug() . '/v' . self::asset_version() . '/' . $file );
	}

	/** Every URL the service worker precaches. */
	public static function precache(): array {
		$urls = array();
		foreach ( array_keys( self::files() ) as $file ) {
			$urls[] = self::asset_url( $file );
		}
		$urls[] = self::base_path() . 'manifest.json';
		return $urls;
	}

	/** A request under an old address (/beursscan/…, or /scanner without the slash). */
	public static function moved( string $file ): void {
		$target = \RecordToko\FairScan\AppPath::moved( $file );
		if ( null === $target ) {
			self::retire_worker();
		}
		$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed to wp_safe_redirect.
		nocache_headers();
		wp_safe_redirect( self::base_path() . $target . ( '' !== $query ? '?' . $query : '' ), 301, 'RecordToko' );
		exit;
	}

	/** The old /beursscan/sw.js: a worker that unregisters itself (see assets/sw-retire.js). */
	private static function retire_worker(): void {
		header( 'Content-Type: text/javascript; charset=utf-8' );
		header( 'Cache-Control: no-cache, max-age=0' );
		readfile( RTFS_DIR . '/assets/sw-retire.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function serve( string $file ): void {
		$file = ltrim( $file, '/' );
		if ( '' === $file && self::without_slash() ) {
			self::moved( '' ); // "/scanner": the service worker only controls "/scanner/"
		}
		if ( '' === $file ) {
			self::shell();
		} elseif ( 'sw.js' === $file ) {
			self::service_worker();
		} elseif ( 'manifest.json' === $file ) {
			self::manifest();
		} elseif ( preg_match( '#^v([0-9A-Za-z.\-]+)/([A-Za-z0-9.\-]+)$#', $file, $m ) && isset( self::files()[ $m[2] ] ) ) {
			self::asset( $m[2], self::current_assets( $m[1] ) );
		}
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'Not found';
		exit;
	}

	/** WordPress strips the trailing slash before matching, so look at the request itself. */
	private static function without_slash(): bool {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return '' !== $path && '/' !== substr( $path, -1 );
	}

	private static function shell(): void {
		if ( ! is_user_logged_in() ) {
			nocache_headers();
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! RTFS_Rest::can() ) {
			wp_die( esc_html__( 'Only shop managers, and users who were given the right to scan, can use this app.', 'recordtoko' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: same-origin' );
		$locale = self::app_locale();
		self::use_locale( $locale );
		self::remember_home(); // stickers printed before 0.7.6 carry this address too
		$config = self::config( $locale );
		require RTFS_DIR . '/assets/app.html.php';
		exit;
	}

	private static function config( string $locale ): array {
		$locales = array();
		foreach ( self::locales() as $loc ) {
			$locales[] = array(
				'code'  => $loc,
				'label' => \RecordToko\FairScan\AppLocale::label( $loc ),
			);
		}
		return array(
			'version'    => RTFS_VERSION,
			'homeUrl'    => home_url( '/' ),
			'homeUrls'   => self::home_addresses(), // every address stickers were printed under (0.7.6)
			'appUrl'     => self::url(),
			'restRoot'   => esc_url_raw( rest_url() ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'loginUrl'   => wp_login_url( self::url() ),
			'swUrl'      => self::base_path() . 'sw.js',
			'scope'      => self::base_path(),
			'orderMode'  => RTFS_Sales::order_mode(),
			'recordToko' => defined( 'RECORDTOKO_VERSION' ),
			'rtk'        => self::recordtoko_state(),
			'canFetch'   => RTFS_Rest::can_fetch(), // the button "Fetch now" (0.7.7)
			'locale'     => $locale,
			'locales'    => $locales,
			'i18n'       => RTFS_Strings::all(),
		);
	}

	private static function service_worker(): void {
		$scope = self::base_path();
		header( 'Content-Type: text/javascript; charset=utf-8' );
		header( 'Cache-Control: no-cache, max-age=0' );
		header( 'Service-Worker-Allowed: ' . $scope );
		$vars = 'const RTFS_SW = ' . wp_json_encode( self::worker_vars(), JSON_UNESCAPED_SLASHES ) . ";\n";
		echo $vars; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON from our own values.
		readfile( RTFS_DIR . '/assets/sw.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * What the service worker gets: its cache is named after the files'
	 * version, so changed files make a new cache and the old one goes.
	 */
	public static function worker_vars(): array {
		$scope = self::base_path();
		return array(
			'cache'     => 'rtfs-' . self::asset_version(),
			'timeoutMs' => 3000,
			'marker'    => '<meta name="rtfs-app"',
			'scope'     => $scope,
			'shell'     => $scope,
			'precache'  => self::precache(),
		);
	}

	private static function manifest(): void {
		$scope = self::base_path();
		$icons = array();
		foreach ( array( 192, 512 ) as $px ) {
			$site    = get_site_icon_url( $px );
			$icons[] = array(
				'src'   => $site ? $site : self::asset_url( "icon-$px.png" ),
				'sizes' => "{$px}x{$px}",
				'type'  => \RecordToko\FairScan\Mime::imageType( $site ? $site : 'icon.png' ),
			);
		}
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: no-cache, max-age=0' );
		echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput
			array(
				'name'             => __( 'Scanner', 'recordtoko' ),
				'short_name'       => __( 'Scanner', 'recordtoko' ),
				'start_url'        => $scope,
				// Scope "/" keeps the WordPress login (same site, outside /scanner/)
				// inside the installed app instead of a separate browser view.
				'scope'            => '/',
				'display'          => 'standalone',
				'orientation'      => 'portrait',
				// Black like the camera screen the app opens on; the page's own
				// theme-color metas follow light/dark once it has loaded.
				'background_color' => '#000000',
				'theme_color'      => '#000000',
				'icons'            => $icons,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		exit;
	}

	private static function asset( string $name, bool $current ): void {
		list( $path, $type ) = self::files()[ $name ];
		$full                = RTFS_DIR . '/' . $path;
		if ( ! is_readable( $full ) ) {
			return;
		}
		header( 'Content-Type: ' . $type . ( 0 === strpos( $type, 'text/' ) ? '; charset=utf-8' : '' ) );
		header( 'Content-Length: ' . filesize( $full ) );
		header( 'X-Content-Type-Options: nosniff' );
		// Only the current version's URL may be cached for good; an old
		// version's URL now returns new content, so it must not stick.
		header( $current ? 'Cache-Control: public, max-age=31536000, immutable' : 'Cache-Control: no-cache, max-age=0' );
		readfile( $full ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
