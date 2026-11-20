<?php
/**
 * The result of sending a batch to Reytd.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

defined( 'ABSPATH' ) || exit;

final class Sent {

	/**
	 * @param bool                                                                  $delivered Reytd took the batch; its rows may still have failed.
	 * @param int|null                                                              $retry_in  Seconds to wait before sending it all again, when it should be.
	 * @param array<int, array{code: string, message: string, retry_after?: string}> $failures  Rows Reytd didn't save, by their index in the batch.
	 * @param string                                                                $code      Why the batch wasn't delivered.
	 * @param string                                                                $message
	 */
	public function __construct(
		public readonly bool $delivered,
		public readonly ?int $retry_in = null,
		public readonly array $failures = array(),
		public readonly string $code = '',
		public readonly string $message = '',
	) {}

	public function is_connection_problem(): bool {
		return in_array( $this->code, array( 'not_connected', 'unauthenticated' ), true );
	}

	/**
	 * @return array{code: string, message: string, retry_after?: string}|null
	 */
	public function failure( int $index ): ?array {
		return $this->failures[ $index ] ?? null;
	}
}
