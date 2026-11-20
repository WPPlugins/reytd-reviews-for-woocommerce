<?php
/**
 * The first sync: every published product, and the last 30 days' orders.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Runs page by page, one job per page, each queueing the next: products first, then orders, so
 * Reytd knows the products before their orders. Everything is sent even if it was sent before,
 * since the store may be a new one. Reytd refuses new orders older than 30 days, so further back
 * would be wasted; and connecting never emails old customers, since a review request only starts
 * for shipments after the store's review requests went live.
 *
 * The orders to send are listed once, when they start: paging through a query instead would
 * skip orders whenever earlier ones leave it between pages (cancelled, or older than 30 days).
 */
final class Backfill {

	public const PRODUCTS_HOOK = 'reytd_backfill_products';
	public const ORDERS_HOOK   = 'reytd_backfill_orders';

	private const OPTION = 'reytd_backfill';

	/** The ids of the orders the first sync still has to send. */
	private const ORDER_IDS_OPTION = 'reytd_backfill_order_ids';

	/** Products a page: Reytd takes 250 a call, fewer keeps each job short. */
	private const PRODUCTS_PAGE = 100;

	private const ORDER_DAYS = 30;

	public static function register(): void {
		add_action( 'reytd_connected', array( self::class, 'start' ) );
		add_action( 'reytd_disconnected', array( self::class, 'forget' ) );
		add_action( self::PRODUCTS_HOOK, array( self::class, 'products' ), 10, 2 );
		add_action( self::ORDERS_HOOK, array( self::class, 'orders' ), 10, 1 );
	}

	public static function start(): void {
		self::start_products();
		self::start_orders();
	}

	public static function start_products(): void {
		self::save(
			'products',
			array(
				'state'   => 'running',
				'sent'    => 0,
				'started' => time(),
			)
		);
		Jobs::enqueue( self::PRODUCTS_HOOK, array( 1 ) );
	}

	/**
	 * Lists the orders to send, and starts sending them once the products are done.
	 */
	public static function start_orders(): void {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => Orders::SENT_FROM,
				'date_created' => '>' . ( time() - self::ORDER_DAYS * DAY_IN_SECONDS ),
				'limit'        => -1,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'return'       => 'ids',
			)
		);

		update_option( self::ORDER_IDS_OPTION, array_map( 'intval', $ids ), false );
		self::save(
			'orders',
			array(
				'state'   => 'running',
				'sent'    => 0,
				'total'   => count( $ids ),
				'started' => time(),
			)
		);

		if ( 'running' !== ( self::status()['products']['state'] ?? '' ) ) {
			Jobs::enqueue( self::ORDERS_HOOK, array( 0 ) );
		}
	}

	public static function products( int $page, int $attempt = 0 ): void {
		if ( self::stopped( 'products' ) ) {
			return;
		}

		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => self::PRODUCTS_PAGE,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		$sent = Products::send_many( $products, true, $attempt );

		if ( ! $sent->delivered && self::retried( self::PRODUCTS_HOOK, array( $page ), $attempt, $sent->retry_in, $sent->is_connection_problem(), 'products' ) ) {
			return;
		}

		self::count( 'products', count( array_filter( $products, static fn ( $product ): bool => null !== Products::payload( $product ) ) ) );

		if ( count( $products ) === self::PRODUCTS_PAGE ) {
			Jobs::enqueue( self::PRODUCTS_HOOK, array( $page + 1 ) );

			return;
		}

		self::finish( 'products' );
	}

	/**
	 * Sends the next orders on the list. The attempt is the job's only argument: the list says
	 * where it is.
	 */
	public static function orders( int $attempt = 0 ): void {
		if ( self::stopped( 'orders' ) ) {
			return;
		}

		$ids    = (array) get_option( self::ORDER_IDS_OPTION, array() );
		$orders = array_values( array_filter( array_map( 'wc_get_order', array_slice( $ids, 0, Orders::BATCH ) ), static fn ( $order ): bool => $order instanceof \WC_Order ) );

		$retry_in = array() === $orders ? null : Orders::send_many( $orders, $attempt, true );

		if ( ( null !== $retry_in || ! Connection::can_send() ) && self::retried( self::ORDERS_HOOK, array(), $attempt, $retry_in, ! Connection::can_send(), 'orders' ) ) {
			return;
		}

		self::count( 'orders', count( array_filter( $orders, static fn ( $order ): bool => null !== Orders::payload( $order ) ) ) );

		$rest = array_slice( $ids, Orders::BATCH );
		update_option( self::ORDER_IDS_OPTION, $rest, false );

		if ( array() !== $rest ) {
			Jobs::enqueue( self::ORDERS_HOOK, array( 0 ) );

			return;
		}

		delete_option( self::ORDER_IDS_OPTION );
		self::finish( 'orders' );
	}

	/**
	 * Each part's progress: state (running, done or failed), how many were sent, and when it
	 * started and finished.
	 *
	 * @return array{products?: array<string, mixed>, orders?: array<string, mixed>}
	 */
	public static function status(): array {
		$status = get_option( self::OPTION, array() );

		return is_array( $status ) ? $status : array();
	}

	/**
	 * Which parts are under way: a job of theirs waiting or running, and orders waiting for the
	 * products while those are. A part can say "running" without one when its job died (a fatal
	 * error, a timeout).
	 *
	 * @return array{products: bool, orders: bool}
	 */
	public static function sending(): array {
		if ( ! Connection::can_send() ) {
			return array(
				'products' => false,
				'orders'   => false,
			);
		}

		$products = as_has_scheduled_action( self::PRODUCTS_HOOK, null, Jobs::GROUP );

		return array(
			'products' => $products,
			'orders'   => as_has_scheduled_action( self::ORDERS_HOOK, null, Jobs::GROUP )
				|| ( $products && 'running' === ( self::status()['orders']['state'] ?? '' ) ),
		);
	}

	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( self::ORDER_IDS_OPTION );
	}

	/**
	 * Tries the page again later; once out of tries, or with the connection gone, the part stops.
	 * Returns whether the page is done with for now.
	 *
	 * @param array<int, int> $args The job's arguments, without the attempt.
	 */
	private static function retried( string $hook, array $args, int $attempt, ?int $retry_in, bool $connection_lost, string $part ): bool {
		if ( null !== $retry_in && ! $connection_lost && Jobs::retry( $hook, $args, $attempt, $retry_in ) ) {
			return true;
		}

		if ( $connection_lost || null !== $retry_in ) {
			self::fail( $part );

			return true;
		}

		// Refused for good: logged per record, and the sync goes on with the next page.
		return false;
	}

	/**
	 * Whether the part can't go on: the connection was lost (the token refused, or disconnected).
	 */
	private static function stopped( string $part ): bool {
		if ( Connection::can_send() ) {
			return false;
		}

		self::fail( $part );

		return true;
	}

	/**
	 * The part stopped. Orders still go when products fail: Reytd makes an order's products
	 * from the order itself.
	 */
	private static function fail( string $part ): void {
		if ( ! isset( self::status()[ $part ] ) ) {
			return;
		}

		self::save( $part, array( 'state' => 'failed' ) + self::status()[ $part ] );

		if ( 'products' === $part ) {
			self::start_waiting_orders();
		}
	}

	private static function count( string $part, int $sent ): void {
		$status         = self::status()[ $part ] ?? array();
		$status['sent'] = (int) ( $status['sent'] ?? 0 ) + $sent;
		self::save( $part, $status );
	}

	private static function finish( string $part ): void {
		if ( ! isset( self::status()[ $part ] ) ) {
			return;
		}

		self::save(
			$part,
			array(
				'state'    => 'done',
				'finished' => time(),
			) + self::status()[ $part ]
		);

		if ( 'products' === $part ) {
			self::start_waiting_orders();
		}
	}

	/**
	 * Orders waiting for the products start once those are done, or have failed; they fail too
	 * when the products stopped because the connection was lost.
	 */
	private static function start_waiting_orders(): void {
		if ( 'running' !== ( self::status()['orders']['state'] ?? '' ) ) {
			return;
		}

		if ( Connection::can_send() ) {
			Jobs::enqueue( self::ORDERS_HOOK, array( 0 ) );
		} else {
			self::fail( 'orders' );
		}
	}

	/**
	 * @param array<string, mixed> $value
	 */
	private static function save( string $part, array $value ): void {
		$status          = self::status();
		$status[ $part ] = $value;
		update_option( self::OPTION, $status, false );
	}
}
