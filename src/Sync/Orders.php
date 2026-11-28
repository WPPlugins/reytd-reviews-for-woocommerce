<?php
/**
 * Sends the shop's orders, their shipments and their returns, to Reytd.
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
 * order; after that, again on any change. Its shipments, then its returns (its refunds, Returns),
 * go right after it in the same job, since Reytd needs the order before them. When in doubt, the
 * customer isn't asked: a return Reytd refuses cancels the order's review request. Orders are read only through WooCommerce's CRUD,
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

	/** The returns last sent, by external id, so one whose refund was deleted can be cancelled. */
	public const RETURNS_META = '_reytd_returns';

	/**
	 * When Reytd refused one of the order's returns: the order is sent cancelled from then on, so
	 * nobody is asked about something they may have sent back, and its returns aren't sent again.
	 */
	public const RETURN_REFUSED_META = '_reytd_return_refused';

	/**
	 * Kept as the order's hash when Reytd lost the order: it's sent again, and still counts as
	 * sent (is_sent()) when its status alone wouldn't, a cancelled or refunded order.
	 */
	private const LOST = 'lost';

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
		add_action( 'woocommerce_refund_deleted', array( self::class, 'refund_deleted' ), 10, 2 );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
		add_action( Returns::HOOK, array( Returns::class, 'from_developer' ), 10, 5 );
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

	/**
	 * A refund deleted in the admin. One deleted by code fires only a hook that no longer knows its
	 * order; its return is cancelled with the order's next change, and until then its items stay
	 * returned, the safe side (they aren't asked about).
	 *
	 * @param int $refund_id The refund that's gone.
	 * @param int $order_id  Its order.
	 */
	public static function refund_deleted( $refund_id, $order_id ): void {
		self::changed( (int) $order_id );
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
	 * The job: sends one order, its shipments and its returns as they are now.
	 */
	public static function run( int $order_id, int $attempt = 0 ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! self::is_sent( $order ) ) {
			return;
		}

		$retry_in = self::send_many( array( $order ), $attempt );

		if ( null !== $retry_in && ! Jobs::retry( self::HOOK, array( $order_id ), $attempt, $retry_in ) ) {
			self::give_up( $order );
		}
	}

	/**
	 * Sends orders, then the shipments and returns of those Reytd saved. Returns how long to wait before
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

		$wait = self::send_shipments( array_column( $saved, 0 ), $attempt, $force );

		return null !== $wait ? $wait : self::send_returns( array_column( $saved, 0 ), $attempt, $force );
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
						// Reytd lost the order: the retry sends it first.
						self::set_own_meta( $order, self::HASH_META, self::LOST );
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
	 * Sends the returns that changed, of orders Reytd has. One sent before whose refund is gone is
	 * cancelled first, so its items count as kept again; if Reytd won't, they stay returned (the
	 * safe side) and it's logged. When in doubt, don't ask: a new return Reytd refuses, or one that
	 * can't be sent and won't be retried, cancels its order's review request. Reytd losing the
	 * order sends it again first.
	 *
	 * @param array<int, WC_Order> $orders
	 */
	private static function send_returns( array $orders, int $attempt, bool $force ): ?int {
		$cancellations = array();
		$updates       = array();
		$current       = array();

		foreach ( $orders as $order ) {
			if ( null !== self::own_meta( $order, self::RETURN_REFUSED_META ) ) {
				continue;
			}

			$before = (array) ( self::own_meta( $order, self::RETURNS_META ) ?? array() );
			$now    = self::returns( $order );

			$current[ $order->get_id() ] = array( $order, $now );

			foreach ( array_diff_key( $before, $now ) as $gone ) {
				$cancellations[] = array( $order, array( 'cancelled_at' => gmdate( DATE_ATOM ) ) + $gone );
			}

			foreach ( $now as $id => $return ) {
				if ( $force || ( $before[ $id ] ?? null ) !== $return ) {
					$updates[] = array( $order, $return );
				}
			}
		}

		$failed  = array();
		$refused = array();
		$lost    = false;

		// Cancellations first, in calls of their own: their items count as kept before the new ones.
		foreach ( array(
			'cancellations' => $cancellations,
			'updates'       => $updates,
		) as $kind => $rows ) {
			foreach ( array_chunk( $rows, self::BATCH ) as $chunk ) {
				$sent = Sender::send( 'returns', array_column( $chunk, 1 ), $attempt );

				if ( ! $sent->delivered ) {
					if ( null !== $sent->retry_in ) {
						return $sent->retry_in;
					}

					if ( $sent->is_connection_problem() ) {
						// Not connected any more: flagged, so they're sent cancelled once it is again.
						foreach ( self::with_new_returns( $current ) as $order ) {
							self::set_own_meta( $order, self::RETURN_REFUSED_META, gmdate( DATE_ATOM ) );
							$order->save_meta_data();
						}

						return null;
					}

					// Refused as a whole and not to be retried: none of these orders is asked about.
					foreach ( self::with_new_returns( $current ) as $id => $order ) {
						$refused[ $id ] = array(
							$order,
							array(
								'code'    => $sent->code,
								'message' => $sent->message,
							),
						);
					}

					return self::cancel_refused( $refused, $attempt );
				}

				foreach ( $chunk as $index => [ $order ] ) {
					$failure = $sent->failure( $index );

					if ( null === $failure ) {
						continue;
					}

					if ( 'order_not_found' === $failure['code'] ) {
						$failed[ $order->get_id() ] = true;
						$lost                       = true;
						self::set_own_meta( $order, self::HASH_META, self::LOST );
						$order->save_meta_data();
					} elseif ( 'cancellations' === $kind ) {
						// Its items stay returned, the safe side: remembered as done, so it isn't tried again.
						Log::problem(
							self::label( $order ),
							$failure['code'],
							/* translators: %s: Reytd's explanation */
							sprintf( __( 'Reytd didn’t take back a return whose refund was deleted, so its products still won’t be asked about: %s', 'reytd-reviews-for-woocommerce' ), $failure['message'] )
						);
					} else {
						$failed[ $order->get_id() ]  = true;
						$refused[ $order->get_id() ] = array( $order, $failure );
					}
				}
			}
		}

		foreach ( array_diff_key( $current, $failed ) as [ $order, $now ] ) {
			if ( self::own_meta( $order, self::RETURNS_META ) !== $now ) {
				array() === $now ? $order->delete_meta_data( self::RETURNS_META ) : self::set_own_meta( $order, self::RETURNS_META, $now );
				$order->save_meta_data();
			}
		}

		$wait = array() === $refused ? null : self::cancel_refused( $refused, $attempt );

		if ( $lost && Jobs::MAX_ATTEMPTS > $attempt + 1 ) {
			$wait = min( $wait ?? MINUTE_IN_SECONDS, MINUTE_IN_SECONDS );
		}

		return $wait;
	}

	/**
	 * The order's returns now, by external id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function returns( WC_Order $order ): array {
		return array_column( Returns::for_order( $order, self::quantities( $order ) ), null, 'external_id' );
	}

	/**
	 * The orders among these with a return Reytd doesn't have yet.
	 *
	 * @param array<int, array{0: WC_Order, 1: array<string, mixed>}> $current By order id: the order and its returns now.
	 * @return array<int, WC_Order>
	 */
	private static function with_new_returns( array $current ): array {
		$orders = array();

		foreach ( $current as $id => [ $order, $now ] ) {
			$before = (array) ( self::own_meta( $order, self::RETURNS_META ) ?? array() );

			if ( array() !== array_filter( $now, static fn ( array $row, string $key ): bool => ( $before[ $key ] ?? null ) !== $row, ARRAY_FILTER_USE_BOTH ) ) {
				$orders[ $id ] = $order;
			}
		}

		return $orders;
	}

	/**
	 * Orders with a return that couldn't be sent: each is sent again as cancelled, so its customer
	 * isn't asked about something they may have sent back, and why is shown on the status page.
	 *
	 * @param array<int, array{0: WC_Order, 1: array{code: string, message: string}}> $refused
	 */
	private static function cancel_refused( array $refused, int $attempt ): ?int {
		$payloads = array();

		foreach ( $refused as [ $order, $failure ] ) {
			Log::problem(
				self::label( $order ),
				$failure['code'],
				/* translators: %s: Reytd's explanation */
				sprintf( __( 'A return couldn’t be sent to Reytd, so the order’s review request is cancelled: %s', 'reytd-reviews-for-woocommerce' ), $failure['message'] )
			);

			self::set_own_meta( $order, self::RETURN_REFUSED_META, gmdate( DATE_ATOM ) );
			$order->save_meta_data();

			$payload = self::payload( $order );

			if ( null !== $payload ) {
				$payloads[] = array( $order, $payload );
			}
		}

		if ( array() === $payloads ) {
			return null;
		}

		$sent = Sender::send( 'orders', array_column( $payloads, 1 ), $attempt );

		if ( ! $sent->delivered ) {
			// The flag is kept, so the retry sends them cancelled.
			return self::undelivered( array_column( $payloads, 0 ), $sent );
		}

		foreach ( $payloads as $index => [ $order, $payload ] ) {
			$failure = $sent->failure( $index );

			if ( null === $failure ) {
				self::set_own_meta( $order, self::HASH_META, self::hash( $payload ) );
				$order->save_meta_data();
			} else {
				Log::problem( self::label( $order ), $failure['code'], $failure['message'] );
			}
		}

		return null;
	}

	/**
	 * Gives up on an order: one with a return Reytd doesn't have yet is flagged as if refused, so
	 * it's sent cancelled once Reytd answers again (one more try in an hour, or a follow-up already
	 * waiting for it), rather than its
	 * customer asked about something they may have sent back.
	 */
	private static function give_up( WC_Order $order ): void {
		Log::problem( self::label( $order ), 'gave_up', __( 'Reytd couldn’t be reached after several tries.', 'reytd-reviews-for-woocommerce' ) );

		if ( null !== self::own_meta( $order, self::RETURN_REFUSED_META ) || array() === self::with_new_returns( array( $order->get_id() => array( $order, self::returns( $order ) ) ) ) ) {
			return;
		}

		self::set_own_meta( $order, self::RETURN_REFUSED_META, gmdate( DATE_ATOM ) );
		$order->save_meta_data();
		as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK, array( $order->get_id(), 0 ), Jobs::GROUP, true );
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
	 * Reytd lost the order, so it's being sent again.
	 */
	public static function is_lost( WC_Order $order ): bool {
		return self::LOST === self::own_meta( $order, self::HASH_META );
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
			'cancelled_at' => self::own_meta( $order, self::CANCELLED_META ) ?? self::own_meta( $order, self::RETURN_REFUSED_META ),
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
	 * Each product item and the quantity ordered. Refunds don't lower it: refunded items are sent
	 * as returns (Returns). Items of deleted products are left out: nobody can open them.
	 *
	 * @return array<int, int> By order item id.
	 */
	public static function quantities( WC_Order $order ): array {
		$quantities = array();

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( $item instanceof WC_Order_Item_Product && $item->get_product_id() > 0 ) {
				$quantities[ (int) $item_id ] = max( 0, (int) $item->get_quantity() );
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
	public static function set_own_meta( WC_Order $order, string $key, $value ): void {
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
