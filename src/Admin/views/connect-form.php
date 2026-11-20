<?php
/**
 * The token field and Connect button, for a first connection or a new token.
 *
 * @package Reytd\WooCommerce
 */

use Reytd\WooCommerce\Admin\ConnectionActions;

defined( 'ABSPATH' ) || exit;
?>
<div class="reytd-token-field">
	<?php if ( defined( 'REYTD_API_TOKEN' ) ) : ?>
		<p><?php esc_html_e( 'The token is set as REYTD_API_TOKEN in wp-config.php.', 'reytd-reviews-for-woocommerce' ); ?></p>
	<?php else : ?>
		<label for="reytd_token"><?php esc_html_e( 'API token', 'reytd-reviews-for-woocommerce' ); ?></label>
		<input type="password" id="reytd_token" name="reytd_token" class="regular-text" autocomplete="off" spellcheck="false" placeholder="rytd_live_…" aria-describedby="reytd_token_description">
	<?php endif; ?>
	<?php ConnectionActions::button( ConnectionActions::CONNECT, __( 'Connect', 'reytd-reviews-for-woocommerce' ), 'button button-primary' ); ?>
</div>
<?php if ( ! defined( 'REYTD_API_TOKEN' ) ) : ?>
	<p class="reytd-note" id="reytd_token_description"><?php esc_html_e( 'A test token (rytd_test_…) sends to your store’s sandbox instead, for a staging site.', 'reytd-reviews-for-woocommerce' ); ?></p>
<?php endif; ?>
