<?php
/**
 * Front-end routes:
 *   /Q/<CODE>      customer redirect (the address printed in the QR sticker)
 *   /scanner/…     the app (shell, service worker, manifest; see RTFS_App);
 *                  the address can be changed on the settings page
 *   /beursscan/…   its first address, and any address used before: moved
 *                  to the current one (see AppPath)
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\AppPath;
use RecordToko\FairScan\Code;
use RecordToko\FairScan\ProductSummary;
use RecordToko\FairScan\RedirectResolver;

final class RTFS_Routes {
	const REWRITE_OPTION = 'rtfs_rewrite_version';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rules' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'handle' ), 1 );
		add_filter( 'rewrite_rules_array', array( __CLASS__, 'legacy_rules' ) );
	}

	/**
	 * Earlier app addresses redirect to the current one; added when the rules
	 * are built, and only for an address no page, post or product has taken
	 * since (that content wins).
	 *
	 * @param array<string, string> $rules
	 * @return array<string, string>
	 */
	public static function legacy_rules( $rules ): array {
		$top = array();
		foreach ( RTFS_App::legacy_slugs() as $old ) {
			if ( null !== get_page_by_path( $old, OBJECT, array( 'page', 'post', 'product' ) ) ) {
				continue;
			}
			$top[ '^' . $old . '/?$' ]   = 'index.php?rtfs_moved=1';
			$top[ '^' . $old . '/(.+)$' ] = 'index.php?rtfs_moved=1&rtfs_file=$matches[1]';
		}
		return $top + (array) $rules;
	}

	/**
	 * Module switched off after having been on: only /Q/<code> (printed
	 * stickers must keep working). RecordToko_Fair_Scan_Module::save()
	 * empties the stored rules on every switch, so they are rebuilt with
	 * exactly this rule on the next request. The rules are also flushed
	 * once per RecordToko version (maybe_flush_qr()), as the full module
	 * does: after RecordToko was deactivated and activated again, a request
	 * in between rebuilt them without /Q/.
	 */
	public static function init_qr_only(): void {
		add_action( 'init', array( __CLASS__, 'add_qr_rule' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_qr' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'handle_qr' ), 1 );
	}

	/**
	 * QR-only mode: flush once per RecordToko version. Deactivating RecordToko
	 * (and every switch of the module) deletes the marker, so the next request
	 * after it is active again stores the rules with /Q/.
	 */
	public static function maybe_flush_qr(): void {
		$marker = ( defined( 'RECORDTOKO_VERSION' ) ? RECORDTOKO_VERSION : '' ) . '|qr';
		if ( get_option( self::REWRITE_OPTION ) !== $marker ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, $marker, true );
		}
	}

	public static function add_qr_rule(): void {
		// The QR path is uppercase ("/Q/2K1") to keep the QR in alphanumeric
		// mode; WordPress matches rewrite rules case-sensitively, so accept both.
		add_rewrite_rule( '^[qQ]/([0-9A-Za-z]{1,10})/?$', 'index.php?rtfs_q=$matches[1]', 'top' );
	}

	public static function handle_qr( WP $wp ): void {
		if ( ! isset( $wp->query_vars['rtfs_q'] ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_product' ) ) { // WooCommerce switched off: no product to look up
			nocache_headers();
			wp_safe_redirect( home_url( '/' ), 302, 'RecordToko' );
			exit;
		}
		self::redirect( (string) $wp->query_vars['rtfs_q'] );
	}

	public static function add_rules(): void {
		self::add_qr_rule();
		$slug = RTFS_App::slug(); // [a-z0-9-] only (AppPath::clean)
		add_rewrite_rule( '^' . $slug . '/?$', 'index.php?rtfs_app=1', 'top' );
		add_rewrite_rule( '^' . $slug . '/(.+)$', 'index.php?rtfs_app=1&rtfs_file=$matches[1]', 'top' );
	}

	/**
	 * Rules are flushed once per plugin version and app address, also after
	 * an FTP/cPanel upload.
	 */
	public static function maybe_flush(): void {
		if ( get_option( self::REWRITE_OPTION ) !== self::marker() ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, self::marker(), true );
		}
	}

	private static function marker(): string {
		return RTFS_VERSION . '|' . RTFS_App::slug() . '|' . implode( ',', RTFS_App::legacy_slugs() );
	}

	public static function query_vars( array $vars ): array {
		$vars[] = 'rtfs_q';
		$vars[] = 'rtfs_app';
		$vars[] = 'rtfs_file';
		$vars[] = 'rtfs_moved';
		return $vars;
	}

	public static function handle( WP $wp ): void {
		if ( isset( $wp->query_vars['rtfs_q'] ) ) {
			self::redirect( (string) $wp->query_vars['rtfs_q'] );
		}
		if ( isset( $wp->query_vars['rtfs_moved'] ) && class_exists( 'RTFS_App' ) ) {
			RTFS_App::moved( isset( $wp->query_vars['rtfs_file'] ) ? (string) $wp->query_vars['rtfs_file'] : '' );
		}
		if ( isset( $wp->query_vars['rtfs_app'] ) && class_exists( 'RTFS_App' ) ) {
			RTFS_App::serve( isset( $wp->query_vars['rtfs_file'] ) ? (string) $wp->query_vars['rtfs_file'] : '' );
		}
	}

	/** 302 to the Discogs listing / release / shop page; never indexed. */
	private static function redirect( string $code ): void {
		$id      = Code::toProductId( $code );
		$product = null === $id ? null : RTFS_Products::get( $id );
		$target  = home_url( '/' );
		if ( $product ) {
			// Not published: the shop home, never the Discogs page (hidden products stay hidden).
			$published = RedirectResolver::isPublic( (string) $product->get_status(), (string) $product->get_catalog_visibility(), '' !== (string) $product->get_post_password() );
			$permalink = $published ? (string) get_permalink( $product->get_id() ) : $target;
			// A listing made from the shop that is still a Draft on Discogs is not
			// visible to buyers: send the customer to the release page until it is published.
			$draft     = 'draft' === (string) $product->get_meta( '_recordtoko_listing_status' );
			$target    = RedirectResolver::target(
				$product->managing_stock() ? (int) $product->get_stock_quantity() : null,
				$draft ? '' : (string) $product->get_meta( '_recordtoko_listing_id' ),
				ProductSummary::releaseId( (string) $product->get_meta( '_recordtoko_release_id' ), (string) $product->get_description() ),
				$permalink,
				$published
			);
		}
		$target = (string) apply_filters( 'rtfs_redirect_target', $target, $product );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		wp_redirect( $target, 302, 'RecordToko' ); // phpcs:ignore WordPress.Security.SafeRedirect -- external Discogs target by design.
		exit;
	}

	public static function activate(): void {
		self::add_rules();
		flush_rewrite_rules( false );
		update_option( self::REWRITE_OPTION, self::marker(), true );
	}

	public static function deactivate(): void {
		delete_option( self::REWRITE_OPTION );
		// Our rules are still registered during this request; drop them from
		// the stored set by flushing on the next request instead.
		update_option( 'rewrite_rules', '' );
	}
}
