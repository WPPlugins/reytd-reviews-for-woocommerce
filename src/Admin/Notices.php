<?php
/**
 * One-time notices on the settings page, kept across the redirect after an action.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class Notices {

	public static function add( string $type, string $message ): void {
		set_transient(
			self::key(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	public static function output(): void {
		$notice = get_transient( self::key() );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( self::key() );

		printf(
			'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
			esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ),
			esc_html( (string) $notice['message'] )
		);
	}

	private static function key(): string {
		return 'reytd_notice_' . get_current_user_id();
	}
}
