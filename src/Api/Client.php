<?php
/**
 * Calls Reytd's API.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * A thin client over WordPress's HTTP API. Never called during a shopper's request: only from
 * background jobs and the admin's own actions.
 */
final class Client {

	public const DEFAULT_URL = 'https://reytd.com/api/v1';

	private const TIMEOUT = 10;

	public function __construct( private readonly string $token ) {}

	/**
	 * Where the API is: `REYTD_API_URL` in wp-config.php overrides it, e.g. for a local Reytd.
	 */
	public static function base_url(): string {
		$url = defined( 'REYTD_API_URL' ) ? (string) REYTD_API_URL : self::DEFAULT_URL;

		return untrailingslashit( (string) apply_filters( 'reytd_api_url', $url ) );
	}

	public function get( string $path ): Response {
		return $this->request( 'GET', $path );
	}

	/**
	 * @param array<string, mixed> $body
	 */
	public function post( string $path, array $body ): Response {
		return $this->request( 'POST', $path, $body );
	}

	/**
	 * @param array<string, mixed>|null $body
	 */
	private function request( string $method, string $path, ?array $body = null ): Response {
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->token,
				'Accept'        => 'application/json',
				'User-Agent'    => self::user_agent(),
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body );
		}

		$result = wp_safe_remote_request( self::base_url() . '/' . ltrim( $path, '/' ), $args );

		if ( is_wp_error( $result ) ) {
			return new Response( 0, array() );
		}

		$decoded     = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		$retry_after = wp_remote_retrieve_header( $result, 'retry-after' );

		return new Response(
			(int) wp_remote_retrieve_response_code( $result ),
			is_array( $decoded ) ? $decoded : array(),
			is_numeric( $retry_after ) ? (int) $retry_after : null,
		);
	}

	/**
	 * Tells Reytd's request log where calls come from.
	 */
	public static function user_agent(): string {
		return sprintf(
			'ReytdWooCommerce/%s (WordPress %s; WooCommerce %s)',
			REYTD_WC_VERSION,
			get_bloginfo( 'version' ),
			defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown'
		);
	}
}
