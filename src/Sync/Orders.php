<?php
/**
 * Sends the shop's orders, and their shipments, to Reytd.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * An order is first sent once it's paid or on hold, never as a checkout draft or an unpaid
 * order; after that, again on any change. Its shipments go right after it in the same job, since
 * Reytd needs the order before its fulfillments. Orders are read only through WooCommerce's CRUD,
 * so this works with HPOS on and off.
 *
 * What the plugin keeps on an order names the order it was written for (own_meta()), since
 * WooCommerce Subscriptions copies an order's meta to its renewals: a renewal mustn't look sent.
 */
final class Orders {

	public const HOOK = 'reytd_sync_order';

	/** Statuses that first send an order. */
	public const SENT_FROM = array( 'processing', 'on-hold', 'completed' );

	/** Statuses that count as cancelled in Reytd. */
	public const CANCELLED = array( 'cancelled', 'refunded', 'failed' );

	/** The customer's language at checkout. */
	public const LOCALE_META = '_reytd_locale';

	/** A hash of the order as last sent. */
	public const HASH_META = '_reytd_synced_hash';

	/** The fulfillments last sent, by external id, so one that's gone can be cancelled. */
	public const FULFILLMENTS_META = '_reytd_fulfillments';

	/** When the order was first seen cancelled. */
	public const CANCELLED_META = '_reytd_cancelled_at';

	/** Reytd refused the order as older than it takes: nothing about it is sent again. */
	public const TOO_OLD_META = '_reytd_too_old';

	/** Reytd's most orders, and fulfillments, in one call. */
	public const BATCH = 25;

	/** How long a follow-up waits when an order changes while its job is running. */
	private const FOLLOW_UP = 30;

	public static function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'remember_locale' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'remember_locale' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_update_order', array( self::class, 'changed' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'changed' ) );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	/**
	 * Saves the language the customer shopped in: WooCommerce keeps none on the order.
	 */
	public static function remember_locale( WC_Order $order ): void {
		$order->update_meta_data( self::LOCALE_META, determine_locale() );
	}

	public static function status_changed( int $order_id, string $from, string $to, WC_Order $order ): void {
		$cancelled     = in_array( $to, self::CANCELLED, true );
		$was_cancelled = null !== self::own_meta( $order, self::CANCELLED_META );

		if ( $cancelled !== $was_cancelled ) {
			$cancelled ? self::set_own_meta( $order, self::CANCELLED_META, gmdate( DATE_ATOM ) ) : $order->delete_meta_data( self::CANCELLED_META );
			$order->save_meta_data();
		}

		self::changed( $order_id );
	}

	public static function changed( int $order_id ): void {
		if ( ! Connection::can_send() ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! self::is_sent( $order ) ) {
			return;
		}

		// A job waiting for the order loads it when it runs, so one is enough (Jobs::enqueue() is
		// unique). One already running loaded it before this change: a follow-up sends it as it is now.
		$running = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $order_id ),
				'group'    => Jobs::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_RUNNING,
				'per_page' => 1,
			),
			'ids'
		);

		if ( array() !== $running ) {
			as_schedule_single_action( time() + self::FOLLOW_UP, self::HOOK, array( $order_id, 0 ), Jobs::GROUP, true );

			return;
		}

		Jobs::enqueue( self::HOOK, array( $order_id ) );
	}

	/**
	 * The job: sends one order and its shipments as they are now.
	 */
	public static function run( int $order_id, int $attempt = 0 ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! self::is_sent( $order ) ) {
			return;
		}

		$retry_in = self::send_many( array( $order ), $attempt );

		if ( null !== $retry_in && ! Jobs::retry( self::HOOK, array( $order_id ), $attempt, $retry_in ) ) {
			Log::problem( self::label( $order ), 'gave_up', __( 'Reytd couldn’t be reached after several tries.', 'reytd-reviews-for-woocommerce' ) );
		}
	}

	/**
	 * Sends orders, then the shipments of those Reytd saved. Returns how long to wait before
	 * sending them all again, or null when that's not needed. Forced, they're sent even unchanged.
	 *
	 * @param array<int, WC_Order> $orders At most BATCH.
	 */
	public static function send_many( array $orders, int $attempt = 0, bool $force = false ): ?int {
		$payloads = array();

		foreach ( $orders as $order ) {
			$payload = null === self::own_meta( $order, self::TOO_OLD_META ) ? self::payload( $order ) : null;

			if ( null !== $payload ) {
				$payloads[ $order->get_id() ] = array( $order, $payload );
			}
		}

		$changed = array_filter( $payloads, static fn ( array $pair ): bool => $force || self::hash( $pair[1] ) !== self::own_meta( $pair[0], self::HASH_META ) );
		$saved   = array_diff_key( $payloads, $changed );

		if ( array() !== $changed ) {
			$sent = Sender::send( 'orders', array_column( $changed, 1 ), $attempt );

			if ( ! $sent->delivered ) {
				return self::undelivered( array_column( $changed, 0 ), $sent );
			}

			$wait = null;

			foreach ( array_values( $changed ) as $index => [ $order, $payload ] ) {
				$failure = $sent->failure( $index );

				if ( null === $failure ) {
					self::set_own_meta( $order, self::HASH_META, self::hash( $payload ) );
					$order->save_meta_data();
					$saved[ $order->get_id() ] = array( $order, $payload );
				} elseif ( 'order_too_old' === $failure['code'] ) {
					// Older than Reytd takes: there's nothing to ask about, so it's left alone for good.
					self::set_own_meta( $order, self::TOO_OLD_META, 1 );
					$order->save_meta_data();
				} elseif ( 'order_limit_reached' === $failure['code'] ) {
					$wait = max( $wait ?? 0, isset( $failure['retry_after'] ) ? max( (int) strtotime( $failure['retry_after'] ) - time(), MINUTE_IN_SECONDS ) : HOUR_IN_SECONDS );
				} else {
					Log::problem( self::label( $order ), $failure['code'], $failure['message'] );
				}
			}

			if ( null !== $wait ) {
				return $wait;
			}
		}

		return self::send_shipments( array_column( $saved, 0 ), $attempt, $force );
	}

	/**
	 * Sends the shipments that changed, of orders Reytd has. One sent before and gone now (a
	 * tracking entry deleted, the order no longer completed) is cancelled first, so its items can
	 * ship in its replacement: Reytd refuses a second shipment of the same items.
	 *
	 * @param array<int, WC_Order> $orders
	 */
	private static function send_shipments( array $orders, int $attempt, bool $force ): ?int {
		$cancellations = array();
		$updates       = array();
		$current       = array();

		foreach ( $orders as $order ) {
			$before = (array) ( self::own_meta( $order, self::FULFILLMENTS_META ) ?? array() );
			$now    = array_column( Shipments::for_order( $order, self::quantities( $order ) ), null, 'external_id' );

			$current[ $order->get_id() ] = array( $order, $now );

			foreach ( array_diff_key( $before, $now ) as $gone ) {
				$cancellations[] = array( $order, array( 'cancelled_at' => gmdate( DATE_ATOM ) ) + $gone );
			}

			foreach ( $now as $id => $fulfillment ) {
				if ( $force || ( $before[ $id ] ?? null ) !== $fulfillment ) {
					$updates[] = array( $order, $fulfillment );
				}
			}
		}

		$failed = array();

		// Cancellations first, in calls of their own: their items must be free before the new ones.
		foreach ( array( $cancellations, $updates ) as $rows ) {
			foreach ( array_chunk( $rows, self::BATCH ) as $chunk ) {
				$sent = Sender::send( 'fulfillments', array_column( $chunk, 1 ), $attempt );

				if ( ! $sent->delivered ) {
					return self::undelivered( array_column( $current, 0 ), $sent );
				}

				foreach ( $chunk as $index => [ $order ] ) {
					$failure = $sent->failure( $index );

					if ( null === $failure ) {
						continue;
					}

					$failed[ $order->get_id() ] = true;

					if ( 'order_not_found' === $failure['code'] ) {
						// Reytd lost the order: forget it was sent, so the retry sends it first.
						$order->delete_meta_data( self::HASH_META );
						$order->save_meta_data();

						return Jobs::MAX_ATTEMPTS > $attempt + 1 ? MINUTE_IN_SECONDS : null;
					}

					Log::problem( self::label( $order ), $failure['code'], $failure['message'] );
				}
			}
		}

		foreach ( array_diff_key( $current, $failed ) as [ $order, $now ] ) {
			if ( self::own_meta( $order, self::FULFILLMENTS_META ) !== $now ) {
				array() === $now ? $order->delete_meta_data( self::FULFILLMENTS_META ) : self::set_own_meta( $order, self::FULFILLMENTS_META, $now );
				$order->save_meta_data();
			}
		}

		return null;
	}

	/**
	 * A batch that didn't go: the wait before trying again, or null after logging why it won't be.
	 *
	 * @param array<int, WC_Order> $orders
	 */
	private static function undelivered( array $orders, Sent $sent ): ?int {
		if ( null !== $sent->retry_in || $sent->is_connection_problem() ) {
			return $sent->retry_in;
		}

		foreach ( $orders as $order ) {
			Log::problem( self::label( $order ), $sent->code, $sent->message );
		}

		return null;
	}

	/**
	 * Whether the order goes to Reytd: once paid or on hold, and from then on whatever happens.
	 */
	public static function is_sent( WC_Order $order ): bool {
		return null !== self::own_meta( $order, self::HASH_META ) || $order->has_status( self::SENT_FROM );
	}

	/**
	 * What Reytd gets for an order, or null when there's nothing it could ask about.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function payload( WC_Order $order ): ?array {
		$email = $order->get_billing_email();
		$items = array();

		foreach ( self::quantities( $order ) as $item_id => $quantity ) {
			$item    = $order->get_item( $item_id );
			$product = $item instanceof WC_Order_Item_Product ? wc_get_product( $item->get_product_id() ) : null;

			$items[] = array(
				'external_id' => (string) $item_id,
				'quantity'    => $quantity,
				'product'     => array(
					'external_id' => (string) $item->get_product_id(),
					'name'        => mb_substr( wp_strip_all_tags( $product ? $product->get_name() : $item->get_name() ), 0, 255 ),
					'sku'         => $product && '' !== $product->get_sku() ? $product->get_sku() : null,
				),
			);
		}

		if ( '' === $email || array() === $items || ! $order->get_date_created() ) {
			return null;
		}

		return array(
			'external_id'  => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(),
			'placed_at'    => $order->get_date_created()->format( DATE_ATOM ),
			'cancelled_at' => self::own_meta( $order, self::CANCELLED_META ),
			'customer'     => array(
				'email'      => $email,
				'first_name' => '' === $order->get_billing_first_name() ? null : $order->get_billing_first_name(),
				'last_name'  => '' === $order->get_billing_last_name() ? null : $order->get_billing_last_name(),
				'locale'     => self::locale( $order ),
			),
			'line_items'   => $items,
		);
	}

	/**
	 * Each product item still ordered: its quantity less what was refunded, so a refunded item
	 * gets 0 and isn't asked about. Items of deleted products are left out: nobody can open them.
	 *
	 * @return array<int, int> By order item id.
	 */
	public static function quantities( WC_Order $order ): array {
		$quantities = array();

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( $item instanceof WC_Order_Item_Product && $item->get_product_id() > 0 ) {
				$quantities[ (int) $item_id ] = max( 0, (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( (int) $item_id ) );
			}
		}

		return $quantities;
	}

	/**
	 * The customer's language: as saved at checkout, then a registered customer's own, then the
	 * site's. Reytd takes `sv` or `sv-SE`.
	 */
	public static function locale( WC_Order $order ): string {
		$locale = (string) $order->get_meta( self::LOCALE_META );

		if ( '' === $locale && $order->get_customer_id() ) {
			$locale = get_user_locale( $order->get_customer_id() );
		}

		if ( '' === $locale ) {
			$locale = get_locale();
		}

		return str_replace( '_', '-', $locale );
	}

	/**
	 * A value the plugin kept on this order, or null when there's none, or it was copied from
	 * another order (a subscription's renewal).
	 *
	 * @return mixed
	 */
	public static function own_meta( WC_Order $order, string $key ) {
		$kept = $order->get_meta( $key );

		return is_array( $kept ) && ( $kept['order'] ?? null ) === $order->get_id() ? ( $kept['value'] ?? null ) : null;
	}

	/**
	 * Keeps a value on the order, naming the order; saved with the order's meta.
	 *
	 * @param mixed $value
	 */
	private static function set_own_meta( WC_Order $order, string $key, $value ): void {
		$order->update_meta_data(
			$key,
			array(
				'order' => $order->get_id(),
				'value' => $value,
			)
		);
	}

	private static function label( WC_Order $order ): string {
		/* translators: %s: an order number */
		return sprintf( __( 'Order #%s', 'reytd-reviews-for-woocommerce' ), $order->get_order_number() );
	}

	/**
	 * @param mixed $payload
	 */
	private static function hash( $payload ): string {
		return md5( (string) wp_json_encode( $payload ) );
	}
}
