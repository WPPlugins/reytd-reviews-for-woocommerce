<?php
/**
 * Suggested text for the shop's privacy policy.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Shown under Settings › Privacy › Policy Guide, for the shop to copy into its privacy policy.
 */
final class Privacy {

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$paragraphs = array(
			__( 'We use Reytd (reytd.com) to ask customers to review the products they bought, and to show those reviews on our product pages.', 'reytd-reviews-for-woocommerce' ),
			__( 'When you place an order, we send Reytd your email address, your name, the language you shopped in, your order number and date, the products you ordered, and whether the order was cancelled. We don’t send your address, phone number or payment details. When your order ships, we tell Reytd which products shipped and when, with the carrier, tracking number and tracking link if your order has them. If products are refunded, we tell Reytd which ones and when, so you aren’t asked to review them.', 'reytd-reviews-for-woocommerce' ),
			__( 'Reytd uses this to email you a request to review your products after they arrive, and shows us your order, its shipments and returns there. Every email has a link to stop them. A review you write is published on our site with the name you choose.', 'reytd-reviews-for-woocommerce' ),
			__( 'Our product pages load Reytd’s review widgets from widgets.reytd.com, which receives your IP address and browser details like any website you visit.', 'reytd-reviews-for-woocommerce' ),
			sprintf(
				/* translators: 1: Reytd's privacy policy URL, 2: Reytd's terms URL */
				__( 'See Reytd’s privacy policy (%1$s) and terms (%2$s).', 'reytd-reviews-for-woocommerce' ),
				'https://reytd.com/privacy',
				'https://reytd.com/terms'
			),
		);

		wp_add_privacy_policy_content(
			__( 'Reytd Reviews for WooCommerce', 'reytd-reviews-for-woocommerce' ),
			implode( '', array_map( static fn ( string $paragraph ): string => '<p>' . esc_html( $paragraph ) . '</p>', $paragraphs ) )
		);
	}
}
