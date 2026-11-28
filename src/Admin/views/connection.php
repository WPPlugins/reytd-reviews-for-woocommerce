<?php
/**
 * The connection section of the settings tab. Inside WooCommerce's settings form, so its buttons
 * post to admin-post.php themselves (formaction).
 *
 * @package Reytd\WooCommerce
 */

use Reytd\WooCommerce\Admin\ConnectionActions;
use Reytd\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

$reytd_store       = Connection::store();
$reytd_problem     = Connection::problem();
$reytd_from_config = defined( 'REYTD_API_TOKEN' );
// Not needed to send: only the order screen's Reytd box reads orders.
$reytd_reads_orders = Connection::can_read_orders();
?>
<?php if ( null !== $reytd_store ) : ?>
	<div class="reytd-cards">
		<section class="reytd-card">
			<h2><?php esc_html_e( 'Connected store', 'reytd-reviews-for-woocommerce' ); ?></h2>

			<?php if ( null !== $reytd_problem ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $reytd_problem ); ?></p></div>
			<?php elseif ( ! $reytd_reads_orders ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					echo esc_html(
						$reytd_from_config
							? __( 'This token can’t read orders, so the Reytd box on each order can’t show what Reytd did with it. In Reytd, create a token that can also read orders, put it in REYTD_API_TOKEN in wp-config.php, then click Connect below.', 'reytd-reviews-for-woocommerce' )
							: __( 'This token can’t read orders, so the Reytd box on each order can’t show what Reytd did with it. In Reytd, create a token that can also read orders, then connect with it below.', 'reytd-reviews-for-woocommerce' )
					);
					?>
				</p></div>
			<?php endif; ?>

			<p class="reytd-store-name"><?php echo esc_html( (string) ( $reytd_store['name'] ?? '' ) ); ?></p>
			<?php if ( ! empty( $reytd_store['organization']['name'] ) ) : ?>
				<p class="reytd-card__lead"><?php echo esc_html( (string) $reytd_store['organization']['name'] ); ?></p>
			<?php endif; ?>

			<dl class="reytd-facts">
				<dt><?php esc_html_e( 'Store handle', 'reytd-reviews-for-woocommerce' ); ?></dt>
				<dd><code><?php echo esc_html( (string) ( $reytd_store['handle'] ?? '' ) ); ?></code></dd>
				<dt><?php esc_html_e( 'Sends to', 'reytd-reviews-for-woocommerce' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						Connection::is_live()
							? __( 'The live store', 'reytd-reviews-for-woocommerce' )
							: __( 'The store’s sandbox (a test token)', 'reytd-reviews-for-woocommerce' )
					);
					?>
				</dd>
				<dt><?php esc_html_e( 'Token', 'reytd-reviews-for-woocommerce' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						$reytd_from_config
							? __( 'From REYTD_API_TOKEN in wp-config.php', 'reytd-reviews-for-woocommerce' )
							: __( 'Saved in this site’s settings', 'reytd-reviews-for-woocommerce' )
					);
					?>
				</dd>
			</dl>

			<?php if ( null !== $reytd_problem || ! $reytd_reads_orders ) : ?>
				<div class="reytd-card__footer">
					<?php require __DIR__ . '/connect-form.php'; ?>
				</div>
			<?php endif; ?>

			<div class="reytd-card__footer">
				<?php if ( ! empty( $reytd_store['dashboard_url'] ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( (string) $reytd_store['dashboard_url'] ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Open in Reytd', 'reytd-reviews-for-woocommerce' ); ?>
						<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'reytd-reviews-for-woocommerce' ); ?></span>
					</a>
				<?php endif; ?>
				<?php ConnectionActions::button( ConnectionActions::DISCONNECT, __( 'Disconnect', 'reytd-reviews-for-woocommerce' ), 'button-link button-link-delete' ); ?>
			</div>
		</section>

		<?php require __DIR__ . '/sync-status.php'; ?>
	</div>
<?php else : ?>
	<div class="reytd-cards">
		<section class="reytd-card reytd-card--wide">
			<h2><?php esc_html_e( 'Connect your shop', 'reytd-reviews-for-woocommerce' ); ?></h2>
			<p class="reytd-card__lead"><?php esc_html_e( 'It takes a minute. Your products and recent orders are then sent to Reytd by themselves.', 'reytd-reviews-for-woocommerce' ); ?></p>
			<ol class="reytd-steps">
				<li>
					<?php esc_html_e( 'In Reytd, open Developer › API tokens and create a token that can send products and orders, and read orders.', 'reytd-reviews-for-woocommerce' ); ?>
					<a href="https://reytd.com/register" target="_blank" rel="noopener">
						<?php esc_html_e( 'No Reytd account yet? Create one free', 'reytd-reviews-for-woocommerce' ); ?>
						<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'reytd-reviews-for-woocommerce' ); ?></span>
					</a>
				</li>
				<li><?php esc_html_e( 'Paste it below and connect.', 'reytd-reviews-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Turn on review requests in Reytd. The reviews show on your product pages.', 'reytd-reviews-for-woocommerce' ); ?></li>
			</ol>
			<?php require __DIR__ . '/connect-form.php'; ?>
		</section>
	</div>
<?php endif; ?>
