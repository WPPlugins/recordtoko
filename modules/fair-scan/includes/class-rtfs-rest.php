<?php
/**
 * REST API for the app (namespace rtfs/v1). Cookie + nonce auth; every route
 * requires the capability recordtoko_scan, which everyone with
 * manage_woocommerce (shop managers, administrators) has automatically.
 * Decision results (sell, already_offline, …) come back as 200 with a
 * "result" field; only "busy" is a 503 so the offline queue retries it later.
 * Sell and undo have a brake per user: above BRAKE_MAX requests a minute the
 * answer is a 429, on which the app's queue simply waits and sends later.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\Code;
use RecordToko\FairScan\QrUrl;
use RecordToko\FairScan\StickerPdf;

final class RTFS_Rest {
	const NS          = 'rtfs/v1';
	const MAX_STICKER = 200;
	/** Capability to use the app; see grant_cap(). */
	const CAP = 'recordtoko_scan';
	/** Sell + undo requests per user per minute before the brake answers 429. */
	const BRAKE_MAX = 120;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_ajax_rtfs_nonce', array( __CLASS__, 'ajax_nonce' ) );
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_cap' ), 10, 4 );
	}

	/**
	 * Shop managers and administrators may scan without any setup. Anyone
	 * else (a helper at the fair) needs recordtoko_scan on their role or user
	 * account, for example with a role editor plugin.
	 *
	 * @param array<string, bool> $allcaps
	 */
	public static function grant_cap( array $allcaps, $caps, $args, $user ): array {
		if ( ! empty( $allcaps['manage_woocommerce'] ) ) {
			$allcaps[ self::CAP ] = true;
		}
		return $allcaps;
	}

	public static function can(): bool {
		return current_user_can( self::CAP );
	}

	/**
	 * Shop managers work on every product. A helper who only has
	 * recordtoko_scan works on published products only, like search and the
	 * sticker list: no drafts, private or pending products.
	 */
	public static function may_use( ?WC_Product $product ): bool {
		return null !== $product && ( current_user_can( 'manage_woocommerce' ) || 'publish' === $product->get_status() );
	}

	/**
	 * Counts this request against the user's minute; true = over the limit.
	 * A brake against a runaway loop or a stolen session, not a lock: the
	 * count is a plain transient and may be off by one under races.
	 */
	public static function braked(): bool {
		$max = (int) apply_filters( 'rtfs_brake_per_minute', self::BRAKE_MAX );
		if ( $max <= 0 ) {
			return false;
		}
		$key   = 'rtfs_brake_' . get_current_user_id() . '_' . (int) floor( time() / 60 );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, 120 );
		return $count > $max;
	}

	private static function brake_response(): WP_REST_Response {
		$res = new WP_REST_Response(
			array(
				'code'    => 'rtfs_slow_down',
				'message' => __( 'Too many scans in a minute; the app sends the rest a little later.', 'recordtoko' ),
			),
			429
		);
		$res->header( 'Retry-After', (string) ( 60 - time() % 60 ) );
		return $res;
	}

	public static function routes(): void {
		$perm    = array( __CLASS__, 'can' );
		$scan_id = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[A-Za-z0-9-]{8,64}$',
		);
		register_rest_route(
			self::NS,
			'/product/(?P<code>[0-9A-Za-z]{1,10})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'product' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			self::NS,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search' ),
				'permission_callback' => $perm,
				'args'                => array(
					'q' => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 2,
						'maxLength' => 100,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/products',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'products' ),
				'permission_callback' => $perm,
				'args'                => array(
					'format'          => array(
						'type'    => 'string',
						'enum'    => array( 'LP', 'single', 'other', 'all' ),
						'default' => 'LP',
					),
					'missing_sticker' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'q'               => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 100,
					),
					'price_changed'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'count_changed'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'page'            => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'        => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 100,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/sell',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'sell' ),
				'permission_callback' => $perm,
				'args'                => array(
					'code'    => array(
						'type'    => 'string',
						'pattern' => '^[0-9A-Za-z]{1,10}$',
					),
					'id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'scan_id' => $scan_id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo' ),
				'permission_callback' => $perm,
				'args'                => array(
					'id'      => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'scan_id' => $scan_id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/stickers\.pdf',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stickers_pdf' ),
				'permission_callback' => $perm,
				'args'                => array(
					'ids' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9]+(,[0-9]+)*$',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/locale',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_locale' ),
				'permission_callback' => $perm,
				'args'                => array(
					'locale' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => RTFS_App::locales(),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/stickers/printed',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'stickers_printed' ),
				'permission_callback' => $perm,
				'args'                => array(
					'ids' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxItems' => self::MAX_STICKER,
					),
				),
			)
		);
	}

	/** The NL/EN button: the app language for this user only (site and admin stay as they are). */
	public static function set_locale( WP_REST_Request $req ) {
		update_user_meta( get_current_user_id(), RTFS_App::LOCALE_META, (string) $req['locale'] );
		return rest_ensure_response( array( 'locale' => (string) $req['locale'] ) );
	}

	public static function product( WP_REST_Request $req ) {
		$id      = \RecordToko\FairScan\Code::toProductId( (string) $req['code'] );
		$summary = null !== $id && self::may_use( RTFS_Products::get( $id ) ) ? rtfs_product_by_code( (string) $req['code'] ) : null;
		if ( null === $summary ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'recordtoko' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $summary );
	}

	public static function search( WP_REST_Request $req ) {
		return rest_ensure_response( rtfs_search( (string) $req['q'], 20 ) );
	}

	public static function products( WP_REST_Request $req ) {
		return rest_ensure_response(
			rtfs_list(
				array(
					'format'          => (string) $req['format'],
					'missing_sticker' => (bool) $req['missing_sticker'],
					'q'               => (string) $req['q'],
					'price_changed'   => (bool) $req['price_changed'],
					'count_changed'   => (bool) $req['count_changed'],
					'page'            => (int) $req['page'],
					'per_page'        => (int) $req['per_page'],
				)
			)
		);
	}

	public static function sell( WP_REST_Request $req ) {
		if ( self::braked() ) {
			return self::brake_response();
		}
		$id = (int) $req['id'];
		if ( $id <= 0 && '' !== (string) $req['code'] ) {
			$id = (int) Code::toProductId( (string) $req['code'] );
		}
		if ( $id <= 0 ) {
			return new WP_Error( 'rtfs_no_product', __( 'Give a product code or id.', 'recordtoko' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! self::may_use( RTFS_Products::get( $id ) ) ) {
			return self::respond(
				array(
					'result'  => 'not_found',
					'stock'   => null,
					'summary' => null,
				)
			);
		}
		return self::respond( rtfs_sell( $id, (string) $req['scan_id'] ) );
	}

	public static function undo( WP_REST_Request $req ) {
		if ( self::braked() ) {
			return self::brake_response();
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! self::may_use( RTFS_Products::get( (int) $req['id'] ) ) ) {
			return self::respond(
				array(
					'result'  => 'not_found',
					'stock'   => null,
					'hint'    => '',
					'message' => '',
					'summary' => null,
				)
			);
		}
		return self::respond( rtfs_undo( (int) $req['id'], (string) $req['scan_id'] ) );
	}

	/** Streams the PDF itself: the REST server would JSON-encode it otherwise. */
	public static function stickers_pdf( WP_REST_Request $req ) {
		$ids = array_slice( array_unique( array_map( 'intval', explode( ',', (string) $req['ids'] ) ) ), 0, self::MAX_STICKER );
		$out = self::sticker_rows( $ids );
		if ( array() === $out ) {
			return new WP_Error( 'not_found', __( 'None of these products exist.', 'recordtoko' ), array( 'status' => 404 ) );
		}
		$pdf = StickerPdf::render( $out );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="qr-stickers.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Robots-Tag: noindex' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- binary PDF.
		exit;
	}

	/**
	 * What each sticker in stickers.pdf carries, for the products the user
	 * may use: the QR address, "Artist – Title", the grading and the price of
	 * the setting "Price on sticker" ('' for none).
	 *
	 * @param int[] $ids
	 */
	public static function sticker_rows( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$product = RTFS_Products::get( $id );
			if ( ! self::may_use( $product ) ) {
				continue;
			}
			$s     = RTFS_Products::summary( $product );
			$price = RTFS_Products::sticker_price( $product );
			$out[] = array(
				'url'   => QrUrl::forProduct( home_url( '/' ), $id ),
				'title' => '' !== $s['artist'] ? $s['artist'] . ' – ' . $s['title'] : $s['title'],
				'grade' => $s['grade'],
				'price' => null === $price ? '' : $price['text'],
			);
		}
		return $out;
	}

	public static function stickers_printed( WP_REST_Request $req ) {
		$now  = current_time( 'mysql' );
		$done = array();
		foreach ( array_unique( array_map( 'intval', (array) $req['ids'] ) ) as $id ) {
			$product = RTFS_Products::get( $id );
			if ( self::may_use( $product ) ) {
				// Plain post meta: a product save would wake RecordToko for nothing.
				update_post_meta( $id, RTFS_Products::STICKER_META, $now );
				// The price the sticker carries, so the list can mark it once the price changes.
				RTFS_Products::remember_sticker_price( $product );
				$done[] = $id;
			}
		}
		return rest_ensure_response(
			array(
				'ids'     => $done,
				'printed' => $now,
			)
		);
	}

	/** Fresh REST nonce for an app that sat offline for hours (GET, logged-in only). */
	public static function ajax_nonce(): void {
		if ( ! self::can() ) {
			wp_send_json( array( 'code' => 'forbidden' ), 403 );
		}
		nocache_headers();
		wp_send_json( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
	}

	private static function respond( array $result ) {
		$status = 'busy' === $result['result'] ? 503 : 200;
		return new WP_REST_Response( $result, $status );
	}
}
