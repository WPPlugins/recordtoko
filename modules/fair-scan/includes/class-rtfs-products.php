<?php
/**
 * Product lookups for the app: by QR code, search, and the sticker list.
 * Every result goes through ProductSummary (no prices), and summary() adds
 * what only the app may see (0.7.6): the shop and the Discogs price, the
 * seller's own Discogs location and the sticker's print date. The sticker
 * list adds the price the sticker gets when the shop chose one (setting
 * "Price on sticker", 0.7.1). Search, which can print a sticker too, adds
 * whether that sticker gets the shop price for want of a Discogs one.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\Code;
use RecordToko\FairScan\ProductSummary;
use RecordToko\FairScan\StickerLayout;
use RecordToko\FairScan\StickerPrice;
use RecordToko\FairScan\StickerSince;

final class RTFS_Products {
	/** Meta key: date the QR sticker was printed (mysql time). */
	const STICKER_META = '_rtfs_sticker_printed';
	/** Meta key: the price text on the sticker when it was marked as printed; absent = no price (0.7.1). */
	const STICKER_PRICE_META = '_rtfs_sticker_price';
	/** Option: the price on the stickers, StickerPrice::NONE, ::SHOP or ::DISCOGS (0.7.1). */
	const PRICE_OPTION = 'rtfs_sticker_price';
	/** What is on the sticker (0.8.2): one array for the whole shop, see StickerLayout. */
	const LAYOUT_OPTION = 'rtfs_sticker_layout';
	/** Meta key: the seller's own Discogs location of the listing ("Box 12"), kept by RecordToko's import (0.7.6). */
	const LOCATION_META = '_recordtoko_location';
	/** Meta key: when the Discogs listing went up (its 'posted', ISO 8601), kept by RecordToko's import (0.7.6). */
	const POSTED_META = '_recordtoko_posted';

	/**
	 * The product, or null when it does not exist or is in the trash. A
	 * variation goes with its variable product: gone or in the trash, the
	 * variation is too (0.7.6).
	 */
	public static function get( int $id ): ?WC_Product {
		if ( $id <= 0 ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || 'trash' === $product->get_status() ) {
			return null;
		}
		if ( 'variation' === $product->get_type() ) {
			$parent = wc_get_product( (int) $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product || 'trash' === $parent->get_status() ) {
				return null;
			}
		}
		return $product;
	}

	/**
	 * What the app shows about a product: ProductSummary, plus the print
	 * date of its sticker, its status, and both prices as the Stickers list
	 * shows them (shop_price, discogs_price; null when none), so Search and
	 * the card can tell two copies of the same record apart (0.7.6).
	 */
	public static function summary( WC_Product $p ): array {
		return self::summary_with( $p, self::shop_amount( $p ), self::discogs_amount( $p ) );
	}

	/**
	 * A row of the Stickers list: summary() plus sticker_price_fields(), with
	 * each price worked out once (the list is where a large shop is slow).
	 */
	public static function list_item( WC_Product $p ): array {
		$shop    = self::shop_amount( $p );
		$discogs = self::discogs_amount( $p );
		return self::summary_with( $p, $shop, $discogs ) + self::price_fields( $p, $shop, $discogs );
	}

	/** summary() out of the two amounts. */
	private static function summary_with( WC_Product $p, ?float $shop, ?array $discogs ): array {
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
				'label'            => (string) $p->get_meta( '_recordtoko_label' ),
				'formats'          => self::formats( $id ),
				'description'      => (string) $p->get_description(),
				'location'         => (string) $p->get_meta( self::LOCATION_META ),
			)
		);
		$printed               = (string) $p->get_meta( self::STICKER_META );
		$out['sticker_printed'] = '' === $printed ? null : $printed;
		$out['status']          = (string) $p->get_status();
		$out['listed']          = self::listed( $p );
		return $out + self::price_texts( $shop, $discogs );
	}

	/**
	 * When the record went up (0.7.9): its Discogs posted moment, else its
	 * creation in the shop, in UTC ("2026-12-16T09:55:31Z"); '' when neither
	 * is known. The app prints stickers by it, the record listed last first,
	 * in the queue as in the Stickers list (StickerSince::newest()).
	 */
	public static function listed( WC_Product $p ): string {
		$created = $p->get_date_created(); // WooCommerce reads it from post_date_gmt, as rtfs_list_moments() does
		$moment  = StickerSince::moment( (string) $p->get_meta( self::POSTED_META ), $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : null );
		return null === $moment || $moment <= 0 ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $moment );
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
	public static function sticker_price( WC_Product $p, ?string $mode = null ): ?array {
		$mode = null === $mode ? self::price_mode() : StickerPrice::mode( $mode );
		if ( StickerPrice::NONE === $mode ) {
			return null;
		}
		return self::pick( $mode, self::shop_amount( $p ), StickerPrice::DISCOGS === $mode ? self::discogs_amount( $p ) : null );
	}

	/** The price text of the preview's built-in example (12.50 in the shop's own style); '' for no price. */
	public static function example_price( string $mode ): string {
		$mode = StickerPrice::mode( $mode );
		$pick = StickerPrice::NONE === $mode ? null : self::pick( $mode, 12.5, null );
		return null === $pick ? '' : $pick['text'];
	}

	/** The setting "what is on the sticker" (0.8.2); without one (or outside admin, before it exists) the sticker of before. */
	public static function sticker_layout(): StickerLayout {
		return StickerLayout::fromArray( get_option( self::LAYOUT_OPTION, null ) );
	}

	/**
	 * Records for the preview of the sticker (0.8.2): of the 50 newest
	 * published records in stock, the one with the shortest name, the one
	 * with the longest and the first with a location, each once.
	 *
	 * @return int[]
	 */
	public static function sample_ids( int $max = 3 ): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}
		$ids   = wc_get_products(
			array(
				'status'       => 'publish',
				'stock_status' => 'instock',
				'limit'        => 50,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'return'       => 'ids',
			)
		);
		$names = array();
		$place = null;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$product = self::get( (int) $id );
			if ( null === $product ) {
				continue;
			}
			$names[ (int) $id ] = function_exists( 'mb_strlen' ) ? mb_strlen( (string) $product->get_name() ) : strlen( (string) $product->get_name() );
			if ( null === $place && '' !== trim( (string) $product->get_meta( self::LOCATION_META ) ) ) {
				$place = (int) $id;
			}
		}
		if ( array() === $names ) {
			return array();
		}
		$picks = array( array_search( min( $names ), $names, true ), array_search( max( $names ), $names, true ) );
		if ( null !== $place ) {
			$picks[] = $place;
		}
		return array_slice( array_values( array_unique( array_map( 'intval', $picks ) ) ), 0, $max );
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
		return self::price_fields( $p, self::shop_amount( $p ), self::discogs_amount( $p ) );
	}

	/** sticker_price_fields() out of the two amounts. */
	private static function price_fields( WC_Product $p, ?float $shop, ?array $discogs ): array {
		$mode    = self::price_mode();
		$price   = StickerPrice::NONE === $mode ? null : self::pick( $mode, $shop, StickerPrice::DISCOGS === $mode ? $discogs : null );
		$now     = null === $price ? null : $price['text'];
		$printed = (string) $p->get_meta( self::STICKER_PRICE_META );
		$changed = StickerPrice::changed( $now, $printed );
		$from    = null;
		if ( null !== $price ) {
			$from = StickerPrice::DISCOGS === $mode && ! $price['fallback'] ? StickerPrice::DISCOGS : StickerPrice::SHOP;
		}
		$texts = self::price_texts( $shop, $discogs );
		return array(
			'sticker_price'          => $now,
			'sticker_price_fallback' => null !== $price && $price['fallback'],
			'sticker_price_changed'  => $changed,
			'sticker_price_printed'  => $changed ? $printed : null,
			'shop_price'             => $texts['shop_price'],
			'discogs_price'          => $texts['discogs_price'],
			'sticker_price_from'     => $from,
		);
	}

	/**
	 * Both prices as text: the shop price as the shop shows it, the Discogs
	 * price in its own currency; null for a price that is not known or 0.
	 *
	 * @return array{shop_price: ?string, discogs_price: ?string}
	 */
	private static function price_texts( ?float $shop, ?array $discogs ): array {
		$currency = (string) get_woocommerce_currency();
		$amount   = null === $discogs ? 0.0 : (float) ( $discogs['amount'] ?? 0 );
		return array(
			'shop_price'    => null !== $shop && $shop > 0 ? StickerPrice::format( $shop, self::price_style( $currency ) ) : null,
			'discogs_price' => $amount > 0 ? StickerPrice::format( $amount, self::price_style( '' !== (string) ( $discogs['currency'] ?? '' ) ? (string) $discogs['currency'] : $currency ) ) : null,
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
function rtfs_search( string $q, int $limit = 20, string $stock = 'all' ): array {
	$out = array();
	foreach ( rtfs_search_ids( $q, max( 1, min( 50, $limit ) ), $stock ) as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product ) {
			$out[] = RTFS_Products::summary( $product ) + array( 'sticker_price_fallback' => RTFS_Products::sticker_price_fallback( $product ) );
		}
	}
	return $out;
}

/**
 * The app's Search (0.8.1): the records a search finds, and with $sold
 * false only those not sold (shop owner 17-12: sold records stay online and
 * filled the list), plus how many sold ones were left out — up to 21, so the
 * app can say "20+" — for its "Show" button.
 *
 * @return array{items: array, sold_hidden: int}
 */
function rtfs_search_split( string $q, bool $sold ): array {
	if ( $sold ) {
		return array(
			'items'       => rtfs_search( $q, 20 ),
			'sold_hidden' => 0,
		);
	}
	return array(
		'items'       => rtfs_search( $q, 20, 'unsold' ),
		'sold_hidden' => count( rtfs_search_ids( $q, 21, 'sold' ) ),
	);
}

/**
 * The ids of the published products a search finds, best match first: the
 * search tab and the sticker list share this, so both find the same records.
 * $stock (0.8.1): 'all', or only the 'unsold' or 'sold' ones — sold as the
 * app reads it (WC_Product::managing_stock()): stock kept for the product
 * and for the shop as a whole, and at most 0; an empty stock field is no
 * number, so not sold.
 *
 * @return int[]
 */
function rtfs_search_ids( string $q, int $limit, string $stock = 'all' ): array {
	global $wpdb;
	$q     = trim( preg_replace( '/\s+/u', ' ', $q ) );
	$words = array_slice( array_filter( explode( ' ', $q ), 'strlen' ), 0, 5 );
	if ( mb_strlen( $q ) < 2 || array() === $words ) {
		return array();
	}
	$limit = max( 1, min( 1000, $limit ) );
	if ( 'all' !== $stock && 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
		// Stock management off for the whole shop: WooCommerce keeps no stock, so nothing is sold.
		if ( 'sold' === $stock ) {
			return array();
		}
		$stock = 'all';
	}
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
	if ( 'all' !== $stock ) {
		$sold    = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} ms JOIN {$wpdb->postmeta} sq ON sq.post_id = ms.post_id AND sq.meta_key = '_stock' WHERE ms.post_id = p.ID AND ms.meta_key = '_manage_stock' AND ms.meta_value = 'yes' AND sq.meta_value <> '' AND CAST(sq.meta_value AS DECIMAL(20,4)) <= 0)";
		$where[] = 'sold' === $stock ? $sold : 'NOT ' . $sold;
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
 * Published products in stock with managed stock, for the sticker list: the
 * one put on Discogs last first (0.7.7; see rtfs_list_moments()). Each row
 * says when that was (listed), by which the app prints in this order (0.7.9).
 *
 * @param array $args format: 'LP'|'single'|'other'|'all'; missing_sticker: bool;
 *                    page: int ≥ 1; per_page: int ≤ 100; after: int (0.7.7) — the
 *                    record the page before this one ended with (its next);
 *                    q: search words (optional, the same search as the Search tab);
 *                    price_changed: bool (0.7.3) — only stickers whose price
 *                    changed since printing (missing_sticker is ignored then);
 *                    count_changed: bool (0.7.3) — also say how many those are;
 *                    count_only: bool (0.7.6) — only that count, no list: the
 *                    app asks for it on its own, so a slow count never takes
 *                    the list down with it;
 *                    since: ISO 8601 moment (0.7.6) — only records put on
 *                    Discogs since then (see rtfs_since_list();
 *                    price_changed and count_changed are ignored then).
 *                    The count stops after a time budget (rtfs_changed_count()):
 *                    changed_partial then says there may be more.
 * @return array{items: array, total: int, next?: int, changed?: int, changed_partial?: bool}|array{changed: int, changed_partial: bool}
 */
function rtfs_list( array $args ): array {
	if ( ! empty( $args['count_only'] ) ) {
		$count = rtfs_changed_count( $args );
		return array(
			'changed'         => $count['changed'],
			'changed_partial' => $count['partial'],
		);
	}
	if ( '' !== trim( (string) ( $args['since'] ?? '' ) ) ) {
		return rtfs_since_list( $args );
	}
	if ( ! empty( $args['price_changed'] ) ) {
		$list            = rtfs_list_page( StickerSince::newest( rtfs_list_moments( rtfs_changed_price_ids( $args ) ) ), $args );
		$list['changed'] = $list['total'];
		return $list;
	}
	// count_changed: asked by an app from before 0.7.6, which counts along with the list.
	$count = ! empty( $args['count_changed'] ) ? rtfs_changed_count( $args ) : null;
	$list  = rtfs_list_page( StickerSince::newest( rtfs_list_moments( rtfs_list_ids( $args ) ) ), $args );
	if ( null !== $count ) {
		$list['changed']         = $count['changed'];
		$list['changed_partial'] = $count['partial'];
	}
	return $list;
}

/**
 * "Print everything since 14:00" (0.7.6): the sticker list's records put on
 * Discogs since $args['since'], the last one first, as the whole list
 * (before 0.7.7 oldest first). Since 0.7.9 the app prints them in this
 * order too, the last one first: the printer lays each sticker under the one
 * before, so the pile ends the way the records were stacked. The list's own
 * filters still apply (format, in stock, without a sticker, search).
 *
 * @return array{items: array, total: int, next?: int}
 */
function rtfs_since_list( array $args ): array {
	$empty = array(
		'items' => array(),
		'total' => 0,
	);
	$since = StickerSince::parse( (string) ( $args['since'] ?? '' ) );
	if ( null === $since ) {
		return $empty;
	}
	$rows = rtfs_since_rows( $since );
	if ( array() === $rows ) {
		return $empty;
	}
	$ids   = rtfs_list_ids(
		array(
			'format'          => isset( $args['format'] ) ? (string) $args['format'] : 'LP',
			'missing_sticker' => ! empty( $args['missing_sticker'] ),
			'q'               => (string) ( $args['q'] ?? '' ),
			'in'              => array_column( $rows, 'ID' ),
		)
	);
	$keep  = array_flip( $ids );
	$order = StickerSince::order(
		array_filter(
			$rows,
			static function ( $row ) use ( $keep ) {
				return isset( $keep[ (int) $row['ID'] ] );
			}
		),
		$since
	);
	return rtfs_list_page( array_reverse( $order, true ), $args );
}

/**
 * The published products that can have gone up since $since, with what
 * tells when: the listing's posted value and the product's creation (GMT).
 * A posted value is text with its own offset, so the query lets through a
 * day more and StickerSince::order() decides.
 *
 * @return array<int, array{ID: string, posted: ?string, created: string}>
 */
function rtfs_since_rows( int $since ): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live list: records come in every few minutes.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.ID, posted.meta_value AS posted, p.post_date_gmt AS created FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} posted ON posted.post_id = p.ID AND posted.meta_key = %s
			WHERE p.post_type = 'product' AND p.post_status = 'publish'
			AND ( LEFT( posted.meta_value, 10 ) >= %s OR p.post_date_gmt >= %s )",
			array( RTFS_Products::POSTED_META, StickerSince::earliest_day( $since ), gmdate( 'Y-m-d H:i:s', $since ) )
		),
		ARRAY_A
	);
	return is_array( $rows ) ? $rows : array();
}

/**
 * The stickers whose price changed since printing (0.7.3), under the sticker
 * list's format filter and search. Only stickers
 * printed with a price can have changed (StickerPrice::changed()), so only
 * those are worked out: the price itself (tax display, Discogs price) is
 * not something a query can compare. None while stickers carry no price.
 *
 * @return int[]
 */
function rtfs_changed_price_ids( array $args ): array {
	return rtfs_changed_price_scan( $args, null )['ids'];
}

/**
 * How many stickers changed price, for the Stickers tab's "N changed" (0.7.6).
 * A shop with thousands of stickers printed with a price would take longer
 * than the app waits, so the count stops after a time budget (filter
 * rtfs_changed_count_budget, in seconds; default 4): partial then says
 * there may be more than changed.
 *
 * @return array{changed: int, partial: bool}
 */
function rtfs_changed_count( array $args ): array {
	$budget = (float) apply_filters( 'rtfs_changed_count_budget', 4 );
	$scan   = rtfs_changed_price_scan( $args, microtime( true ) + max( 0.0, $budget ) );
	return array(
		'changed' => count( $scan['ids'] ),
		'partial' => $scan['partial'],
	);
}

/**
 * rtfs_changed_price_ids() with an optional deadline (microtime): the ids
 * found so far, and whether it stopped before the end. The products are read
 * in batches of 100 (posts, meta and terms in a few queries) instead of a few
 * queries each.
 *
 * @return array{ids: int[], partial: bool}
 */
function rtfs_changed_price_scan( array $args, ?float $deadline ): array {
	$out = array(
		'ids'     => array(),
		'partial' => false,
	);
	if ( StickerPrice::NONE === RTFS_Products::price_mode() ) {
		return $out;
	}
	$ids = rtfs_list_ids(
		array(
			'format'     => isset( $args['format'] ) ? (string) $args['format'] : 'LP',
			'q'          => (string) ( $args['q'] ?? '' ),
			'price_meta' => true,
		)
	);
	foreach ( array_chunk( $ids, 100 ) as $batch ) {
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $batch, true, true );
		}
		foreach ( $batch as $id ) {
			$product = RTFS_Products::get( (int) $id );
			if ( $product && RTFS_Products::sticker_price_fields( $product )['sticker_price_changed'] ) {
				$out['ids'][] = (int) $id;
			}
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				$out['partial'] = (int) $id !== (int) end( $ids );
				return $out;
			}
		}
	}
	return $out;
}

/**
 * The sticker list's query: the id of every record its filters let through.
 * price_meta (for rtfs_changed_price_ids()): only stickers printed with a
 * price. in (0.7.6, for rtfs_since_list()): only these ids. All of them at
 * once since 0.7.7: when a record went up is text with its own offset, which
 * a query cannot sort by, so the list is put in order and cut into pages
 * after this (StickerSince::newest(), rtfs_list_page()).
 *
 * @return int[]
 */
function rtfs_list_ids( array $args ): array {
	$in = isset( $args['in'] ) ? array_values( array_map( 'intval', (array) $args['in'] ) ) : null;
	if ( array() === $in ) {
		return array(); // post__in empty would list everything
	}
	$format = isset( $args['format'] ) ? (string) $args['format'] : 'LP';
	$meta   = array(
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
		'posts_per_page' => -1,
		'orderby'        => 'ID',
		'order'          => 'DESC',
		'fields'         => 'ids',
		'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
		'tax_query'      => $tax, // phpcs:ignore WordPress.DB.SlowDBQuery
		'no_found_rows'  => true,
	);
	$q = trim( (string) ( $args['q'] ?? '' ) );
	if ( '' !== $q ) {
		// The search picks the records, the filters above still apply (format,
		// in stock, without a sticker).
		$ids = rtfs_search_ids( $q, 1000 ); // more than a sticker sheet ever needs
		if ( null !== $in ) {
			$ids = array_values( array_intersect( $ids, $in ) );
		}
		if ( array() === $ids ) {
			return array();
		}
		$query_args['post__in'] = $ids;
	} elseif ( null !== $in ) {
		$query_args['post__in'] = $in;
	}
	$query = new WP_Query( $query_args );
	return array_map( 'intval', (array) $query->posts );
}

/**
 * What tells when these records went up, for StickerSince (0.7.7): the
 * listing's posted value and the product's creation (GMT). One small query
 * over all of them, before any product is read.
 *
 * @param int[] $ids
 * @return array<int, array{ID: string, posted: ?string, created: string}>
 */
function rtfs_list_moments( array $ids ): array {
	global $wpdb;
	if ( array() === $ids ) {
		return array();
	}
	$in = implode( ',', array_map( 'intval', $ids ) );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in is whole numbers only; a live list: records come in every few minutes.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.ID, posted.meta_value AS posted, p.post_date_gmt AS created FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} posted ON posted.post_id = p.ID AND posted.meta_key = %s
			WHERE p.ID IN ($in)",
			RTFS_Products::POSTED_META
		),
		ARRAY_A
	);
	// phpcs:enable
	return is_array( $rows ) ? $rows : array();
}

/**
 * One page of the sticker list (0.7.7) out of its whole order (id => when it
 * went up, newest first). With after it starts below that record, so one
 * that came in on top, or left, since the page before neither repeats nor
 * skips a record; without (or when that record is gone from the shop) it
 * starts at its page number. next: the record to go on after, 0 when this
 * was all; not said of an empty list.
 *
 * @param array<int, int> $order
 * @return array{items: array, total: int, next?: int}
 */
function rtfs_list_page( array $order, array $args ): array {
	$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
	$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
	$after    = (int) ( $args['after'] ?? 0 );
	$rest     = null;
	if ( $after > 0 ) {
		$moment = isset( $order[ $after ] ) ? null : ( StickerSince::newest( rtfs_list_moments( array( $after ) ) )[ $after ] ?? null );
		$rest   = StickerSince::after( $order, $after, $moment );
	}
	if ( null === $rest ) {
		$rest = array_slice( $order, ( $page - 1 ) * $per_page, null, true );
	}
	$items = array();
	$last  = 0;
	foreach ( array_keys( array_slice( $rest, 0, $per_page, true ) ) as $id ) {
		$last    = (int) $id;
		$product = RTFS_Products::get( $last );
		if ( $product ) {
			$items[] = RTFS_Products::list_item( $product ); // listed: RTFS_Products::listed(), the moment $order is sorted by
		}
	}
	$out = array(
		'items' => $items,
		'total' => count( $order ),
	);
	if ( array() !== $order ) {
		$out['next'] = count( $rest ) > $per_page ? $last : 0;
	}
	return $out;
}
