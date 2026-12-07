<?php
/**
 * Product lookups for the app: by QR code, search, and the sticker list.
 * Every result goes through ProductSummary, which never carries a price; only
 * the sticker list adds the price the sticker gets when the shop chose one
 * (setting "Price on sticker", 0.7.1). Search, which can print a sticker too,
 * adds only whether that sticker gets the shop price for want of a Discogs one.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\Code;
use RecordToko\FairScan\ProductSummary;
use RecordToko\FairScan\StickerPrice;

final class RTFS_Products {
	/** Meta key: date the QR sticker was printed (mysql time). */
	const STICKER_META = '_rtfs_sticker_printed';
	/** Meta key: the price text on the sticker when it was marked as printed; absent = no price (0.7.1). */
	const STICKER_PRICE_META = '_rtfs_sticker_price';
	/** Option: the price on the stickers, StickerPrice::NONE, ::SHOP or ::DISCOGS (0.7.1). */
	const PRICE_OPTION = 'rtfs_sticker_price';

	/** The product, or null when it does not exist or is in the trash. */
	public static function get( int $id ): ?WC_Product {
		if ( $id <= 0 ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || 'trash' === $product->get_status() ) {
			return null;
		}
		return $product;
	}

	public static function summary( WC_Product $p ): array {
		$id    = (int) $p->get_id();
		$image = $p->get_image_id() ? wp_get_attachment_image_url( (int) $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
		$out   = ProductSummary::from(
			array(
				'id'               => $id,
				'name'             => html_entity_decode( wp_strip_all_tags( $p->get_name() ), ENT_QUOTES, 'UTF-8' ),
				'sku'              => (string) $p->get_sku(),
				'stock'            => $p->managing_stock() ? $p->get_stock_quantity() : null,
				'manage_stock'     => (bool) $p->managing_stock(),
				'image'            => $image ? (string) $image : '',
				'permalink'        => (string) get_permalink( $id ),
				'listing_id'       => (string) $p->get_meta( '_recordtoko_listing_id' ),
				'release_id'       => (string) $p->get_meta( '_recordtoko_release_id' ),
				'media_condition'  => (string) $p->get_meta( '_recordtoko_media_condition' ),
				'sleeve_condition' => (string) $p->get_meta( '_recordtoko_sleeve_condition' ),
				'catno'            => (string) $p->get_meta( '_recordtoko_catno' ),
				'formats'          => self::formats( $id ),
				'description'      => (string) $p->get_description(),
			)
		);
		$printed               = (string) $p->get_meta( self::STICKER_META );
		$out['sticker_printed'] = '' === $printed ? null : $printed;
		$out['status']          = (string) $p->get_status();
		return $out;
	}

	/** The setting "Price on sticker". */
	public static function price_mode(): string {
		return StickerPrice::mode( get_option( self::PRICE_OPTION, StickerPrice::NONE ) );
	}

	/**
	 * The price the product's QR sticker gets under the current setting, as
	 * plain text ("€ 17,50"), or null for none. fallback: the Discogs price
	 * was chosen but is not known, so the shop price is on it.
	 *
	 * @return array{text: string, fallback: bool}|null
	 */
	public static function sticker_price( WC_Product $p ): ?array {
		$mode = self::price_mode();
		if ( StickerPrice::NONE === $mode ) {
			return null;
		}
		return self::pick( $mode, self::shop_amount( $p ), StickerPrice::DISCOGS === $mode ? self::discogs_amount( $p ) : null );
	}

	/** The sticker price out of the two amounts, as sticker_price() returns it. */
	private static function pick( string $mode, ?float $shop, ?array $discogs ): ?array {
		$pick = StickerPrice::choose( $mode, $shop, $discogs, (string) get_woocommerce_currency() );
		if ( null === $pick ) {
			return null;
		}
		return array(
			'text'     => StickerPrice::format( $pick['amount'], self::price_style( $pick['currency'] ) ),
			'fallback' => $pick['fallback'],
		);
	}

	/**
	 * The price as the shop shows it: sale price and the tax display setting
	 * included. The app's requests are REST requests, in which WooCommerce
	 * loads no customer: a shop that adds tax on top of its prices and
	 * geolocates its visitors (or sets no default location) would then give
	 * the price without tax. Without a customer or location, use the shop's
	 * base address, as a Shop-mode order without an address does.
	 */
	private static function shop_amount( WC_Product $p ): ?float {
		$base = static function ( $location, $tax_class = '', $customer = null ) {
			if ( ! empty( $customer ) || ! empty( $location ) || ! function_exists( 'WC' ) || empty( WC()->countries ) ) {
				return $location;
			}
			return array(
				WC()->countries->get_base_country(),
				WC()->countries->get_base_state(),
				WC()->countries->get_base_postcode(),
				WC()->countries->get_base_city(),
			);
		};
		add_filter( 'woocommerce_get_tax_location', $base, 10, 3 );
		$shop = wc_get_price_to_display( $p );
		remove_filter( 'woocommerce_get_tax_location', $base, 10 );
		return is_numeric( $shop ) ? (float) $shop : null;
	}

	/** The Discogs price RecordToko keeps, array{amount: float, currency: string}, or null. */
	private static function discogs_amount( WC_Product $p ): ?array {
		if ( ! is_callable( array( 'RecordToko_WC_Product_Store', 'discogs_price' ) ) ) {
			return null;
		}
		return RecordToko_WC_Product_Store::discogs_price( (int) $p->get_id() );
	}

	/**
	 * True when the Discogs price was chosen but is not known, so the sticker
	 * gets the shop price. For the search card's "Print sticker"; the price is
	 * only worked out in that mode.
	 */
	public static function sticker_price_fallback( WC_Product $p ): bool {
		if ( StickerPrice::DISCOGS !== self::price_mode() ) {
			return false;
		}
		$price = self::sticker_price( $p );
		return null !== $price && $price['fallback'];
	}

	/**
	 * What the sticker list shows about the price: the price the sticker
	 * gets now, whether that is the shop price for want of a Discogs price,
	 * and the price on the last printed sticker when it differs. Since 0.7.4
	 * also both prices, so the seller can compare them before printing:
	 * shop_price as the shop shows it, discogs_price in its own currency
	 * (null when none is known), and sticker_price_from, which of the two is
	 * on the sticker ('shop', 'discogs' or null for no price).
	 */
	public static function sticker_price_fields( WC_Product $p ): array {
		$mode     = self::price_mode();
		$shop     = self::shop_amount( $p );
		$discogs  = self::discogs_amount( $p );
		$price    = StickerPrice::NONE === $mode ? null : self::pick( $mode, $shop, StickerPrice::DISCOGS === $mode ? $discogs : null );
		$now      = null === $price ? null : $price['text'];
		$printed  = (string) $p->get_meta( self::STICKER_PRICE_META );
		$changed  = StickerPrice::changed( $now, $printed );
		$currency = (string) get_woocommerce_currency();
		$amount   = null === $discogs ? 0.0 : (float) ( $discogs['amount'] ?? 0 );
		$from     = null;
		if ( null !== $price ) {
			$from = StickerPrice::DISCOGS === $mode && ! $price['fallback'] ? StickerPrice::DISCOGS : StickerPrice::SHOP;
		}
		return array(
			'sticker_price'          => $now,
			'sticker_price_fallback' => null !== $price && $price['fallback'],
			'sticker_price_changed'  => $changed,
			'sticker_price_printed'  => $changed ? $printed : null,
			'shop_price'             => null !== $shop && $shop > 0 ? StickerPrice::format( $shop, self::price_style( $currency ) ) : null,
			'discogs_price'          => $amount > 0 ? StickerPrice::format( $amount, self::price_style( '' !== (string) ( $discogs['currency'] ?? '' ) ? (string) $discogs['currency'] : $currency ) ) : null,
			'sticker_price_from'     => $from,
		);
	}

	/**
	 * Remembers the price the sticker carries now that it is marked as
	 * printed, so the list can tell when the price changes. Plain post meta,
	 * like STICKER_META: a product save would wake RecordToko for nothing.
	 */
	public static function remember_sticker_price( WC_Product $p ): void {
		$price = self::sticker_price( $p );
		if ( null === $price ) {
			delete_post_meta( (int) $p->get_id(), self::STICKER_PRICE_META );
		} else {
			update_post_meta( (int) $p->get_id(), self::STICKER_PRICE_META, $price['text'] );
		}
	}

	/** WooCommerce's price settings for wc_price(), for StickerPrice::format(). */
	private static function price_style( string $currency ): array {
		return array(
			'symbol'             => (string) get_woocommerce_currency_symbol( $currency ),
			'code'               => $currency,
			'format'             => (string) get_woocommerce_price_format(),
			'decimals'           => (int) wc_get_price_decimals(),
			'decimal_separator'  => (string) wc_get_price_decimal_separator(),
			'thousand_separator' => (string) wc_get_price_thousand_separator(),
			'trim_zeros'         => (bool) apply_filters( 'woocommerce_price_trim_zeros', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's own filter, as wc_price() applies it.
		);
	}

	/**
	 * The product attribute that holds the record format, for the sticker
	 * filter: "formaat" (Dutch shops) or "format", whichever exists; any other
	 * through the filter rtfs_format_taxonomy.
	 */
	public static function format_taxonomy(): string {
		$default = ! taxonomy_exists( 'pa_formaat' ) && taxonomy_exists( 'pa_format' ) ? 'pa_format' : 'pa_formaat';
		return (string) apply_filters( 'rtfs_format_taxonomy', $default );
	}

	/** Term slugs per format group for the sticker filter. */
	public static function format_groups(): array {
		return (array) apply_filters(
			'rtfs_format_groups',
			array(
				'LP'     => array( 'lp' ),
				'single' => array( '7-inch', '10-inch', '12-inch' ),
			)
		);
	}

	private static function formats( int $id ): array {
		$tax = self::format_taxonomy();
		if ( ! taxonomy_exists( $tax ) ) {
			return array();
		}
		$names = wc_get_product_terms( $id, $tax, array( 'fields' => 'names' ) );
		return is_array( $names ) ? array_values( array_map( 'strval', $names ) ) : array();
	}
}

/** Summary for a QR code (any case), or null. */
function rtfs_product_by_code( string $code ): ?array {
	$id      = Code::toProductId( $code );
	$product = null === $id ? null : RTFS_Products::get( $id );
	return $product ? RTFS_Products::summary( $product ) : null;
}

/**
 * Search on artist/title, SKU and description (catalogue number lives in the
 * "Label: … (catno)" line). Every word must match one of those fields; title
 * hits come first. A whole number also finds the record whose Discogs listing
 * or release number is exactly that number, and those records come first;
 * the fields above can still match it as part of a longer number. Published products only: private ones (for
 * example records sold to order only) are not in the crate.
 */
function rtfs_search( string $q, int $limit = 20 ): array {
	$out = array();
	foreach ( rtfs_search_ids( $q, max( 1, min( 50, $limit ) ) ) as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product ) {
			$out[] = RTFS_Products::summary( $product ) + array( 'sticker_price_fallback' => RTFS_Products::sticker_price_fallback( $product ) );
		}
	}
	return $out;
}

/**
 * The ids of the published products a search finds, best match first: the
 * search tab and the sticker list share this, so both find the same records.
 *
 * @return int[]
 */
function rtfs_search_ids( string $q, int $limit ): array {
	global $wpdb;
	$q     = trim( preg_replace( '/\s+/u', ' ', $q ) );
	$words = array_slice( array_filter( explode( ' ', $q ), 'strlen' ), 0, 5 );
	if ( mb_strlen( $q ) < 2 || array() === $words ) {
		return array();
	}
	$limit = max( 1, min( 1000, $limit ) );
	// Digits only, no leading zero: maybe a Discogs listing or release number.
	// That meta is compared as a string with = (never LIKE); EXISTS instead
	// of a join adds no rows. A record listed from the shop keeps its own SKU,
	// so RTK-<listing id> does not cover it. The other fields still match with
	// LIKE, as for any word: 1234567 also finds an imported record of release
	// 12345678 (its description links to the Discogs release) or a SKU that
	// contains those digits.
	$number = preg_match( '/^[1-9]\d{0,11}$/', $q ) ? $q : '';
	$where  = array();
	$args   = array();
	foreach ( $words as $w ) {
		$like  = '%' . $wpdb->esc_like( $w ) . '%';
		$match = 'p.post_title LIKE %s OR sku.meta_value LIKE %s OR catno.meta_value LIKE %s OR p.post_content LIKE %s';
		array_push( $args, $like, $like, $like, $like );
		if ( '' !== $number ) {
			$match .= " OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} dn WHERE dn.post_id = p.ID AND dn.meta_key IN ('_recordtoko_listing_id', '_recordtoko_release_id') AND dn.meta_value = %s)";
			$args[] = $number;
		}
		$where[] = '(' . $match . ')';
	}
	// An exact listing or release number hit first: a short number can match
	// many titles (a year), which would push the record itself past the limit.
	$first = '';
	if ( '' !== $number ) {
		$first  = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} dx WHERE dx.post_id = p.ID AND dx.meta_key IN ('_recordtoko_listing_id', '_recordtoko_release_id') AND dx.meta_value = %s) DESC, ";
		$args[] = $number;
	}
	$args[] = '%' . $wpdb->esc_like( $q ) . '%';
	$args[] = $limit;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only placeholders and table names.
	$sql = "SELECT p.ID FROM {$wpdb->posts} p
		LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
		LEFT JOIN {$wpdb->postmeta} catno ON catno.post_id = p.ID AND catno.meta_key = '_recordtoko_catno'
		WHERE p.post_type = 'product' AND p.post_status = 'publish'
		AND " . implode( ' AND ', $where ) . '
		ORDER BY ' . $first . '(p.post_title LIKE %s) DESC, p.post_title ASC
		LIMIT %d';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql has only placeholders and is prepared right here; a live search must not be cached (stock changes during a fair).
	return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
}

/**
 * Published products in stock with managed stock, for the sticker list.
 *
 * @param array $args format: 'LP'|'single'|'other'|'all'; missing_sticker: bool;
 *                    page: int ≥ 1; per_page: int ≤ 100; q: search words (optional,
 *                    the same search as the Search tab; best match first);
 *                    price_changed: bool (0.7.3) — only stickers whose price
 *                    changed since printing (missing_sticker is ignored then);
 *                    count_changed: bool (0.7.3) — also say how many those are.
 * @return array{items: array, total: int, changed?: int}
 */
function rtfs_list( array $args ): array {
	$changed = null;
	if ( ! empty( $args['price_changed'] ) || ! empty( $args['count_changed'] ) ) {
		$changed = rtfs_changed_price_ids( $args );
	}
	if ( ! empty( $args['price_changed'] ) ) {
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
		$items    = array();
		foreach ( array_slice( $changed, ( $page - 1 ) * $per_page, $per_page ) as $id ) {
			$product = RTFS_Products::get( (int) $id );
			if ( $product ) {
				$items[] = RTFS_Products::summary( $product ) + RTFS_Products::sticker_price_fields( $product );
			}
		}
		return array(
			'items'   => $items,
			'total'   => count( $changed ),
			'changed' => count( $changed ),
		);
	}
	$list = rtfs_list_query( $args );
	if ( null !== $changed ) {
		$list['changed'] = count( $changed );
	}
	return $list;
}

/**
 * The stickers whose price changed since printing (0.7.3), in the sticker
 * list's order, under the same format filter and search. Only stickers
 * printed with a price can have changed (StickerPrice::changed()), so only
 * those are worked out: the price itself (tax display, Discogs price) is
 * not something a query can compare. None while stickers carry no price.
 *
 * @return int[]
 */
function rtfs_changed_price_ids( array $args ): array {
	if ( StickerPrice::NONE === RTFS_Products::price_mode() ) {
		return array();
	}
	$query = rtfs_list_query(
		array(
			'format'       => isset( $args['format'] ) ? (string) $args['format'] : 'LP',
			'q'            => (string) ( $args['q'] ?? '' ),
			'price_meta'   => true,
			'ids_only'     => true,
		)
	);
	$out = array();
	foreach ( $query['ids'] as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product && RTFS_Products::sticker_price_fields( $product )['sticker_price_changed'] ) {
			$out[] = (int) $id;
		}
	}
	return $out;
}

/**
 * The sticker list's query. ids_only + price_meta (for rtfs_changed_price_ids()):
 * every matching id at once, only stickers printed with a price.
 *
 * @return array{items: array, total: int}|array{ids: int[]}
 */
function rtfs_list_query( array $args ): array {
	$format   = isset( $args['format'] ) ? (string) $args['format'] : 'LP';
	$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
	$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
	$meta     = array(
		'relation' => 'AND',
		array(
			'key'   => '_manage_stock',
			'value' => 'yes',
		),
		array(
			'key'     => '_stock',
			'value'   => 0,
			'compare' => '>',
			'type'    => 'NUMERIC',
		),
	);
	if ( ! empty( $args['price_meta'] ) ) {
		$meta[] = array(
			'key'     => RTFS_Products::STICKER_PRICE_META,
			'compare' => 'EXISTS',
		);
	} elseif ( ! empty( $args['missing_sticker'] ) ) {
		$meta[] = array(
			'key'     => RTFS_Products::STICKER_META,
			'compare' => 'NOT EXISTS',
		);
	}
	$tax    = array();
	$groups = RTFS_Products::format_groups();
	$taxon  = RTFS_Products::format_taxonomy();
	if ( 'all' !== $format && taxonomy_exists( $taxon ) ) {
		if ( 'other' === $format ) {
			$all = array();
			foreach ( $groups as $slugs ) {
				$all = array_merge( $all, (array) $slugs );
			}
			$tax[] = array(
				'taxonomy' => $taxon,
				'field'    => 'slug',
				'terms'    => $all,
				'operator' => 'NOT IN',
			);
		} elseif ( isset( $groups[ $format ] ) ) {
			$tax[] = array(
				'taxonomy' => $taxon,
				'field'    => 'slug',
				'terms'    => (array) $groups[ $format ],
			);
		}
	}
	$query_args = array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'posts_per_page' => $per_page,
		'paged'          => $page,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'fields'         => 'ids',
		'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
		'tax_query'      => $tax, // phpcs:ignore WordPress.DB.SlowDBQuery
		'no_found_rows'  => false,
	);
	$q = trim( (string) ( $args['q'] ?? '' ) );
	if ( '' !== $q ) {
		// The search picks the records, the filters above still apply (format,
		// in stock, without a sticker); the order stays the search's.
		$ids = rtfs_search_ids( $q, 1000 ); // more than a sticker sheet ever needs
		if ( array() === $ids ) {
			return ! empty( $args['ids_only'] ) ? array( 'ids' => array() ) : array(
				'items' => array(),
				'total' => 0,
			);
		}
		$query_args['post__in'] = $ids;
		$query_args['orderby']  = 'post__in';
		unset( $query_args['order'] );
	}
	if ( ! empty( $args['ids_only'] ) ) {
		$query_args['posts_per_page'] = -1;
		$query_args['no_found_rows']  = true;
		unset( $query_args['paged'] );
		$query = new WP_Query( $query_args );
		return array( 'ids' => array_map( 'intval', (array) $query->posts ) );
	}
	$query = new WP_Query( $query_args );
	$items = array();
	foreach ( $query->posts as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product ) {
			$items[] = RTFS_Products::summary( $product ) + RTFS_Products::sticker_price_fields( $product );
		}
	}
	return array(
		'items' => $items,
		'total' => (int) $query->found_posts,
	);
}
