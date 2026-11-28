<?php
/**
 * The shop's connection to a Reytd store.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce;

use Reytd\WooCommerce\Api\Client;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Connected by pasting an API token from Reytd (Developer › API tokens). The token is checked with
 * `GET /store` and kept in an option that isn't autoloaded; a `REYTD_API_TOKEN` constant in
 * wp-config.php takes its place for hosts that keep secrets out of the database.
 */
final class Connection {

	public const OPTION = 'reytd_connection';

	/** What the plugin needs the token to do. */
	public const ABILITIES = array( 'products:write', 'orders:write' );

	/**
	 * What the order screen's Reytd box needs too (Admin\OrderBox). Not needed to connect: a token
	 * without it still sends, and the settings page says what it's missing.
	 */
	public const READ_ORDERS = 'orders:read';

	/**
	 * The token in use, if any.
	 */
	public static function token(): ?string {
		if ( defined( 'REYTD_API_TOKEN' ) && '' !== (string) REYTD_API_TOKEN ) {
			return (string) REYTD_API_TOKEN;
		}

		$token = self::stored()['token'] ?? '';

		return '' === $token ? null : $token;
	}

	public static function is_connected(): bool {
		return null !== self::token() && null !== self::store();
	}

	/**
	 * Connected, and Reytd hasn't refused the token since.
	 */
	public static function can_send(): bool {
		return self::is_connected() && null === self::problem();
	}

	/**
	 * The connected store as Reytd described it: id, name, handle, locale, timezone,
	 * widget_script_url and abilities.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function store(): ?array {
		$store = self::stored()['store'] ?? null;

		return is_array( $store ) ? $store : null;
	}

	/**
	 * Whether the token can read orders, as Reytd said when it connected.
	 */
	public static function can_read_orders(): bool {
		return in_array( self::READ_ORDERS, (array) ( self::store()['abilities'] ?? array() ), true );
	}

	/**
	 * Whether it's a live token; a test token (`rytd_test_…`) sends to the store's sandbox.
	 */
	public static function is_live(): bool {
		return (bool) ( self::stored()['livemode'] ?? true );
	}

	/**
	 * Why the connection stopped working, once Reytd refused the token.
	 */
	public static function problem(): ?string {
		$problem = self::stored()['problem'] ?? null;

		return is_string( $problem ) ? $problem : null;
	}

	public static function client(): ?Client {
		$token = self::token();

		return null === $token ? null : new Client( $token );
	}

	/**
	 * Checks the token with Reytd and connects to its store.
	 */
	public static function connect( string $token ): bool|WP_Error {
		$token    = trim( $token );
		$response = ( new Client( $token ) )->get( 'store' );

		if ( ! $response->ok() ) {
			return new WP_Error( $response->error_code(), self::refusal( $response->status, $response->error_code() ) );
		}

		$store   = (array) $response->data( 'store' );
		$missing = array_diff( self::ABILITIES, (array) ( $store['abilities'] ?? array() ) );

		if ( array() !== $missing ) {
			return new WP_Error(
				'token_missing_ability',
				__( 'This token can’t send products and orders. In Reytd, create one that can.', 'reytd-reviews-for-woocommerce' )
			);
		}

		self::save(
			array(
				'token'        => defined( 'REYTD_API_TOKEN' ) ? '' : $token,
				'store'        => $store,
				'livemode'     => (bool) $response->livemode(),
				'connected_at' => time(),
				'problem'      => null,
			)
		);

		do_action( 'reytd_connected' );

		return true;
	}

	/**
	 * Forgets the token and stops every queued job. The token itself is revoked in Reytd.
	 */
	public static function disconnect(): void {
		delete_option( self::OPTION );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Jobs::GROUP );
		}

		do_action( 'reytd_disconnected' );
	}

	/**
	 * Reytd refused the token (401): nothing more is sent until the admin connects again.
	 */
	public static function mark_refused(): void {
		$stored = self::stored();

		if ( array() !== $stored ) {
			$stored['problem'] = __( 'Reytd no longer accepts the token. It may have been revoked: paste a new one to connect again.', 'reytd-reviews-for-woocommerce' );
			self::save( $stored );
		}
	}

	/**
	 * What the admin sees when Reytd won't connect.
	 */
	private static function refusal( int $status, string $code ): string {
		return match ( true ) {
			'unreachable' === $code => __( 'Couldn’t reach Reytd. Check that this site can make outgoing requests, then try again.', 'reytd-reviews-for-woocommerce' ),
			401 === $status         => __( 'Reytd didn’t accept this token. Copy it again from API tokens in Reytd.', 'reytd-reviews-for-woocommerce' ),
			429 === $status         => __( 'Reytd is busy. Wait a minute, then try again.', 'reytd-reviews-for-woocommerce' ),
			/* translators: %s: an error code from Reytd */
			default                 => sprintf( __( 'Reytd couldn’t connect (%s). Try again in a while.', 'reytd-reviews-for-woocommerce' ), $code ),
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @param array<string, mixed> $value
	 */
	private static function save( array $value ): void {
		// Not autoloaded: the token isn't needed on every page.
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $value, '', false );
		} else {
			update_option( self::OPTION, $value, false );
		}
	}
}
