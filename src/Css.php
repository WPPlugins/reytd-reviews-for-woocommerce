<?php
/**
 * Text written into inline CSS.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Escapes text for CSS, as esc_html() does for HTML.
 */
final class Css {

	/**
	 * Text as a quoted CSS string. Letters, digits and spaces stay as they are; every other
	 * character is written as a CSS escape (`\2019 `), so none can end the string, the rule or the
	 * style element: not a quote, a backslash, a newline or `<`. Text that isn't valid UTF-8 is
	 * left out.
	 */
	public static function string( string $text ): string {
		$escaped = preg_replace_callback(
			'/[^\p{L}\p{M}\p{N} ]/u',
			static function ( array $character ): string {
				$code = self::code_point( $character[0] );

				// U+0000 isn't allowed in CSS.
				return 0 === $code ? '' : '\\' . dechex( $code ) . ' ';
			},
			$text
		);

		return '"' . ( $escaped ?? '' ) . '"';
	}

	/**
	 * A character's code point, from its UTF-8 bytes (already checked by the `u` pattern), without
	 * mbstring, which WordPress doesn't require.
	 */
	private static function code_point( string $character ): int {
		$bytes = array_values( (array) unpack( 'C*', $character ) );
		$lead  = (int) array_shift( $bytes );
		$code  = array() === $bytes ? $lead : $lead & ( 0xFF >> ( count( $bytes ) + 2 ) );

		foreach ( $bytes as $byte ) {
			$code = ( $code << 6 ) | ( (int) $byte & 0x3F );
		}

		return $code;
	}
}
