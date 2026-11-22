<?php
namespace RecordToko\FairScan;

/**
 * Where the app lives: /scanner/ by default, for fairs and a shop alike. The
 * address can be changed on the settings page. Every earlier address keeps
 * working (the first one, /beursscan/, and any slug used before): each path
 * under it moves to the same path under the current one, and its service
 * worker is replaced by one that retires itself, so installed phones and
 * queued scans carry over.
 */
final class AppPath {
	/** The default address. */
	public const SLUG = 'scanner';
	/** Addresses the app had before it could be changed. */
	public const LEGACY = array( 'beursscan' );
	/** Never usable as app address: WordPress and WooCommerce paths, and the QR path. */
	public const RESERVED = array(
		'q',
		'wp-admin',
		'wp-content',
		'wp-includes',
		'wp-json',
		'wp-login',
		'wp-signup',
		'wp-sitemap',
		'wc-api',
		'wc-auth',
		'xmlrpc',
		'feed',
		'embed',
		'trackback',
		'page',
		'comments',
		'search',
		'author',
		'category',
		'tag',
		'attachment',
		'shop',
		'product',
		'product-category',
		'product-tag',
		'cart',
		'checkout',
		'my-account',
	);

	/** A usable address (lowercase letters, digits, dashes; 3–40), or null. */
	public static function clean( string $slug ): ?string {
		$slug = strtolower( trim( $slug, " \t\n\r\0\x0B/" ) );
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $slug ) || in_array( $slug, self::RESERVED, true ) ) {
			return null;
		}
		return $slug;
	}

	/**
	 * Every earlier address that must move to $current: the first address,
	 * the default (when another one is in use) and the slugs used before.
	 *
	 * @param string[] $previous
	 * @return string[]
	 */
	public static function legacy( string $current, array $previous ): array {
		$out = array();
		foreach ( array_merge( self::LEGACY, array( self::SLUG ), $previous ) as $slug ) {
			$slug = self::clean( (string) $slug );
			if ( null !== $slug && $slug !== $current && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		return $out;
	}

	/**
	 * The path under the new slug for a path under an old one ('' = the
	 * shell), or null for the old service worker, which is retired instead.
	 * Anything that is not a plain app path goes to the shell.
	 */
	public static function moved( string $file ): ?string {
		$file = ltrim( $file, '/' );
		if ( 'sw.js' === $file ) {
			return null;
		}
		if ( '' === $file || 'manifest.json' === $file || preg_match( '#^v[0-9A-Za-z.\-]+/[A-Za-z0-9.\-]+$#', $file ) ) {
			return $file;
		}
		return '';
	}
}
