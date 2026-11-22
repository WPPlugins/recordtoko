<?php
/**
 * Product lookups for the app: by QR code, search, and the sticker list.
 * Every result goes through ProductSummary, which never carries a price.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\Code;
use RecordToko\FairScan\ProductSummary;

final class RTFS_Products {
	/** Meta key: date the QR sticker was printed (mysql time). */
	const STICKER_META = '_rtfs_sticker_printed';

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
 * hits come first. Published products only: private ones (for example records sold
 * to order only) are not in the crate.
 */
function rtfs_search( string $q, int $limit = 20 ): array {
	global $wpdb;
	$q     = trim( preg_replace( '/\s+/u', ' ', $q ) );
	$words = array_slice( array_filter( explode( ' ', $q ), 'strlen' ), 0, 5 );
	if ( mb_strlen( $q ) < 2 || array() === $words ) {
		return array();
	}
	$limit = max( 1, min( 50, $limit ) );
	$where = array();
	$args  = array();
	foreach ( $words as $w ) {
		$like    = '%' . $wpdb->esc_like( $w ) . '%';
		$where[] = '(p.post_title LIKE %s OR sku.meta_value LIKE %s OR catno.meta_value LIKE %s OR p.post_content LIKE %s)';
		array_push( $args, $like, $like, $like, $like );
	}
	$args[] = '%' . $wpdb->esc_like( $q ) . '%';
	$args[] = $limit;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only placeholders.
	$sql = "SELECT p.ID FROM {$wpdb->posts} p
		LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
		LEFT JOIN {$wpdb->postmeta} catno ON catno.post_id = p.ID AND catno.meta_key = '_recordtoko_catno'
		WHERE p.post_type = 'product' AND p.post_status = 'publish'
		AND " . implode( ' AND ', $where ) . '
		ORDER BY (p.post_title LIKE %s) DESC, p.post_title ASC
		LIMIT %d';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql has only placeholders and is prepared right here; a live search must not be cached (stock changes during a fair).
	$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
	$out = array();
	foreach ( (array) $ids as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product ) {
			$out[] = RTFS_Products::summary( $product );
		}
	}
	return $out;
}

/**
 * Published products in stock with managed stock, for the sticker list.
 *
 * @param array $args format: 'LP'|'single'|'other'|'all'; missing_sticker: bool;
 *                    page: int ≥ 1; per_page: int ≤ 100.
 * @return array{items: array, total: int}
 */
function rtfs_list( array $args ): array {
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
	if ( ! empty( $args['missing_sticker'] ) ) {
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
	$query = new WP_Query(
		array(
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
		)
	);
	$items = array();
	foreach ( $query->posts as $id ) {
		$product = RTFS_Products::get( (int) $id );
		if ( $product ) {
			$items[] = RTFS_Products::summary( $product );
		}
	}
	return array(
		'items' => $items,
		'total' => (int) $query->found_posts,
	);
}
