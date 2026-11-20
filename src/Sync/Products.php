<?php
/**
 * Sends the shop's products to Reytd.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Sync;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * A product is sent as its parent: reviews are about the product, not one size or colour, so a
 * variable product's variations are never sent themselves. Hooks only queue a job; the job loads
 * the product fresh and sends it unless it's unchanged since the last send.
 */
final class Products {

	public const HOOK = 'reytd_sync_product';

	/** A hash of the last payload sent, so an unchanged product isn't sent again. */
	public const HASH_META = '_reytd_synced_hash';

	public static function register(): void {
		add_action( 'woocommerce_new_product', array( self::class, 'changed' ) );
		add_action( 'woocommerce_update_product', array( self::class, 'changed' ) );
		add_action( 'woocommerce_new_product_variation', array( self::class, 'variation_changed' ) );
		add_action( 'woocommerce_update_product_variation', array( self::class, 'variation_changed' ) );
		// Trashing in the admin skips WooCommerce's own hooks; a product put back is sent again.
		add_action( 'untrashed_post', array( self::class, 'changed' ) );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	public static function changed( int $product_id ): void {
		if ( Connection::can_send() && 'product' === get_post_type( $product_id ) ) {
			Jobs::enqueue( self::HOOK, array( $product_id ) );
		}
	}

	public static function variation_changed( int $variation_id ): void {
		$parent_id = wp_get_post_parent_id( $variation_id );

		if ( $parent_id ) {
			self::changed( $parent_id );
		}
	}

	/**
	 * The job: sends one product as it is now.
	 */
	public static function run( int $product_id, int $attempt = 0 ): void {
		$product = wc_get_product( $product_id );
		$payload = $product ? self::payload( $product ) : null;

		if ( null === $payload || self::hash( $payload ) === get_post_meta( $product_id, self::HASH_META, true ) ) {
			return;
		}

		$sent = Sender::send( 'products', array( $payload ), $attempt );
		self::settle( array( $product_id => $payload ), $sent, fn () => Jobs::retry( self::HOOK, array( $product_id ), $attempt, $sent->retry_in ) );
	}

	/**
	 * Sends many products in one call, for the first sync. Forced, they're sent even unchanged,
	 * e.g. to a store just connected.
	 *
	 * @param array<int, WC_Product> $products
	 */
	public static function send_many( array $products, bool $force = false, int $attempt = 0 ): Sent {
		$payloads = array();

		foreach ( $products as $product ) {
			$payload = self::payload( $product );

			if ( null !== $payload && ( $force || self::hash( $payload ) !== get_post_meta( $product->get_id(), self::HASH_META, true ) ) ) {
				$payloads[ $product->get_id() ] = $payload;
			}
		}

		if ( array() === $payloads ) {
			return new Sent( true );
		}

		$sent = Sender::send( 'products', array_values( $payloads ), $attempt );
		self::settle( $payloads, $sent, static fn (): bool => false );

		return $sent;
	}

	/**
	 * What Reytd gets for a product, or null when it isn't sent: only published products, never
	 * a variation on its own, nor a grouped product, which only lists others.
	 *
	 * @return array<string, string|null>|null
	 */
	public static function payload( WC_Product $product ): ?array {
		if ( 'publish' !== $product->get_status() || $product->is_type( array( 'variation', 'grouped' ) ) ) {
			return null;
		}

		$image = $product->get_image_id() ? wp_get_attachment_image_url( (int) $product->get_image_id(), 'woocommerce_single' ) : false;

		return array(
			'external_id' => (string) $product->get_id(),
			'name'        => mb_substr( wp_strip_all_tags( $product->get_name() ), 0, 255 ),
			'sku'         => '' === $product->get_sku() ? null : $product->get_sku(),
			'url'         => (string) get_permalink( $product->get_id() ),
			'image_url'   => $image ? $image : null,
		);
	}

	/**
	 * Marks what Reytd saved, logs what it refused, and asks for a retry when the batch didn't go.
	 *
	 * @param array<int, array<string, mixed>> $payloads By product id, in the order sent.
	 * @param callable(): bool                  $retry
	 */
	private static function settle( array $payloads, Sent $sent, callable $retry ): void {
		if ( ! $sent->delivered ) {
			// Not connected, or the token was refused: the settings page says so instead.
			if ( $sent->is_connection_problem() ) {
				return;
			}

			if ( null === $sent->retry_in || ! $retry() ) {
				foreach ( array_keys( $payloads ) as $product_id ) {
					/* translators: %d: a product's ID */
					Log::problem( sprintf( __( 'Product %d', 'reytd-reviews-for-woocommerce' ), $product_id ), $sent->code, $sent->message );
				}
			}

			return;
		}

		foreach ( array_keys( $payloads ) as $index => $product_id ) {
			$failure = $sent->failure( $index );

			if ( null === $failure ) {
				update_post_meta( $product_id, self::HASH_META, self::hash( $payloads[ $product_id ] ) );
			} else {
				/* translators: %d: a product's ID */
				Log::problem( sprintf( __( 'Product %d', 'reytd-reviews-for-woocommerce' ), $product_id ), $failure['code'], $failure['message'] );
			}
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function hash( array $payload ): string {
		return md5( (string) wp_json_encode( $payload ) );
	}
}
