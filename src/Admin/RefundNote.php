<?php
/**
 * A line by an order's refunds, saying what they mean for its review request.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Sync\Orders;
use Reytd\WooCommerce\Sync\Returns;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Under the "Refunded" total on the order screen, which WooCommerce shows once an order has a
 * refund: refunded products aren't asked about, or, when a return couldn't be sent, that the
 * order's review request is cancelled. Only for an order the plugin sends to Reytd.
 */
final class RefundNote {

	/** The guide's section on refunds, which says it all in full. */
	public const GUIDE_URL = 'https://reytd.com/docs/integrations/woocommerce#refunds-and-returns';

	public static function register(): void {
		add_action( 'woocommerce_admin_order_totals_after_refunded', array( self::class, 'render' ) );
	}

	/**
	 * @param int $order_id
	 */
	public static function render( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof WC_Order || ! Connection::is_connected() || ! Orders::is_sent( $order ) ) {
			return;
		}

		if ( null !== Orders::own_meta( $order, Orders::RETURN_REFUSED_META ) ) {
			$text = __( 'A return couldn’t be sent to Reytd, or Reytd couldn’t be reached, so this order’s review request is cancelled.', 'reytd-reviews-for-woocommerce' );
		} elseif ( array() === Returns::for_order( $order, Orders::quantities( $order ) ) ) {
			$text = __( 'No products were refunded, only an amount: Reytd still asks about them.', 'reytd-reviews-for-woocommerce' );
		} else {
			$text = __( 'Reytd won’t ask the customer about refunded products.', 'reytd-reviews-for-woocommerce' );
		}

		printf(
			'<tr class="reytd-refund-note"><td colspan="3" style="text-align:right;padding-top:4px;color:#646970;font-size:12px">%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></td></tr>',
			esc_html( $text ),
			esc_url( self::GUIDE_URL ),
			esc_html__( 'How refunds count', 'reytd-reviews-for-woocommerce' )
		);
	}
}
