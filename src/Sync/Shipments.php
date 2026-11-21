<?php
/**
 * An order's shipments, as Reytd's fulfillments.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Review requests start when an order ships, so every shipped order needs a fulfillment. Each
 * order's come from the first of these it has:
 *
 * 1. WooCommerce's own fulfilled fulfillments (the `fulfillments` feature, off by default);
 * 2. the Shipment Tracking extension's or AST's entries (`_wc_shipment_tracking_items`): the
 *    first one shipped counts as shipping every item, since entries don't say which items they
 *    hold, and Reytd refuses a second fulfillment of the same items;
 * 3. otherwise, the order being completed: one fulfillment of every item ordered. Refunded
 *    items are in it too: their returns (Returns) keep them from being asked about.
 */
final class Shipments {

	public const TRACKING_META = '_wc_shipment_tracking_items';

	/**
	 * @param array<int, int> $quantities What was ordered, by order item id (Orders::quantities()).
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_order( WC_Order $order, array $quantities ): array {
		$items = array_filter( $quantities );

		if ( array() === $items ) {
			return array();
		}

		$own = self::woocommerce_fulfillments( $order, $quantities );

		if ( null !== $own ) {
			return $own;
		}

		$tracking = $order->get_meta( self::TRACKING_META );

		if ( is_array( $tracking ) && array() !== $tracking ) {
			$first = self::from_tracking( $order, self::first_entry( $tracking ), $items );

			return null === $first ? array() : array( $first );
		}

		if ( $order->has_status( 'completed' ) && $order->get_date_completed() ) {
			return array( self::completed( $order, $items ) );
		}

		return array();
	}

	/**
	 * WooCommerce's own fulfillments, or null when the shop doesn't use them or the order has
	 * none fulfilled.
	 *
	 * @param array<int, int> $quantities
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function woocommerce_fulfillments( WC_Order $order, array $quantities ): ?array {
		if ( ! class_exists( FeaturesUtil::class ) || ! FeaturesUtil::feature_is_enabled( 'fulfillments' ) ) {
			return null;
		}

		try {
			$fulfillments = \WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $order->get_id() );
		} catch ( \Throwable $e ) {
			return null;
		}

		$sent = array();

		foreach ( $fulfillments as $fulfillment ) {
			if ( ! $fulfillment->get_is_fulfilled() ) {
				continue;
			}

			$items = array();

			foreach ( $fulfillment->get_items() as $item ) {
				$item_id = (int) ( $item['item_id'] ?? 0 );

				if ( isset( $quantities[ $item_id ] ) ) {
					$items[ $item_id ] = min( (int) ( $item['qty'] ?? 0 ), $quantities[ $item_id ] );
				}
			}

			if ( array() === array_filter( $items ) ) {
				continue;
			}

			$sent[] = self::fulfillment(
				$order,
				(string) $fulfillment->get_id(),
				self::utc( $fulfillment->get_date_fulfilled() ) ?? self::date( $order->get_date_modified() ),
				array_filter( $items ),
				$fulfillment->get_shipment_provider(),
				$fulfillment->get_tracking_number(),
				$fulfillment->get_tracking_url()
			);
		}

		// None fulfilled: the order may still have tracking, or be completed.
		return array() === $sent ? null : $sent;
	}

	/**
	 * The entry shipped first.
	 *
	 * @param array<int|string, mixed> $entries
	 * @return mixed
	 */
	private static function first_entry( array $entries ) {
		$entries = array_values( array_filter( $entries, 'is_array' ) );
		usort( $entries, static fn ( array $a, array $b ): int => (int) ( $a['date_shipped'] ?? PHP_INT_MAX ) <=> (int) ( $b['date_shipped'] ?? PHP_INT_MAX ) );

		return $entries[0] ?? null;
	}

	/**
	 * One Shipment Tracking or AST entry: it ships every item.
	 *
	 * @param mixed           $entry
	 * @param array<int, int> $items
	 * @return array<string, mixed>|null
	 */
	private static function from_tracking( WC_Order $order, $entry, array $items ): ?array {
		if ( ! is_array( $entry ) || empty( $entry['tracking_id'] ) ) {
			return null;
		}

		$company = (string) ( $entry['custom_tracking_provider'] ?? '' );
		$company = '' === $company ? (string) ( $entry['tracking_provider'] ?? '' ) : $company;
		$shipped = is_numeric( $entry['date_shipped'] ?? null ) ? gmdate( DATE_ATOM, (int) $entry['date_shipped'] ) : self::date( $order->get_date_modified() );
		$link    = (string) ( $entry['custom_tracking_link'] ?? '' );

		return self::fulfillment(
			$order,
			'tracking-' . $entry['tracking_id'],
			$shipped,
			$items,
			'' === $company ? null : $company,
			isset( $entry['tracking_number'] ) ? (string) $entry['tracking_number'] : null,
			'' === $link ? null : $link
		);
	}

	/**
	 * The order completed: shipped then, or delivered at once when nothing in it ships.
	 *
	 * @param array<int, int> $items
	 * @return array<string, mixed>
	 */
	private static function completed( WC_Order $order, array $items ): array {
		$completed   = self::date( $order->get_date_completed() );
		$fulfillment = self::fulfillment( $order, $order->get_id() . '-completed', $completed, $items );

		if ( self::ships_nothing( $order, $items ) ) {
			$fulfillment['delivered_at'] = $completed;
		}

		return $fulfillment;
	}

	/**
	 * Whether every item is virtual or downloadable, so there's nothing to wait for.
	 *
	 * @param array<int, int> $items By order item id.
	 */
	private static function ships_nothing( WC_Order $order, array $items ): bool {
		foreach ( array_keys( $items ) as $item_id ) {
			$item    = $order->get_item( $item_id );
			$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;

			if ( ! $product || ! ( $product->is_virtual() || $product->is_downloadable() ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, int> $items By order item id.
	 * @return array<string, mixed>
	 */
	private static function fulfillment( WC_Order $order, string $id, ?string $shipped_at, array $items, ?string $company = null, ?string $number = null, ?string $url = null ): array {
		$fulfillment = array(
			'external_id'       => $id,
			'order_external_id' => (string) $order->get_id(),
			'shipped_at'        => $shipped_at,
			'line_items'        => array_map(
				static fn ( int $item_id, int $quantity ): array => array(
					'external_id' => (string) $item_id,
					'quantity'    => $quantity,
				),
				array_keys( $items ),
				array_values( $items )
			),
		);

		if ( null !== $company || null !== $number || null !== $url ) {
			$fulfillment['tracking'] = array(
				'company' => $company,
				'number'  => $number,
				'url'     => self::is_link( $url ) ? $url : null,
			);
		}

		return $fulfillment;
	}

	/**
	 * Whether a tracking link is a web address. Only its form is checked: it's passed on, never
	 * requested (wp_http_validate_url() would look its host up, and refuse hosts it can't resolve).
	 */
	private static function is_link( ?string $url ): bool {
		return null !== $url
			&& in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true )
			&& false !== filter_var( $url, FILTER_VALIDATE_URL );
	}

	private static function date( ?\WC_DateTime $date ): ?string {
		return $date ? $date->format( DATE_ATOM ) : null;
	}

	/**
	 * A UTC "Y-m-d H:i:s" date, as WooCommerce's fulfillments keep them.
	 */
	private static function utc( ?string $date ): ?string {
		return null === $date || '' === $date ? null : gmdate( DATE_ATOM, (int) strtotime( $date . ' UTC' ) );
	}
}
