<?php
/**
 * What the status page shows: the last successful send, and recent problems.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

defined( 'ABSPATH' ) || exit;

final class Log {

	private const OPTION = 'reytd_sync_log';

	/** Problems kept for the status page. */
	private const KEPT = 20;

	public static function sent(): void {
		$log              = self::read();
		$log['last_sent'] = time();
		self::write( $log );
	}

	/**
	 * Records something that couldn't be sent and won't be retried, for the status page and
	 * WooCommerce's log (WooCommerce › Status › Logs, source `reytd`).
	 *
	 * @param string $what    E.g. "Order #1042" or "Product 15".
	 * @param string $code    Reytd's error code, e.g. `invalid`.
	 * @param string $message Reytd's explanation.
	 */
	public static function problem( string $what, string $code, string $message ): void {
		$log             = self::read();
		$log['problems'] = array_slice(
			array(
				array(
					'at'      => time(),
					'what'    => $what,
					'code'    => $code,
					'message' => $message,
				),
				...( $log['problems'] ?? array() ),
			),
			0,
			self::KEPT
		);
		self::write( $log );

		wc_get_logger()->warning( sprintf( '%s wasn’t sent: %s (%s)', $what, $message, $code ), array( 'source' => 'reytd' ) );
	}

	public static function last_sent(): ?int {
		$last = self::read()['last_sent'] ?? null;

		return is_int( $last ) ? $last : null;
	}

	/**
	 * @return array<int, array{at: int, what: string, code: string, message: string}>
	 */
	public static function problems(): array {
		return self::read()['problems'] ?? array();
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function read(): array {
		$log = get_option( self::OPTION, array() );

		return is_array( $log ) ? $log : array();
	}

	/**
	 * @param array<string, mixed> $log
	 */
	private static function write( array $log ): void {
		update_option( self::OPTION, $log, false );
	}
}
