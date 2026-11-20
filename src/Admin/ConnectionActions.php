<?php
/**
 * Connecting and disconnecting, from the settings page.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Sync\Backfill;

defined( 'ABSPATH' ) || exit;

final class ConnectionActions {

	public const CONNECT         = 'reytd_connect';
	public const DISCONNECT      = 'reytd_disconnect';
	public const RESYNC_PRODUCTS = 'reytd_resync_products';
	public const RESYNC_ORDERS   = 'reytd_resync_orders';

	public static function register(): void {
		add_action( 'admin_post_' . self::CONNECT, array( self::class, 'connect' ) );
		add_action( 'admin_post_' . self::DISCONNECT, array( self::class, 'disconnect' ) );
		add_action( 'admin_post_' . self::RESYNC_PRODUCTS, array( self::class, 'resync_products' ) );
		add_action( 'admin_post_' . self::RESYNC_ORDERS, array( self::class, 'resync_orders' ) );
	}

	public static function connect(): void {
		self::authorize( self::CONNECT );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in authorize().
		$token = defined( 'REYTD_API_TOKEN' ) ? (string) REYTD_API_TOKEN : sanitize_text_field( wp_unslash( $_POST['reytd_token'] ?? '' ) );

		if ( '' === $token ) {
			Notices::add( 'error', __( 'Paste a token from Reytd first.', 'reytd-reviews-for-woocommerce' ) );
		} else {
			$result = Connection::connect( $token );

			if ( is_wp_error( $result ) ) {
				Notices::add( 'error', $result->get_error_message() );
			} else {
				/* translators: %s: the Reytd store's name */
				Notices::add( 'success', sprintf( __( 'Connected to %s.', 'reytd-reviews-for-woocommerce' ), (string) ( Connection::store()['name'] ?? '' ) ) );
			}
		}

		self::back();
	}

	public static function disconnect(): void {
		self::authorize( self::DISCONNECT );

		Connection::disconnect();
		Notices::add( 'success', __( 'Disconnected. Nothing more is sent to Reytd. To revoke the token itself, delete it under API tokens in Reytd.', 'reytd-reviews-for-woocommerce' ) );

		self::back();
	}

	public static function resync_products(): void {
		self::authorize( self::RESYNC_PRODUCTS );

		if ( Connection::can_send() ) {
			Backfill::start_products();
			Notices::add( 'success', __( 'Sending every product again, in the background.', 'reytd-reviews-for-woocommerce' ) );
		}

		self::back();
	}

	public static function resync_orders(): void {
		self::authorize( self::RESYNC_ORDERS );

		if ( Connection::can_send() ) {
			Backfill::start_orders();
			Notices::add( 'success', __( 'Sending the last 30 days’ orders again, in the background.', 'reytd-reviews-for-woocommerce' ) );
		}

		self::back();
	}

	/**
	 * A button that posts one of these actions, from inside WooCommerce's settings form.
	 */
	public static function button( string $action, string $label, string $classes = 'button' ): void {
		wp_nonce_field( $action, '_' . $action . '_nonce', false );
		printf(
			'<button type="submit" class="%1$s" name="action" value="%2$s" formaction="%3$s">%4$s</button>',
			esc_attr( $classes ),
			esc_attr( $action ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html( $label )
		);
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You can’t change the Reytd connection.', 'reytd-reviews-for-woocommerce' ), 403 );
		}

		check_admin_referer( $action, '_' . $action . '_nonce' );
	}

	private static function back(): void {
		wp_safe_redirect( SettingsPage::url() );
		exit;
	}
}
