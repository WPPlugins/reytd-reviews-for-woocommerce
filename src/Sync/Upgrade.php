<?php
/**
 * What an update of the plugin does once.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;
use WC_Order;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the version that last ran. Before 1.1.0, a refund lowered the order's quantities in
 * Reytd; from 1.1.0 it's a return. So once, after updating from an older version, the orders Reytd
 * has with a refund are sent again in the background, in batches: their full quantities, then
 * their returns. It waits, flagged, until the shop can send, so a token problem or a disconnected
 * shop at the moment of the update doesn't lose it.
 */
final class Upgrade {

	public const VERSION_OPTION = 'reytd_version';

	/** The resend still to be queued. */
	public const PENDING_OPTION = 'reytd_resend_pending';

	public const RESEND_HOOK = 'reytd_resend_refunded';

	/** Refunds read per job. */
	private const BATCH = 50;

	public static function register(): void {
		add_action( self::RESEND_HOOK, array( self::class, 'resend' ), 10, 2 );
		// On init, once Action Scheduler can take jobs.
		add_action( 'init', array( self::class, 'check' ) );
	}

	/**
	 * Notices a new version, and queues the resend once the shop can send. A version before 1.1.0
	 * kept no version: such a site has orders the plugin sent (a new install has none).
	 */
	public static function check(): void {
		$before = get_option( self::VERSION_OPTION );

		if ( REYTD_WC_VERSION !== $before ) {
			update_option( self::VERSION_OPTION, REYTD_WC_VERSION );

			if ( is_string( $before ) ? version_compare( $before, '1.1.0', '<' ) : self::has_sent_orders() ) {
				update_option( self::PENDING_OPTION, 1, false );
			}
		}

		if ( get_option( self::PENDING_OPTION ) && Connection::can_send() ) {
			delete_option( self::PENDING_OPTION );
			Jobs::enqueue( self::RESEND_HOOK, array( 1 ) );
		}
	}

	/**
	 * One page of refunds: their orders that Reytd has are sent again, in batches like the first
	 * sync's, then the next page is queued. A batch Reytd can't take now is tried again later.
	 */
	public static function resend( int $page, int $attempt = 0 ): void {
		if ( ! Connection::can_send() ) {
			update_option( self::PENDING_OPTION, 1, false );

			return;
		}

		$refunds = wc_get_orders(
			array(
				'type'    => 'shop_order_refund',
				'limit'   => self::BATCH,
				'paged'   => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		$orders = array();

		foreach ( $refunds as $refund ) {
			$order = $refund instanceof WC_Order_Refund ? wc_get_order( $refund->get_parent_id() ) : null;

			if ( $order instanceof WC_Order && null !== Orders::own_meta( $order, Orders::HASH_META ) ) {
				$orders[ $order->get_id() ] = $order;
			}
		}

		foreach ( array_chunk( array_values( $orders ), Orders::BATCH ) as $batch ) {
			$wait = Orders::send_many( $batch, $attempt );

			if ( null !== $wait ) {
				if ( ! Jobs::retry( self::RESEND_HOOK, array( $page ), $attempt, $wait ) ) {
					Log::problem( __( 'Orders with refunds', 'reytd-reviews-for-woocommerce' ), 'gave_up', __( 'Reytd couldn’t be reached after several tries.', 'reytd-reviews-for-woocommerce' ) );
				}

				return;
			}
		}

		if ( count( $refunds ) === self::BATCH ) {
			Jobs::enqueue( self::RESEND_HOOK, array( $page + 1 ) );
		}
	}

	/**
	 * Whether the plugin has sent any order: a version before 1.1.0 ran here.
	 */
	private static function has_sent_orders(): bool {
		return array() !== wc_get_orders(
			array(
				'type'     => 'shop_order',
				'limit'    => 1,
				'return'   => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, after an update.
				'meta_key' => Orders::HASH_META,
			)
		);
	}
}
