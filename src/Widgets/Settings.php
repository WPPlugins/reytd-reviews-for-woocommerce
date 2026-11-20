<?php
/**
 * Where the widgets go on the shop, chosen under WooCommerce › Settings › Reytd › Widgets.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Widgets;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const REPLACE_REVIEWS = 'reytd_replace_reviews';
	public const STARS           = 'reytd_stars_under_title';
	public const REVIEWS         = 'reytd_reviews_placement';

	/**
	 * Whether Reytd's reviews take the place of WooCommerce's own. On by default.
	 */
	public static function replaces_reviews(): bool {
		return 'no' !== get_option( self::REPLACE_REVIEWS, 'yes' );
	}

	/**
	 * Whether classic themes get the stars under the product's title. On by default.
	 */
	public static function stars_under_title(): bool {
		return 'no' !== get_option( self::STARS, 'yes' );
	}

	/**
	 * Where classic themes get the reviews: `tab` (the Reviews tab, the default), `after`
	 * (after the product's summary) or `none` (placed by hand, with the shortcode).
	 */
	public static function reviews_placement(): string {
		$placement = get_option( self::REVIEWS, 'tab' );

		return in_array( $placement, array( 'tab', 'after', 'none' ), true ) ? $placement : 'tab';
	}

	/**
	 * The fields for WooCommerce's settings API.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function fields(): array {
		return array(
			array(
				'id'    => 'reytd_widgets',
				'type'  => 'title',
				'title' => __( 'Widgets', 'reytd-reviews-for-woocommerce' ),
				'desc'  => __( 'Block themes get the Reytd blocks in the product template by themselves; move or remove them in the Site Editor. These choices are for classic themes. The shortcodes [reytd_stars], [reytd_reviews] and [reytd_carousel] work anywhere.', 'reytd-reviews-for-woocommerce' ),
			),
			array(
				'id'      => self::REPLACE_REVIEWS,
				'type'    => 'checkbox',
				'title'   => __( 'WooCommerce’s reviews', 'reytd-reviews-for-woocommerce' ),
				'desc'    => __( 'Show Reytd’s reviews and stars in place of WooCommerce’s own', 'reytd-reviews-for-woocommerce' ),
				'default' => 'yes',
			),
			array(
				'id'      => self::STARS,
				'type'    => 'checkbox',
				'title'   => __( 'Stars', 'reytd-reviews-for-woocommerce' ),
				'desc'    => __( 'Under the product’s title', 'reytd-reviews-for-woocommerce' ),
				'default' => 'yes',
			),
			array(
				'id'      => self::REVIEWS,
				'type'    => 'select',
				'title'   => __( 'Reviews', 'reytd-reviews-for-woocommerce' ),
				'default' => 'tab',
				'options' => array(
					'tab'   => __( 'In the Reviews tab', 'reytd-reviews-for-woocommerce' ),
					'after' => __( 'After the product’s summary', 'reytd-reviews-for-woocommerce' ),
					'none'  => __( 'Nowhere: I’ll place them with the shortcode', 'reytd-reviews-for-woocommerce' ),
				),
			),
			array(
				'id'   => 'reytd_widgets',
				'type' => 'sectionend',
			),
		);
	}
}
