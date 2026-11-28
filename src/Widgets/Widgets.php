<?php
/**
 * Puts Reytd's widgets on the shop: the script, and the elements it fills in.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Widgets;

use Reytd\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Each widget is an empty element the script finds and fills in, naming its product by the
 * WooCommerce ID the plugin sends as `external_id` (resources/docs/widgets.md in Reytd). The
 * script loads only on pages that show a widget.
 */
final class Widgets {

	public const SCRIPT = 'reytd-widgets';

	/** The widgets, by the class of their element. */
	public const STARS    = 'reytd-stars';
	public const REVIEWS  = 'reytd-reviews';
	public const CAROUSEL = 'reytd-carousel';

	/** What element() writes, for wp_kses() where it's echoed. */
	private const ALLOWED_HTML = array(
		'div' => array(
			'class'        => true,
			'data-product' => true,
		),
	);

	public static function register(): void {
		// Always, so a shortcode left on a page shows nothing, rather than itself, when disconnected.
		foreach ( array(
			'reytd_stars'    => self::STARS,
			'reytd_reviews'  => self::REVIEWS,
			'reytd_carousel' => self::CAROUSEL,
		) as $tag => $widget ) {
			add_shortcode( $tag, static fn ( $atts ): string => self::shortcode( $widget, is_array( $atts ) ? $atts : array() ) );
		}

		if ( null === Connection::store() ) {
			return;
		}

		add_action( 'init', array( self::class, 'register_script' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_on_product_pages' ) );
		add_filter( 'wp_script_attributes', array( self::class, 'script_attributes' ) );
		add_action( 'wp', array( self::class, 'place' ) );
	}

	/**
	 * Registered early, since a block theme renders its blocks before the page's head. With it, a
	 * stylesheet rule giving the stars the height the script gives them (1.5em, rating or not),
	 * so what's below them doesn't jump down when the script arrives. A rule, not a style on the
	 * element, so a theme can still change it. A theme that keeps the space itself turns it off
	 * with the reytd_widget_reserve_star_line filter. Reytd's install snippet has the same rule
	 * (RESERVE_STARS in Reytd's resources/js/pages/stores/widgets/Index.vue): change both together.
	 */
	public static function register_script(): void {
		/**
		 * The widget script's address, as Reytd gave it when connecting.
		 *
		 * @param string $url
		 */
		$url = (string) apply_filters( 'reytd_widget_script_url', (string) ( Connection::store()['widget_script_url'] ?? '' ) );

		if ( '' === $url ) {
			return;
		}

		// No version in the URL: Reytd caches the script itself and updates it in place.
		wp_register_script( self::SCRIPT, $url, array(), null, array( 'strategy' => 'async' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		/**
		 * Whether to keep a line for the stars before Reytd's script draws them. A theme that
		 * keeps the space itself returns false.
		 *
		 * @param bool $reserve
		 */
		if ( ! wp_style_is( self::SCRIPT, 'registered' ) && apply_filters( 'reytd_widget_reserve_star_line', true ) ) {
			wp_register_style( self::SCRIPT, false, array(), REYTD_WC_VERSION );
			wp_add_inline_style( self::SCRIPT, '.' . self::STARS . '{min-height:1.5em}' );
		}
	}

	/** The script, and the stars' reserved height with it. */
	private static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT );
		wp_enqueue_style( self::SCRIPT );
	}

	public static function enqueue_on_product_pages(): void {
		if ( is_product() ) {
			self::enqueue();
		}
	}

	/**
	 * The store's handle and the page's language, on the script tag.
	 *
	 * @param array<string, mixed> $attributes
	 * @return array<string, mixed>
	 */
	public static function script_attributes( array $attributes ): array {
		if ( ( $attributes['id'] ?? '' ) === self::SCRIPT . '-js' ) {
			$attributes['data-store']  = (string) ( Connection::store()['handle'] ?? '' );
			$attributes['data-locale'] = str_replace( '_', '-', determine_locale() );
		}

		return $attributes;
	}

	/**
	 * WooCommerce's own reviews replaced when it's set to, and the widgets placed: by the blocks'
	 * block hooks in a block template, by WooCommerce's PHP hooks in a classic theme.
	 */
	public static function place(): void {
		if ( Settings::replaces_reviews() ) {
			remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_rating', 10 );
			remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_rating', 5 );
			add_filter( 'render_block_woocommerce/product-rating', '__return_empty_string' );
			add_filter( 'render_block_woocommerce/product-reviews', '__return_empty_string' );
			// Last, so a rating another plugin adds to WooCommerce's markup goes too.
			add_filter( 'woocommerce_structured_data_product', array( self::class, 'without_woocommerce_rating' ), PHP_INT_MAX );
		}

		if ( ! wp_is_block_theme() ) {
			self::place_classic();

			return;
		}

		if ( Settings::replaces_reviews() ) {
			add_filter( 'woocommerce_product_tabs', array( self::class, 'remove_reviews_tab' ), 98 );
		}

		// Once the template is chosen, after `wp`: it decides which kind of placement works.
		add_filter( 'template_include', array( self::class, 'place_in_legacy_template' ), 1000 );
	}

	/**
	 * A block theme can still show the product through WooCommerce's legacy template (sites that
	 * upgraded from before WooCommerce 7.9 keep it): it runs the classic PHP hooks, and has no
	 * rating or details block for the Reytd blocks to follow.
	 *
	 * @param string $template
	 * @return string
	 */
	public static function place_in_legacy_template( $template ) {
		global $_wp_current_template_content;

		if ( is_product() && is_string( $_wp_current_template_content ) && has_block( 'woocommerce/legacy-template', $_wp_current_template_content ) ) {
			remove_filter( 'woocommerce_product_tabs', array( self::class, 'remove_reviews_tab' ), 98 );
			self::place_classic();
		}

		return $template;
	}

	/**
	 * Classic themes: the stars under the title and the reviews where the settings say.
	 */
	private static function place_classic(): void {
		if ( Settings::stars_under_title() ) {
			add_action( 'woocommerce_single_product_summary', array( self::class, 'output_stars' ), 6 );
		}

		match ( Settings::reviews_placement() ) {
			'tab'   => add_filter( 'woocommerce_product_tabs', array( self::class, 'reviews_tab' ), 98 ),
			'after' => add_action( 'woocommerce_after_single_product_summary', array( self::class, 'output_reviews' ), 12 ),
			default => null,
		};

		if ( 'tab' !== Settings::reviews_placement() && Settings::replaces_reviews() ) {
			add_filter( 'woocommerce_product_tabs', array( self::class, 'remove_reviews_tab' ), 98 );
		}
	}

	/**
	 * @param array<string, array<string, mixed>> $tabs
	 * @return array<string, array<string, mixed>>
	 */
	public static function reviews_tab( array $tabs ): array {
		$tabs = Settings::replaces_reviews() ? self::remove_reviews_tab( $tabs ) : $tabs;

		$tabs['reytd_reviews'] = array(
			'title'    => __( 'Reviews', 'reytd-reviews-for-woocommerce' ),
			'priority' => 30,
			'callback' => array( self::class, 'output_reviews' ),
		);

		return $tabs;
	}

	/**
	 * @param array<string, array<string, mixed>> $tabs
	 * @return array<string, array<string, mixed>>
	 */
	public static function remove_reviews_tab( array $tabs ): array {
		unset( $tabs['reviews'] );

		return $tabs;
	}

	/**
	 * WooCommerce's product markup for search engines without its own rating and reviews, which
	 * the page no longer shows: Reytd's reviews widget adds Reytd's to this product by its `@id`,
	 * and leaves a product that already has a rating alone (docs/planning/rating-markup.md in
	 * Reytd). The rest of WooCommerce's markup, its price and stock, stays.
	 *
	 * A product without a price is then left out: Google takes a `Product` without an offer, a
	 * rating or a review for an error, and the widget adds its own `Product` to a page without one.
	 * An array without a type is one WooCommerce leaves out.
	 *
	 * @param mixed $markup
	 * @return mixed
	 */
	public static function without_woocommerce_rating( $markup ) {
		if ( ! is_array( $markup ) ) {
			return $markup;
		}

		unset( $markup['aggregateRating'], $markup['review'] );

		return empty( $markup['offers'] ) ? array() : $markup;
	}

	public static function output_stars(): void {
		echo wp_kses( self::element( self::STARS, self::current_product_id() ), self::ALLOWED_HTML );
	}

	public static function output_reviews(): void {
		echo wp_kses( self::element( self::REVIEWS, self::current_product_id() ), self::ALLOWED_HTML );
	}

	/**
	 * A widget's element, loading the script on whatever page shows it. Nothing when not
	 * connected. Without a product, the stars and reviews show nothing; a carousel without one
	 * shows the whole store's reviews.
	 */
	public static function element( string $widget, ?int $product_id ): string {
		if ( null === Connection::store() || ( null === $product_id && self::CAROUSEL !== $widget ) ) {
			return '';
		}

		self::enqueue();

		return sprintf(
			'<div class="%1$s"%2$s></div>',
			esc_attr( $widget ),
			null === $product_id ? '' : ' data-product="' . esc_attr( (string) $product_id ) . '"'
		);
	}

	/**
	 * `[reytd_stars]`, `[reytd_reviews]`, `[reytd_carousel]`, for the current product or
	 * `product="123"`. A carousel shows the whole store's unless given a product.
	 *
	 * @param array<string, mixed> $atts
	 */
	private static function shortcode( string $widget, array $atts ): string {
		$atts = shortcode_atts( array( 'product' => '' ), $atts );
		$id   = absint( $atts['product'] );

		if ( 0 === $id ) {
			$id = self::CAROUSEL === $widget ? null : self::current_product_id();
		}

		return self::element( $widget, $id );
	}

	/**
	 * The product the page is about. A variation's page shows its parent's reviews, as the
	 * parent is what's sent to Reytd.
	 */
	public static function current_product_id( ?int $post_id = null ): ?int {
		$product = wc_get_product( $post_id ?? get_the_ID() );

		if ( ! $product ) {
			return null;
		}

		return $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
	}
}
