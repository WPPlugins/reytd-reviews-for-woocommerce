<?php
/**
 * The Reytd box on the order screen: what Reytd did with the order.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

use ActionScheduler_Store;
use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;
use Reytd\WooCommerce\Sync\Backfill;
use Reytd\WooCommerce\Sync\Orders;
use WC_Order;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A box in the order screen's sidebar. What the plugin knows itself (an order not sent yet, or
 * never) it says at once; for an order in Reytd it asks Reytd's API (`GET /orders`, `orders:read`)
 * after the page has loaded (assets/order-box.js), so a slow Reytd never holds the order screen up.
 * On Pro Reytd answers with the order's review request, its emails, the ratings and a blocked
 * address; on other plans those fields are missing, and the box says what Pro adds. Only while
 * connected.
 */
final class OrderBox {

	public const ACTION = 'reytd_order_box';

	/** Reytd's plans, for the line about what Pro adds. */
	public const PRICING_URL = 'https://reytd.com/pricing';

	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ), 10, 2 );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'answer' ) );
	}

	/**
	 * The order screen's id: WooCommerce's own page with HPOS, the post type's without.
	 */
	public static function screen(): string {
		return function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	/**
	 * WooCommerce calls it with the screen and the order (HPOS) or the post type and its post.
	 *
	 * @param string $screen
	 * @param mixed  $post_or_order
	 */
	public static function add( $screen, $post_or_order = null ): void {
		if ( self::screen() !== $screen || ! Connection::is_connected() || ! self::order( $post_or_order ) instanceof WC_Order ) {
			return;
		}

		add_meta_box( 'reytd-order', __( 'Reytd', 'reytd-reviews-for-woocommerce' ), array( self::class, 'render' ), self::screen(), 'side', 'high' );
	}

	/**
	 * The box: the plugin's own answer, or a line while Reytd's is fetched. Its styles and script
	 * are queued here, so they load on an order's own screen only, never on the list of orders
	 * (the same screen id with HPOS); WordPress prints them in the footer.
	 *
	 * @param mixed $post_or_order
	 */
	public static function render( $post_or_order ): void {
		$order = self::order( $post_or_order );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		wp_enqueue_style( 'reytd-order-box', plugins_url( 'assets/order-box.css', REYTD_WC_FILE ), array(), REYTD_WC_VERSION );

		$local = self::local( $order );

		if ( null !== $local ) {
			echo '<div class="reytd-order-box">' . wp_kses_post( $local ) . '</div>';

			return;
		}

		self::enqueue_script();
		printf(
			'<div class="reytd-order-box" data-reytd-order="%1$d" aria-live="polite" aria-busy="true"><p class="reytd-order-box__muted">%2$s</p></div>',
			(int) $order->get_id(),
			esc_html__( 'Fetching the status from Reytd…', 'reytd-reviews-for-woocommerce' )
		);
	}

	/**
	 * The script's call: the box's contents, from Reytd. Allowed to whoever may edit the order, as
	 * WooCommerce's own order screen decides it.
	 */
	public static function answer(): void {
		check_ajax_referer( self::ACTION, 'nonce' );

		$order = wc_get_order( absint( wp_unslash( $_POST['order_id'] ?? 0 ) ) );
		$type  = $order instanceof WC_Order ? get_post_type_object( $order->get_type() ) : null;

		if ( ! $order instanceof WC_Order || ! ( ( null !== $type && current_user_can( $type->cap->edit_post, $order->get_id() ) ) || current_user_can( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( null, 403 );
		}

		wp_send_json_success( array( 'html' => self::contents( $order ) ) );
	}

	/**
	 * What the box shows for an order, fetching Reytd's status when the plugin can't say itself.
	 */
	public static function contents( WC_Order $order ): string {
		$local = self::local( $order );

		if ( null !== $local ) {
			return $local;
		}

		$remote = self::fetch( $order );

		if ( false === $remote ) {
			return self::paragraph( __( 'Couldn’t fetch the status from Reytd.', 'reytd-reviews-for-woocommerce' ) );
		}

		if ( null === $remote ) {
			return self::paragraph( self::missing( $order ) );
		}

		ob_start();
		require __DIR__ . '/views/order-box.php';

		return (string) ob_get_clean();
	}

	private static function enqueue_script(): void {
		wp_enqueue_script(
			'reytd-order-box',
			plugins_url( 'assets/order-box.js', REYTD_WC_FILE ),
			array(),
			REYTD_WC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'reytd-order-box',
			'reytdOrderBox',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
				'failed' => __( 'Couldn’t fetch the status from Reytd.', 'reytd-reviews-for-woocommerce' ),
			)
		);
	}

	/**
	 * What the plugin can say without Reytd: an order it hasn't sent, or a token that can't read
	 * orders. Null when Reytd should be asked.
	 */
	private static function local( WC_Order $order ): ?string {
		if ( null !== Orders::own_meta( $order, Orders::TOO_OLD_META ) ) {
			return self::paragraph( __( 'Not sent to Reytd: the order is older than Reytd takes.', 'reytd-reviews-for-woocommerce' ) );
		}

		if ( ! Orders::is_sent( $order ) ) {
			return self::paragraph(
				match ( $order->get_status() ) {
					'failed'    => __( 'Not sent to Reytd: the payment failed.', 'reytd-reviews-for-woocommerce' ),
					'cancelled' => __( 'Not sent to Reytd: it was cancelled first.', 'reytd-reviews-for-woocommerce' ),
					'refunded'  => __( 'Not sent to Reytd: it was refunded first.', 'reytd-reviews-for-woocommerce' ),
					default     => __( 'Sent to Reytd once it’s paid or on hold.', 'reytd-reviews-for-woocommerce' ),
				}
			);
		}

		if ( null === Orders::own_meta( $order, Orders::HASH_META ) && null === Orders::payload( $order ) ) {
			return self::paragraph( __( 'Not sent to Reytd: it has no email address, or no products to ask about.', 'reytd-reviews-for-woocommerce' ) );
		}

		if ( ! Connection::can_read_orders() ) {
			return sprintf(
				'<p class="reytd-order-box__muted">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'The token can’t read orders, so this box can’t show what Reytd did with the order.', 'reytd-reviews-for-woocommerce' ),
				esc_url( SettingsPage::url() ),
				esc_html__( 'Connect a new token', 'reytd-reviews-for-woocommerce' )
			);
		}

		return null;
	}

	/**
	 * The order as Reytd has it: null when Reytd doesn't have it, false when it couldn't be fetched.
	 *
	 * @return array<string, mixed>|null|false
	 */
	private static function fetch( WC_Order $order ): array|null|false {
		$client = Connection::client();

		if ( null === $client ) {
			return false;
		}

		$id       = (string) $order->get_id();
		$response = $client->get( 'orders?filter[external_id]=' . rawurlencode( $id ) );

		if ( ! $response->ok() || ! is_array( $response->data( 'orders' ) ) ) {
			return false;
		}

		foreach ( $response->data( 'orders' ) as $remote ) {
			if ( is_array( $remote ) && ( $remote['external_id'] ?? null ) === $id ) {
				return $remote;
			}
		}

		return null;
	}

	/**
	 * Why Reytd doesn't have an order the plugin sends: on its way, or never sent.
	 */
	private static function missing( WC_Order $order ): string {
		// Sent and saved, yet Reytd says it doesn't know it: e.g. a token of another store. A job
		// for it may well be waiting, as one is queued whenever the order is saved (opening its
		// screen saves its edit lock), but only to send a change.
		if ( null !== Orders::own_meta( $order, Orders::HASH_META ) && ! Orders::is_lost( $order ) ) {
			return __( 'Couldn’t fetch the status from Reytd.', 'reytd-reviews-for-woocommerce' );
		}

		if ( self::on_its_way( $order ) ) {
			return __( 'Being sent to Reytd. Its status shows here once it’s there.', 'reytd-reviews-for-woocommerce' );
		}

		return __( 'Not in Reytd. Only the orders of the 30 days before you connected were sent, and any Reytd refused are listed on the plugin’s settings page.', 'reytd-reviews-for-woocommerce' );
	}

	/**
	 * A job is sending the order: its own, waiting or running (its arguments are the order's id,
	 * then the attempt from a retry), or the first sync's.
	 */
	private static function on_its_way( WC_Order $order ): bool {
		if ( ! Connection::can_send() ) {
			return false;
		}

		$first_sync = Backfill::status();

		if ( 'running' === ( $first_sync['products']['state'] ?? '' ) || 'running' === ( $first_sync['orders']['state'] ?? '' ) ) {
			return true;
		}

		foreach ( array( ActionScheduler_Store::STATUS_PENDING, ActionScheduler_Store::STATUS_RUNNING ) as $status ) {
			$jobs = as_get_scheduled_actions(
				array(
					'hook'     => Orders::HOOK,
					'group'    => Jobs::GROUP,
					'status'   => $status,
					'per_page' => -1,
				)
			);

			foreach ( $jobs as $job ) {
				if ( (int) ( $job->get_args()[0] ?? 0 ) === $order->get_id() ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param mixed $post_or_order
	 */
	private static function order( $post_or_order ): ?WC_Order {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;

		return $order instanceof WC_Order ? $order : null;
	}

	private static function paragraph( string $text ): string {
		return '<p class="reytd-order-box__muted">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A time from Reytd in the site's date and time formats, or '' without one.
	 */
	public static function time( mixed $iso ): string {
		$timestamp = is_string( $iso ) ? strtotime( $iso ) : false;

		if ( false === $timestamp ) {
			return '';
		}

		/* translators: 1: a date, 2: a time, in the site's formats */
		return sprintf( __( '%1$s, %2$s', 'reytd-reviews-for-woocommerce' ), wp_date( (string) get_option( 'date_format' ), $timestamp ), wp_date( (string) get_option( 'time_format' ), $timestamp ) );
	}
}
