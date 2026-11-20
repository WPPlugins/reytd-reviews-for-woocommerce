<?php
/**
 * The top of every section of the settings tab: Reytd's logo and the connection's state.
 *
 * @package Reytd\WooCommerce
 */

use Reytd\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

if ( ! Connection::is_connected() ) {
	$reytd_state = array( 'off', __( 'Not connected', 'reytd-reviews-for-woocommerce' ) );
} elseif ( null !== Connection::problem() ) {
	$reytd_state = array( 'broken', __( 'Connection broken', 'reytd-reviews-for-woocommerce' ) );
} elseif ( ! Connection::is_live() ) {
	$reytd_state = array( 'test', __( 'Connected · Test mode', 'reytd-reviews-for-woocommerce' ) );
} else {
	$reytd_state = array( 'live', __( 'Connected · Live', 'reytd-reviews-for-woocommerce' ) );
}
?>
<div class="reytd-header">
	<div class="reytd-header__brand">
		<img class="reytd-header__logo" src="<?php echo esc_url( plugins_url( 'assets/logo.svg', REYTD_WC_FILE ) ); ?>" width="132" height="38" alt="Reytd">
		<p class="reytd-header__tagline"><?php esc_html_e( 'Asks your customers for a review once their order has shipped, and shows the reviews on your product pages.', 'reytd-reviews-for-woocommerce' ); ?></p>
	</div>
	<span class="reytd-badge reytd-badge--<?php echo esc_attr( $reytd_state[0] ); ?>"><?php echo esc_html( $reytd_state[1] ); ?></span>
</div>
