<?php
namespace RecordToko\FairScan;

/**
 * The version in the scan app's file URLs (0.7.6): the plugin version and a
 * short fingerprint of the files, e.g. "0.7.6-3fa9c2d1". A phone keeps those
 * URLs for good and the service worker serves them from its cache, so files
 * that change under the same plugin version need new URLs to arrive at all.
 * Plain values only, so it needs no WordPress.
 */
final class AssetVersion {
	/**
	 * @param string[] $paths the files the app serves; a missing one counts as empty
	 */
	public static function of( string $version, array $paths ): string {
		$ctx = hash_init( 'md5' );
		foreach ( $paths as $path ) {
			hash_update( $ctx, basename( (string) $path ) . "\0" );
			if ( is_readable( (string) $path ) ) {
				hash_update_file( $ctx, (string) $path );
			}
			hash_update( $ctx, "\0" );
		}
		return $version . '-' . substr( hash_final( $ctx ), 0, 8 );
	}
}
