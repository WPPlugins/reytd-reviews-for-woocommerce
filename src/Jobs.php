<?php
/**
 * Background jobs, through Action Scheduler.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Every call to Reytd runs as an Action Scheduler job in the `reytd` group, never in a shopper's
 * request. The jobs are listed under Tools › Scheduled Actions.
 */
final class Jobs {

	public const GROUP = 'reytd';

	/** Tries before a job counts as failed: about four hours of backoff. */
	public const MAX_ATTEMPTS = 8;

	/**
	 * Queues a job once: a job already waiting with the same arguments isn't queued twice.
	 *
	 * @param array<int, mixed> $args
	 */
	public static function enqueue( string $hook, array $args = array() ): void {
		as_enqueue_async_action( $hook, $args, self::GROUP, true );
	}

	/**
	 * Runs the job again later, with its attempt counted in its last argument. Returns false once
	 * it has had all its tries.
	 *
	 * @param array<int, mixed> $args    The job's arguments, without the attempt.
	 * @param int|null          $seconds How long to wait; by default 1, 2, 4 … minutes.
	 */
	public static function retry( string $hook, array $args, int $attempt, ?int $seconds = null ): bool {
		if ( $attempt + 1 >= self::MAX_ATTEMPTS ) {
			return false;
		}

		$seconds ??= MINUTE_IN_SECONDS * ( 2 ** $attempt );

		as_schedule_single_action( time() + max( $seconds, 1 ), $hook, array( ...$args, $attempt + 1 ), self::GROUP, true );

		return true;
	}

	/**
	 * How many of the plugin's jobs are waiting or have failed.
	 *
	 * @return array{pending: int, failed: int}
	 */
	public static function counts(): array {
		if ( ! \ActionScheduler::is_initialized() ) {
			return array(
				'pending' => 0,
				'failed'  => 0,
			);
		}

		$count = static fn ( string $status ): int => (int) \ActionScheduler::store()->query_actions(
			array(
				'group'  => self::GROUP,
				'status' => $status,
			),
			'count'
		);

		return array(
			'pending' => $count( \ActionScheduler_Store::STATUS_PENDING ),
			'failed'  => $count( \ActionScheduler_Store::STATUS_FAILED ),
		);
	}
}
