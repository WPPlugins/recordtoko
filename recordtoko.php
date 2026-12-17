<?php
/**
 * Plugin Name: RecordToko
 * Description: RecordToko imports and syncs your Discogs record inventory into WooCommerce.
 * Version: 0.8.1
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: original69
 * Text Domain: recordtoko
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * Requires Plugins: woocommerce
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
define( 'RECORDTOKO_VERSION', '0.8.1' );
define( 'RECORDTOKO_PLUGIN_FILE', __FILE__ );

// Lightweight PSR-4 autoloader for the plugin's own RecordToko\ classes; no
// Composer runtime dependency (vendor/ is dev/test tooling only).
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'RecordToko\\' ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, 11 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

require_once __DIR__ . '/includes/bootstrap.php';
