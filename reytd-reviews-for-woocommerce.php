<?php
/**
 * Plugin Name:          Reytd Reviews for WooCommerce
 * Plugin URI:           https://reytd.com/docs/integrations/woocommerce
 * Description:          Collects product reviews after each order and shows them on your product pages, with Reytd.
 * Version:              1.0.1
 * Requires at least:    7.0
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Reytd
 * Author URI:           https://reytd.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          reytd-reviews-for-woocommerce
 * WC requires at least: 10.0
 * WC tested up to:      11.3
 *
 * @package Reytd\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'REYTD_WC_VERSION', '1.0.1' );
define( 'REYTD_WC_FILE', __FILE__ );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Reytd\\WooCommerce\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

Reytd\WooCommerce\Plugin::boot();
