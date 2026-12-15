<?php
/**
 * Is the record still free to sell, as the app shows it (0.7.7): the stock,
 * the webshop's customers (RTFS_Webshop) and Discogs (RTFS_Discogs) in one
 * 'live' object, the same in product/, check/ and every answer to sell.
 * Nothing in it says who bought a record; order numbers are only for who
 * manages the shop, a helper at the stall sees where and when.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\FairScan\Availability;
use RecordToko\FairScan\DiscogsVerdict;

final class RTFS_Live {
	/**
	 * The 'live' object.
	 *
	 * @param array $discogs a DiscogsVerdict
	 */
	public static function of( WC_Product $product, array $discogs ): array {
		return self::show( self::facts( $product, $discogs ) );
	}

	/**
	 * What a sale is decided by: Availability with its 'webshop' and 'discogs'
	 * parts, for SaleDecision::decide(), and what took the last copy of a
	 * record that is out of stock. With order numbers, whoever asks.
	 *
	 * @param int      $exclude_order the order of this very scan, when it has one
	 * @param int|null $scanned_at    when the record was scanned
	 */
	public static function facts( WC_Product $product, array $discogs, int $exclude_order = 0, ?int $scanned_at = null ): array {
		$stock   = $product->managing_stock() ? (int) $product->get_stock_quantity() : null;
		$claims  = RTFS_Webshop::claims( $product, $exclude_order );
		$discogs = DiscogsVerdict::withStock( $discogs, (int) $stock );
		return Availability::combine( $stock, $claims, $discogs ) + array(
			'stock'     => $stock,
			'webshop'   => $claims,
			'discogs'   => $discogs,
			'last_sale' => null !== $stock && $stock <= 0 ? RTFS_Webshop::last_sale( $product, $scanned_at ) : null,
		);
	}

	/** The 'live' object out of facts(). */
	public static function show( array $facts ): array {
		$claims = $facts['webshop'];
		$last   = $facts['last_sale'];
		if ( null !== $last ) {
			unset( $last['after_scan'] ); // about one scan, not about the record
		}
		$unchecked = null === $claims && null !== $facts['stock'];
		return array(
			'at'      => time(),
			'stock'   => $facts['stock'],
			'left'    => $facts['left'],
			'level'   => $facts['level'],
			'cause'   => $facts['cause'],
			'webshop' => array(
				'checked'   => ! $unchecked,
				'claimed'   => (int) ( $claims['claimed'] ?? 0 ),
				'state'     => $unchecked ? 'unchecked' : ( $claims['state'] ?? 'free' ),
				'order'     => self::order( $claims['order'] ?? null ),
				'since'     => $claims['since'] ?? null,
				'last_sale' => self::conflict( $last ),
			),
			'discogs' => self::conflict( $facts['discogs'] ),
		);
	}

	/** What a sale clashes with (or anything else with an order) as this user may see it. */
	public static function conflict( ?array $conflict ): ?array {
		if ( null !== $conflict ) {
			$conflict['order'] = self::order( $conflict['order'] ?? null );
		}
		return $conflict;
	}

	private static function order( ?string $order ): ?string {
		return current_user_can( 'manage_woocommerce' ) ? $order : null;
	}
}
