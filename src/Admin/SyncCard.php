<?php
/**
 * The Sync card, kept up to date on WordPress's Heartbeat while products or orders are sending.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

use Reytd\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Answers assets/admin.js's beats (how it works: there) with views/sync-status.php. Its own class,
 * not SettingsPage's: Heartbeat runs on every admin page, and WooCommerce's settings page class
 * isn't always loaded there.
 */
final class SyncCard {

	public static function register(): void {
		add_filter( 'heartbeat_received', array( self::class, 'heartbeat' ), 10, 2 );
	}

	/**
	 * Not typed: another plugin's filter may hand on something other than an array.
	 *
	 * @param mixed $response What the beat answers so far.
	 * @param mixed $data     What the page sent.
	 * @return mixed
	 */
	public static function heartbeat( $response, $data ) {
		if ( ! is_array( $response ) || ! is_array( $data ) || empty( $data['reytd_sync'] ) ) {
			return $response;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) || null === Connection::store() ) {
			// Nothing to draw: the page stops asking.
			$response['reytd_sync'] = '';

			return $response;
		}

		ob_start();
		require __DIR__ . '/views/sync-status.php';
		$response['reytd_sync'] = (string) ob_get_clean();

		return $response;
	}
}
