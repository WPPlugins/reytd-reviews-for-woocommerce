<?php
/**
 * Sends a batch to one of Reytd's endpoints and reads what happened.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Reytd\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

final class Sender {

	/**
	 * @param string                           $path E.g. `products`.
	 * @param array<int, array<string, mixed>> $rows Sent as `{ "<path>": rows }`.
	 */
	public static function send( string $path, array $rows, int $attempt = 0 ): Sent {
		$client = Connection::can_send() ? Connection::client() : null;

		if ( null === $client ) {
			return new Sent( false, null, array(), 'not_connected' );
		}

		$response = $client->post( $path, array( $path => array_values( $rows ) ) );

		if ( 401 === $response->status ) {
			Connection::mark_refused();

			return new Sent( false, null, array(), 'unauthenticated', $response->error_message() );
		}

		if ( $response->is_temporary() ) {
			$wait = 429 === $response->status ? ( $response->retry_after ?? MINUTE_IN_SECONDS ) : MINUTE_IN_SECONDS * ( 2 ** $attempt );

			return new Sent( false, $wait, array(), $response->error_code(), $response->error_message() );
		}

		if ( ! $response->ok() ) {
			return new Sent( false, null, array(), $response->error_code(), $response->error_message() );
		}

		Log::sent();

		$failures = array();

		foreach ( (array) ( $response->data( 'summary' )['failures'] ?? array() ) as $failure ) {
			$failures[ (int) $failure['index'] ] = array(
				'code'    => (string) ( $failure['code'] ?? '' ),
				'message' => (string) ( $failure['message'] ?? '' ),
			) + ( isset( $failure['retry_after'] ) ? array( 'retry_after' => (string) $failure['retry_after'] ) : array() );
		}

		return new Sent( true, null, $failures );
	}
}
