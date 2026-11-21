<?php
/**
 * An order's refunds, as Reytd's returns.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use WC_Order;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Only WooCommerce's own refunds count, never a returns extension's data, so any extension that
 * pays the customer back through a refund is covered. When in doubt, don't ask: every refunded
 * product item is a return, whether the order had shipped or not (Reytd doesn't ask about an item
 * returned before it shipped either), and also when the customer kept it, since WooCommerce
 * can't tell. A product line's money refunded without a quantity counts as the whole line. A
 * refund of an amount only, or of shipping or a fee, lists no product item and isn't a return.
 *
 * A developer can send returns of their own (a warehouse system, a less common returns extension)
 * with an action, queued like the plugin's own:
 *
 *     do_action( 'reytd_send_return', $order_id, 'rma-1042', '2026-11-21 14:00', array( $item_id => 1 ) );
 *     // later, if it's withdrawn: the same, with its cancelled date as a fifth argument.
 */
final class Returns {

	/** Before a refund's id, as a return's own id. */
	public const PREFIX = 'refund-';

	/** Before a developer's own id for a return, so it can never clash with a refund's. */
	public const CUSTOM_PREFIX = 'custom-';

	/** The action a developer sends a return with. */
	public const HOOK = 'reytd_send_return';

	/** A developer's returns, by their own id, kept on the order. */
	public const CUSTOM_META = '_reytd_custom_returns';

	/**
	 * @param array<int, int> $quantities What was ordered, by order item id (Orders::quantities()).
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_order( WC_Order $order, array $quantities ): array {
		$left    = $quantities;
		$returns = array();
		$refunds = array_filter( $order->get_refunds(), static fn ( $refund ): bool => $refund instanceof WC_Order_Refund );

		// Oldest first, so a later refund can only take what the earlier ones left.
		usort( $refunds, static fn ( WC_Order_Refund $a, WC_Order_Refund $b ): int => $a->get_id() <=> $b->get_id() );

		foreach ( $refunds as $refund ) {
			$items = array();

			foreach ( $refund->get_items( 'line_item' ) as $refunded ) {
				$item_id = (int) $refunded->get_meta( '_refunded_item_id' );

				if ( ! isset( $left[ $item_id ] ) || $left[ $item_id ] < 1 ) {
					continue;
				}

				$quantity = abs( (int) $refunded->get_quantity() );

				// Its money refunded without saying how many: the whole line counts as returned.
				if ( 0 === $quantity && ( 0.0 !== (float) $refunded->get_total() || 0.0 !== (float) $refunded->get_total_tax() ) ) {
					$quantity = $left[ $item_id ];
				}

				$quantity = min( $quantity, $left[ $item_id ] );

				if ( $quantity > 0 ) {
					$items[ $item_id ] = ( $items[ $item_id ] ?? 0 ) + $quantity;
					$left[ $item_id ] -= $quantity;
				}
			}

			if ( array() !== $items ) {
				$returns[] = self::from_refund( $order, $refund, $items );
			}
		}

		foreach ( (array) ( Orders::own_meta( $order, self::CUSTOM_META ) ?? array() ) as $id => $custom ) {
			$cancelled = $custom['cancelled_at'] ?? null;
			$items     = array();

			foreach ( (array) $custom['items'] as $item_id => $quantity ) {
				// An item no longer in the order (its product deleted) is left out; a cancelled return
				// gives nothing back, so it takes nothing, others only what's left.
				if ( ! isset( $left[ $item_id ] ) ) {
					continue;
				}

				$quantity = null === $cancelled ? min( (int) $quantity, $left[ $item_id ] ) : (int) $quantity;

				if ( $quantity > 0 ) {
					$items[ (int) $item_id ] = $quantity;
					$left[ $item_id ]       -= null === $cancelled ? $quantity : 0;
				}
			}

			if ( array() !== $items ) {
				$returns[] = self::row( $order, self::CUSTOM_PREFIX . $id, (string) $custom['returned_at'], $items ) + ( null === $cancelled ? array() : array( 'cancelled_at' => $cancelled ) );
			}
		}

		return $returns;
	}

	/**
	 * The developer's action: checks the return and keeps it on its order, which is then sent as any
	 * change is. A return that doesn't add up is left out, and why is shown on the status page.
	 *
	 * @param mixed $order_id     The order, or its id.
	 * @param mixed $return_id    The return's own id: letters, digits, dots, dashes and underscores.
	 * @param mixed $returned_at  When it was returned or asked for, in the shop's timezone unless it says.
	 * @param mixed $items        Quantities by the order's item id.
	 * @param mixed $cancelled_at When it was withdrawn or declined, or null.
	 */
	public static function from_developer( $order_id, $return_id = '', $returned_at = '', $items = array(), $cancelled_at = null ): void {
		$order = wc_get_order( $order_id instanceof WC_Order ? $order_id->get_id() : (int) $order_id );

		if ( ! $order instanceof WC_Order ) {
			Log::problem(
				/* translators: %s: what was passed as the order */
				sprintf( __( 'Order %s', 'reytd-reviews-for-woocommerce' ), is_scalar( $order_id ) ? (string) $order_id : '?' ),
				'invalid_return',
				__( 'A return sent with reytd_send_return names an order that doesn’t exist.', 'reytd-reviews-for-woocommerce' )
			);

			return;
		}

		$problem = self::check_custom( $order, $return_id, $returned_at, $items, $cancelled_at );

		if ( null !== $problem ) {
			/* translators: %s: an order number */
			Log::problem( sprintf( __( 'Order #%s', 'reytd-reviews-for-woocommerce' ), $order->get_order_number() ), 'invalid_return', $problem );

			return;
		}

		$customs                        = (array) ( Orders::own_meta( $order, self::CUSTOM_META ) ?? array() );
		$customs[ (string) $return_id ] = array(
			'returned_at'  => self::date( $returned_at ),
			'items'        => array_map( 'intval', (array) $items ),
			'cancelled_at' => null === $cancelled_at ? null : self::date( $cancelled_at ),
		);

		Orders::set_own_meta( $order, self::CUSTOM_META, $customs );
		$order->save_meta_data();
		Orders::changed( $order->get_id() );
	}

	/**
	 * A developer's date in UTC, read in the shop's timezone unless it names its own, or null when
	 * it can't be read.
	 *
	 * @param mixed $value
	 */
	private static function date( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		try {
			$date = new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( DATE_ATOM );
	}

	/**
	 * What's wrong with a developer's return, or null.
	 *
	 * @param mixed $return_id
	 * @param mixed $returned_at
	 * @param mixed $items
	 * @param mixed $cancelled_at
	 */
	private static function check_custom( WC_Order $order, $return_id, $returned_at, $items, $cancelled_at ): ?string {
		$products = Orders::quantities( $order );

		if ( ! is_string( $return_id ) || ! preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $return_id ) ) {
			return __( 'A return sent with reytd_send_return needs its own id: up to 100 letters, digits, dots, dashes or underscores.', 'reytd-reviews-for-woocommerce' );
		}

		if ( null === self::date( $returned_at ) || ( null !== $cancelled_at && null === self::date( $cancelled_at ) ) ) {
			return __( 'A return sent with reytd_send_return needs dates a computer can read, such as 2026-11-21 14:00.', 'reytd-reviews-for-woocommerce' );
		}

		if ( ! is_array( $items ) || array() === $items ) {
			return __( 'A return sent with reytd_send_return needs its items, as quantities by the order’s item id.', 'reytd-reviews-for-woocommerce' );
		}

		foreach ( $items as $item_id => $quantity ) {
			if ( ! isset( $products[ (int) $item_id ] ) || ! is_numeric( $quantity ) || (int) $quantity < 1 || (int) $quantity > $products[ (int) $item_id ] ) {
				/* translators: %s: an order item id */
				return sprintf( __( 'A return sent with reytd_send_return names item %s, which isn’t a product in the order in that quantity.', 'reytd-reviews-for-woocommerce' ), (string) $item_id );
			}
		}

		return null;
	}

	/**
	 * @param array<int, int> $items By order item id.
	 * @return array<string, mixed>
	 */
	private static function from_refund( WC_Order $order, WC_Order_Refund $refund, array $items ): array {
		// A refund made by code may have no date: the nearest one there is, never "now", so the return
		// doesn't change on every run.
		$date = $refund->get_date_created() ?? $refund->get_date_modified() ?? $order->get_date_created();

		return self::row( $order, self::PREFIX . $refund->get_id(), $date ? $date->format( DATE_ATOM ) : gmdate( DATE_ATOM ), $items );
	}

	/**
	 * @param array<int, int> $items By order item id.
	 * @return array<string, mixed>
	 */
	private static function row( WC_Order $order, string $id, string $returned_at, array $items ): array {
		return array(
			'external_id'       => $id,
			'order_external_id' => (string) $order->get_id(),
			'returned_at'       => $returned_at,
			'line_items'        => array_map(
				static fn ( int $item_id, int $quantity ): array => array(
					'external_id' => (string) $item_id,
					'quantity'    => $quantity,
				),
				array_keys( $items ),
				array_values( $items )
			),
		);
	}
}
