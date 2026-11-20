<?php
/**
 * The Reytd blocks, for block themes.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Widgets;

use Reytd\WooCommerce\Css;
use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * Three dynamic blocks, defined in blocks/*\/block.json. Their `blockHooks` put the stars after
 * WooCommerce's rating and the reviews after the product details in the single product template
 * by themselves; the merchant can move or remove them in the Site Editor.
 */
final class Blocks {

	private const EDITOR_SCRIPT = 'reytd-blocks-editor';

	private const EDITOR_STYLE = 'reytd-blocks-editor';

	private const WIDGETS = array(
		'stars'    => Widgets::STARS,
		'reviews'  => Widgets::REVIEWS,
		'carousel' => Widgets::CAROUSEL,
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_blocks' ) );
		add_filter( 'hooked_block_reytd/reviews', array( self::class, 'align_with_anchor' ), 10, 4 );
	}

	/**
	 * The reviews, hooked after WooCommerce's product details, as wide as the details are
	 * (Twenty Twenty-Five's are wide), rather than the template's narrower content width.
	 *
	 * @param array<string, mixed>|null $hooked_block The block to insert, parsed.
	 * @param string                    $type         Its type.
	 * @param string                    $position     Where it's inserted: before, after, first or last child.
	 * @param array<string, mixed>|null $anchor       The block it's inserted next to, parsed.
	 * @return array<string, mixed>|null
	 */
	public static function align_with_anchor( ?array $hooked_block, string $type, string $position, $anchor ): ?array {
		$align = is_array( $anchor ) ? ( $anchor['attrs']['align'] ?? null ) : null;

		if ( null !== $hooked_block && in_array( $align, array( 'wide', 'full' ), true ) ) {
			$hooked_block['attrs']['align'] = $align;
		}

		return $hooked_block;
	}

	public static function register_blocks(): void {
		$dir = dirname( REYTD_WC_FILE ) . '/blocks';

		wp_register_script(
			self::EDITOR_SCRIPT,
			plugins_url( 'blocks/editor.js', REYTD_WC_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			REYTD_WC_VERSION,
			true
		);
		wp_set_script_translations( self::EDITOR_SCRIPT, 'reytd-reviews-for-woocommerce' );
		wp_register_style( self::EDITOR_STYLE, plugins_url( 'blocks/editor.css', REYTD_WC_FILE ), array(), REYTD_WC_VERSION );

		if ( Settings::replaces_reviews() ) {
			wp_add_inline_style( self::EDITOR_STYLE, self::replaced_blocks_css() );
		}

		foreach ( self::WIDGETS as $folder => $widget ) {
			register_block_type(
				$dir . '/' . $folder,
				array(
					'render_callback' => static fn ( array $attributes, string $content, WP_Block $block ): string => self::render( $widget, $attributes, $block ),
				)
			);
		}
	}

	/**
	 * WooCommerce's rating and reviews blocks render as nothing while Reytd's replace them
	 * (Widgets::place()); the editor still shows them, faded and saying so.
	 */
	private static function replaced_blocks_css(): string {
		$selector = '.editor-styles-wrapper [data-type="woocommerce/product-rating"], .editor-styles-wrapper [data-type="woocommerce/product-reviews"]';
		$note     = Css::string( __( 'Hidden on the live page: Reytd’s reviews replace it', 'reytd-reviews-for-woocommerce' ) );

		return $selector . ' { opacity: 0.45; }'
			. str_replace( ', ', '::after, ', $selector ) . '::after { content: ' . $note . '; display: block; font-size: 12px; font-style: italic; }';
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private static function render( string $widget, array $attributes, WP_Block $block ): string {
		$product_id = isset( $attributes['productId'] ) ? absint( $attributes['productId'] ) : 0;

		if ( 0 === $product_id && Widgets::CAROUSEL !== $widget ) {
			$product_id = (int) Widgets::current_product_id( isset( $block->context['postId'] ) ? (int) $block->context['postId'] : null );
		}

		$html = Widgets::element( $widget, 0 === $product_id ? null : $product_id );

		// The block's own wrapper carries its alignment and spacing; the widget sits inside.
		return '' === $html ? '' : sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $html );
	}
}
