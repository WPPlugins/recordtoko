<?php
namespace RecordToko\FairScan;

/** Image type from a URL's extension, for the web app manifest. */
final class Mime {
	public static function imageType( string $url ): string {
		$path = (string) strtok( $url, '?#' ); // the path part, without query or fragment
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		switch ( $ext ) {
			case 'jpg':
			case 'jpeg':
				return 'image/jpeg';
			case 'webp':
				return 'image/webp';
			case 'gif':
				return 'image/gif';
			default:
				return 'image/png';
		}
	}
}
