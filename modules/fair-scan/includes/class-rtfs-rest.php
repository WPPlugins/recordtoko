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
use RecordToko\FairScan\StickerLayout;
use RecordToko\FairScan\StickerPdf;
use RecordToko\FairScan\StickerPrice;
use RecordToko\FairScan\StickerSvg;
use RecordToko\FairScan\StickerTitle;
use RecordToko\FairScan\StickerSince;

final class RTFS_Rest {
	const NS          = 'rtfs/v1';
	const MAX_STICKER = 200;
	/** Capability to use the app; see grant_cap(). */
	const CAP = 'recordtoko_scan';
	/** Sell + undo requests per user per minute before the brake answers 429. */
	const BRAKE_MAX = 120;
	/** Seconds after a scan in which the customer is still there to be asked (0.7.7). */
	const ASK_MAX = 30;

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
	 * sticker list: no drafts, private or pending products. A variation
	 * keeps the status 'publish' when its variable product is a draft or
	 * private, so that product must be published too (0.7.6).
	 */
	public static function may_use( ?WC_Product $product ): bool {
		if ( null === $product ) {
			return false;
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( 'publish' !== $product->get_status() ) {
			return false;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id > 0 ) {
			$parent = wc_get_product( $parent_id );
			return $parent instanceof WC_Product && 'publish' === $parent->get_status();
		}
		return true;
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
		// 0.7.7: is it still for sale on Discogs and in the webshop? Asked next to product/, so the card does not wait.
		register_rest_route(
			self::NS,
			'/check/(?P<code>[0-9A-Za-z]{1,10})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'check' ),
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
					'q'    => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 2,
						'maxLength' => 100,
					),
					// 0.8.1: given, the answer is { items, sold_hidden } (rtfs_search_split()); left out, the list as before.
					'sold' => array(
						'type' => 'boolean',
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
					// 0.7.6: only the "changed price" count, asked on its own (rtfs_list()).
					'count_only'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// "Print everything since 14:00" (0.7.6): ISO 8601, checked in products().
					'since'           => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 40,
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
					// "Load more" (0.7.7): the record the page before this one ended with (rtfs_list_page()).
					'after'           => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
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
					'id'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'scan_id'  => $scan_id,
					// 0.7.6: seconds since the phone scanned it (its own clock on both ends).
					'scan_age' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					// 0.7.7: do not book a last copy that just sold elsewhere, but ask (result conflict) …
					'ask'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// … and the answer: sell it to the customer here.
					'force'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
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
					'ids'     => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9]+(,[0-9]+)*$',
					),
					// 0.7.6: the list as given, order and repeats kept (see pdf_rows()).
					'repeats' => array(
						'type'    => 'boolean',
						'default' => false,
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
		$sticker_ids = array(
			'ids' => array(
				'type'     => 'array',
				'required' => true,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems' => self::MAX_STICKER,
			),
		);
		// After printing, and "Has a sticker" (0.7.6): the sticker is there.
		register_rest_route(
			self::NS,
			'/stickers/printed',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'stickers_printed' ),
				'permission_callback' => $perm,
				'args'                => $sticker_ids,
			)
		);
		// "No sticker after all" (0.7.6): marked as printed, but it never came out.
		register_rest_route(
			self::NS,
			'/stickers/unprinted',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'stickers_unprinted' ),
				'permission_callback' => $perm,
				'args'                => $sticker_ids,
			)
		);
		// "Fetch now" (0.7.7): new Discogs listings into the shop right now, and what came of it.
		register_rest_route(
			self::NS,
			'/fetch-now',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'fetch_now' ),
					'permission_callback' => array( __CLASS__, 'can_fetch' ),
					'args'                => array( 'press' => $scan_id ),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'fetch_state' ),
					'permission_callback' => array( __CLASS__, 'can_fetch' ),
				),
			)
		);
		// What is on the sticker (0.8.2): one setting for the whole shop, so for shop managers only.
		register_rest_route(
			self::NS,
			'/sticker-layout',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'sticker_layout_get' ),
					'permission_callback' => array( __CLASS__, 'can_fetch' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'sticker_layout_save' ),
					'permission_callback' => array( __CLASS__, 'can_fetch' ),
					'args'                => array(
						'layout' => array(
							'type'     => 'object',
							'required' => true,
						),
						'price'  => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/sticker-preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'sticker_preview' ),
				'permission_callback' => array( __CLASS__, 'can_fetch' ),
				'args'                => array(
					'sample' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/** Importing is for shop managers: a helper who may only scan has no "Fetch now" (0.7.7). */
	public static function can_fetch(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/** "Fetch now" (0.7.7). Every outcome is a plain 200, busy too: it is an answer, not a reason to send again. */
	public static function fetch_now( WP_REST_Request $req ) {
		return rest_ensure_response( RecordToko_Fetch_Now::press( (string) $req['press'] ) );
	}

	public static function fetch_state() {
		return rest_ensure_response( RecordToko_Fetch_Now::status() );
	}

	/** The sticker setting (0.8.2): the switches, the price on it, and what that gives. */
	public static function sticker_layout_get() {
		return rest_ensure_response( self::layout_answer( RTFS_Products::sticker_layout(), RTFS_Products::price_mode() ) );
	}

	/** Saves the sticker setting for the whole shop, cleaned: what is not a choice is the default. */
	public static function sticker_layout_save( WP_REST_Request $req ) {
		$layout = StickerLayout::fromArray( $req['layout'] );
		update_option( RTFS_Products::LAYOUT_OPTION, $layout->toArray() );
		update_option( RTFS_Products::PRICE_OPTION, StickerPrice::mode( $req['price'] ) );
		return rest_ensure_response( self::layout_answer( $layout, RTFS_Products::price_mode() ) );
	}

	/**
	 * A sticker as the switches in the request would print it, as SVG: a
	 * record of the shop (sample-th of sample_ids(), round), or a built-in
	 * example in a shop without records. Saves nothing and never reads
	 * Discogs (no before_print()): every tap on a switch asks for one.
	 */
	public static function sticker_preview( WP_REST_Request $req ) {
		$layout = StickerLayout::fromArray( self::layout_params( $req ) );
		$mode   = StickerPrice::mode( $req['price'] ?? RTFS_Products::price_mode() );
		$ids    = RTFS_Products::sample_ids();
		$count  = max( 1, count( $ids ) );
		$index  = max( 0, (int) ( $req['sample'] ?? 0 ) ) % $count;
		$rows   = array() === $ids ? array() : self::sticker_rows( array( $ids[ $index ] ), $mode );
		$row    = array() === $rows ? self::example_row( $mode ) : $rows[0];
		return rest_ensure_response(
			array(
				'svg'       => StickerSvg::render( $row, $layout ),
				'length_mm' => $layout->lengthMm(),
				'per_roll'  => $layout->perRoll(),
				'sample'    => $index,
				'samples'   => $count,
			)
		);
	}

	/** The PDF's length for its header: "28.7". */
	public static function pdf_length( StickerLayout $layout ): string {
		return sprintf( '%.1F', $layout->lengthMm() );
	}

	private static function layout_answer( StickerLayout $layout, string $mode ): array {
		return array(
			'layout'    => $layout->toArray(),
			'price'     => $mode,
			'length_mm' => $layout->lengthMm(),
			'per_roll'  => $layout->perRoll(),
		);
	}

	/** The switches of a preview request, as far as it sends them. */
	private static function layout_params( WP_REST_Request $req ): array {
		$out = array();
		foreach ( array_keys( StickerLayout::defaults()->toArray() ) as $key ) {
			if ( isset( $req[ $key ] ) ) {
				$out[ $key ] = $req[ $key ];
			}
		}
		return $out;
	}

	/** The preview of a shop without records. */
	private static function example_row( string $mode ): array {
		return array(
			'url'      => QrUrl::forProduct( home_url( '/' ), 1 ),
			'title'    => 'Artist – Title',
			'label'    => 'Label',
			'catno'    => 'CAT 001',
			'format'   => '7"',
			'year'     => '1975',
			'grade'    => 'VG+ / Generic',
			'location' => 'A1',
			'price'    => RTFS_Products::example_price( $mode ),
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
		if ( class_exists( 'RTFS_Live', false ) ) {
			$product         = RTFS_Products::get( $id );
			$summary['live'] = RTFS_Live::of( $product, RTFS_Discogs::expected( $product ) ); // Discogs itself: check()
		}
		return rest_ensure_response( $summary );
	}

	/**
	 * The live check of one record (0.7.7), the look at Discogs included: see
	 * RTFS_Live. And what it costs after it: the shop may just have followed
	 * the price on Discogs, and the card should show what a sale is booked at;
	 * and its grade, which may have followed too (0.8.1).
	 */
	public static function check( WP_REST_Request $req ) {
		$product = RTFS_Products::get( (int) Code::toProductId( (string) $req['code'] ) );
		if ( ! self::may_use( $product ) ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'recordtoko' ), array( 'status' => 404 ) );
		}
		$live    = RTFS_Live::of( $product, RTFS_Discogs::check( $product, 'card' ) );
		$summary = (array) rtfs_product_by_code( (string) $req['code'] ); // read again, after the check
		return rest_ensure_response(
			array(
				'live'   => $live,
				'prices' => array_intersect_key( $summary, array_flip( array( 'shop_price', 'discogs_price' ) ) ),
				'grades' => array_intersect_key( $summary, array_flip( array( 'media_condition', 'sleeve_condition', 'grade' ) ) ), // 0.8.1
			)
		);
	}

	public static function search( WP_REST_Request $req ) {
		if ( null !== $req['sold'] ) {
			return rest_ensure_response( rtfs_search_split( (string) $req['q'], (bool) $req['sold'] ) );
		}
		return rest_ensure_response( rtfs_search( (string) $req['q'], 20 ) );
	}

	public static function products( WP_REST_Request $req ) {
		$since = trim( (string) $req['since'] );
		if ( '' !== $since && null === StickerSince::parse( $since ) ) {
			// Refused rather than ignored: the whole list instead would print far too much.
			return new WP_Error( 'rtfs_bad_since', __( 'Give a date and time.', 'recordtoko' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response(
			rtfs_list(
				array(
					'format'          => (string) $req['format'],
					'missing_sticker' => (bool) $req['missing_sticker'],
					'q'               => (string) $req['q'],
					'price_changed'   => (bool) $req['price_changed'],
					'count_changed'   => (bool) $req['count_changed'],
					'count_only'      => (bool) $req['count_only'],
					'since'           => $since,
					'page'            => (int) $req['page'],
					'per_page'        => (int) $req['per_page'],
					'after'           => (int) $req['after'],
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
					'result'   => 'not_found',
					'stock'    => null,
					'summary'  => null,
					'conflict' => null,
					'live'     => null,
				)
			);
		}
		// When it was scanned, on the shop's clock: a scan that waited on a phone
		// without a connection is booked in the mode of that moment (0.7.6).
		// An age beyond a month is not believed: then now, as before. A helper
		// (no manage_woocommerce) is believed for a few days only, enough for a
		// weekend fair without reception, so the age cannot move a sale far back
		// into another mode or into a month already filed.
		$age     = isset( $req['scan_age'] ) ? (int) $req['scan_age'] : -1;
		$max_age = 30 * DAY_IN_SECONDS;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			/**
			 * How old a helper's scan may be to be booked at the moment it was
			 * scanned (0.7.6); an older one is booked as now. At most 30 days.
			 *
			 * @param int $seconds Default 3 days.
			 */
			$max_age = min( $max_age, max( 0, (int) apply_filters( 'rtfs_helper_scan_age_max', 3 * DAY_IN_SECONDS ) ) );
		}
		$scanned_at = $age >= 0 && $age <= $max_age ? time() - $age : null;
		$result     = rtfs_sell(
			$id,
			(string) $req['scan_id'],
			$scanned_at,
			array(
				'discogs' => self::discogs_for_sale( $id, (string) $req['scan_id'], ! empty( $req['force'] ) ),
				'ask'     => ! empty( $req['ask'] ) && $age >= 0 && $age <= self::ASK_MAX,
				'force'   => ! empty( $req['force'] ),
			)
		);
		if ( class_exists( 'RTFS_Discogs', false ) ) {
			RTFS_Discogs::follow_listings(); // after the sale: it goes by the price the customer saw
		}
		return self::respond( $result );
	}

	/**
	 * The look at Discogs for a sale (0.7.7), before the sale lock is taken:
	 * nobody else waits for it. Not for a sale that was booked already (the
	 * app sends a scan again when the answer got lost).
	 *
	 * @param bool $forced see RTFS_Discogs::check()
	 */
	private static function discogs_for_sale( int $id, string $scan_id, bool $forced ): ?array {
		if ( ! class_exists( 'RTFS_Discogs', false ) ) {
			return null;
		}
		$scans   = get_option( RTFS_Sales::LOG_OPTION, array() );
		$product = isset( $scans[ $scan_id ]['action'] ) && 'sell' === $scans[ $scan_id ]['action'] ? null : RTFS_Products::get( $id );
		return null === $product ? null : RTFS_Discogs::check( $product, 'sale', $forced );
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
		self::discogs_for_undo( (int) $req['id'], (string) $req['scan_id'] );
		return self::respond( rtfs_undo( (int) $req['id'], (string) $req['scan_id'] ) );
	}

	/**
	 * The look at Discogs for an undo (0.7.7), before the sale lock is taken:
	 * a sale that clashed with one on Discogs has the listing read, so the
	 * undo can tell whether that Discogs sale still stands (see
	 * RTFS_Discogs::found_none_left()). So has the listing kept with a scan
	 * that was not booked because the copy had gone to that Discogs buyer
	 * (RTFS_Discogs::sale_stands()). Not for an undo that was done already.
	 */
	private static function discogs_for_undo( int $id, string $scan_id ): void {
		if ( ! class_exists( 'RTFS_Discogs', false ) ) {
			return;
		}
		$scans    = (array) get_option( RTFS_Sales::LOG_OPTION, array() );
		$sold     = isset( $scans[ $scan_id ] ) && is_array( $scans[ $scan_id ] ) && (int) ( $scans[ $scan_id ]['product'] ?? 0 ) === $id ? $scans[ $scan_id ] : null;
		$conflict = \RecordToko\FairScan\ScanLog::conflict( $sold );
		$product  = RTFS_Products::get( $id );
		if ( null === $conflict || 'discogs' !== $conflict['source'] || null === $product || 'undo' === ( $scans[ 'undo:' . $scan_id ]['action'] ?? '' ) ) {
			return;
		}
		if ( 'already_offline' === $sold['action'] ) {
			RTFS_Discogs::before_taking_back( (int) ( $sold['listing'] ?? 0 ) );
			return;
		}
		RTFS_Discogs::before_undo( $product, $conflict, (int) ( $sold['time'] ?? 0 ) );
	}

	/** Streams the PDF itself: the REST server would JSON-encode it otherwise. */
	public static function stickers_pdf( WP_REST_Request $req ) {
		$out = self::pdf_rows( $req );
		if ( $out instanceof WP_Error ) {
			return $out;
		}
		$layout = RTFS_Products::sticker_layout();
		$pdf    = StickerPdf::render( $out, $layout );
		// These stickers carry the shop's current address: the app keeps it, also after a move (0.7.6).
		RTFS_App::remember_home();
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="qr-stickers.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-RecordToko-Sticker-Length: ' . self::pdf_length( $layout ) );
		header( 'X-Robots-Tag: noindex' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- binary PDF.
		exit;
	}

	/**
	 * The stickers of a stickers.pdf request, one PDF page each, in order.
	 * Without repeats (as before 0.7.6): each id once, the first MAX_STICKER,
	 * ids that are gone or that the user may not use left out. With repeats
	 * (0.7.6, the app's numbered print job): the list as given, order and
	 * repeats kept, so page k is the job's sticker k. A page left out would
	 * shift every number after it, so then nothing is left out: more than
	 * MAX_STICKER is a 400, and ids that cannot be printed are a 409 that
	 * names them, for the app to take out of the job.
	 *
	 * @return array|WP_Error
	 */
	public static function pdf_rows( WP_REST_Request $req ) {
		$ids = array_map( 'intval', explode( ',', (string) $req['ids'] ) );
		if ( class_exists( 'RTFS_Discogs', false ) ) {
			RTFS_Discogs::before_print( $ids ); // the Discogs price (0.7.7) and grades (0.8.1) of now on the sticker
		}
		if ( empty( $req['repeats'] ) ) {
			$out = self::sticker_rows( array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_STICKER ) );
			if ( array() === $out ) {
				return new WP_Error( 'not_found', __( 'None of these products exist.', 'recordtoko' ), array( 'status' => 404 ) );
			}
			return $out;
		}
		if ( count( $ids ) > self::MAX_STICKER ) {
			return new WP_Error(
				'rtfs_too_many',
				/* translators: %d: maximum number of stickers per PDF */
				sprintf( __( 'At most %d stickers at a time.', 'recordtoko' ), self::MAX_STICKER ),
				array( 'status' => 400 )
			);
		}
		$rows    = array();
		$missing = array();
		foreach ( array_values( array_unique( $ids ) ) as $id ) {
			$row = self::sticker_rows( array( $id ) ); // once per record, however many copies
			if ( array() === $row ) {
				$missing[] = $id;
			} else {
				$rows[ $id ] = $row[0];
			}
		}
		if ( array() !== $missing ) {
			return new WP_Error(
				'rtfs_gone',
				__( 'Some of these records are no longer in the shop.', 'recordtoko' ),
				array(
					'status' => 409,
					'ids'    => $missing,
				)
			);
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = $rows[ $id ];
		}
		return $out;
	}

	/**
	 * What each sticker in stickers.pdf carries, for the products the user
	 * may use: the QR address, "Artist – Title" without the "(format, year)"
	 * the import put after it, and for the lines the shop can switch on
	 * (0.8.2) label, catno, format, year, grading and location, and the price
	 * of the setting "Price on sticker" ('' for none). The format is the
	 * shop's format term, else the one of that "(format, year)".
	 *
	 * @param int[]       $ids
	 * @param string|null $mode a price mode of its own (the preview); null: the setting
	 */
	public static function sticker_rows( array $ids, ?string $mode = null ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$product = RTFS_Products::get( $id );
			if ( ! self::may_use( $product ) ) {
				continue;
			}
			$s     = RTFS_Products::summary( $product );
			$price = RTFS_Products::sticker_price( $product, $mode );
			$title = StickerTitle::split( $s['title'] );
			$out[] = array(
				'url'      => QrUrl::forProduct( home_url( '/' ), $id ),
				'title'    => '' !== $s['artist'] ? $s['artist'] . ' – ' . $title['title'] : $title['title'],
				'label'    => (string) $s['label'],
				'catno'    => (string) $s['catno'],
				'format'   => array() !== $s['formats'] ? implode( ', ', $s['formats'] ) : $title['format'],
				'year'     => $title['year'],
				'grade'    => $s['grade'],
				'location' => (string) $s['location'],
				'price'    => null === $price ? '' : $price['text'],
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

	/**
	 * "No sticker after all": takes the print date and the printed price away,
	 * as if the sticker was never marked as printed, so the record is back
	 * under "Only without a sticker". The same products as printing.
	 */
	public static function stickers_unprinted( WP_REST_Request $req ) {
		$done = array();
		foreach ( array_unique( array_map( 'intval', (array) $req['ids'] ) ) as $id ) {
			if ( self::may_use( RTFS_Products::get( $id ) ) ) {
				// Plain post meta, as when it was marked: no product save.
				delete_post_meta( $id, RTFS_Products::STICKER_META );
				delete_post_meta( $id, RTFS_Products::STICKER_PRICE_META );
				$done[] = $id;
			}
		}
		return rest_ensure_response( array( 'ids' => $done ) );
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
