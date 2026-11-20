<?php
/**
 * A response from Reytd's API.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Reytd answers every call in one envelope: { success, data, errors: { code, message, fields }, meta }.
 * A call that never got an answer (a timeout, DNS) has status 0 and the code `unreachable`.
 */
final class Response {

	/**
	 * @param int                  $status      The HTTP status, 0 when Reytd wasn't reached.
	 * @param array<string, mixed> $body        The decoded envelope, empty when there was none.
	 * @param int|null             $retry_after Seconds to wait, from the `Retry-After` header.
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $body,
		public readonly ?int $retry_after = null,
	) {}

	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300 && true === ( $this->body['success'] ?? false );
	}

	/**
	 * The envelope's `data`, or one key of it.
	 */
	public function data( ?string $key = null ): mixed {
		$data = $this->body['data'] ?? null;

		return null === $key ? $data : ( is_array( $data ) ? ( $data[ $key ] ?? null ) : null );
	}

	public function error_code(): string {
		if ( 0 === $this->status ) {
			return 'unreachable';
		}

		return (string) ( $this->body['errors']['code'] ?? 'http_' . $this->status );
	}

	public function error_message(): string {
		return (string) ( $this->body['errors']['message'] ?? '' );
	}

	public function livemode(): ?bool {
		$livemode = $this->body['meta']['livemode'] ?? null;

		return is_bool( $livemode ) ? $livemode : null;
	}

	/**
	 * Worth trying again later: Reytd wasn't reached, was busy, or failed.
	 */
	public function is_temporary(): bool {
		return 0 === $this->status || 429 === $this->status || $this->status >= 500;
	}
}
