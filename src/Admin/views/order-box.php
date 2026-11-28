<?php
/**
 * The Reytd box's contents for an order Reytd has (OrderBox::contents()). Every list of values
 * from Reytd may grow, so a value not listed here shows as "other".
 *
 * @package Reytd\WooCommerce
 *
 * @var WC_Order             $order  The order.
 * @var array<string, mixed> $remote The order as Reytd's API answered with it.
 */

use Reytd\WooCommerce\Admin\OrderBox;
use Reytd\WooCommerce\Sync\Orders;

defined( 'ABSPATH' ) || exit;

// On Pro only: on other plans Reytd leaves these fields out.
$reytd_on_plan = array_key_exists( 'review_request', $remote );
$reytd_request = is_array( $remote['review_request'] ?? null ) ? $remote['review_request'] : null;
$reytd_blocked = is_array( $remote['customer']['email_blocked'] ?? null ) ? $remote['customer']['email_blocked'] : null;
$reytd_app_url = is_string( $remote['app_url'] ?? null ) ? $remote['app_url'] : '';

$reytd_other = __( 'other', 'reytd-reviews-for-woocommerce' );

$reytd_stopped = array(
	'everything_returned'        => __( 'Stopped: every product was refunded.', 'reytd-reviews-for-woocommerce' ),
	'order_cancelled'            => __( 'Stopped: the order was cancelled.', 'reytd-reviews-for-woocommerce' ),
	'customer_opted_out'         => __( 'Stopped: the customer unsubscribed from review emails.', 'reytd-reviews-for-woocommerce' ),
	'review_requests_suppressed' => __( 'Stopped: review requests are off for this order.', 'reytd-reviews-for-woocommerce' ),
	'customer_erased'            => __( 'Stopped: the customer’s data was erased.', 'reytd-reviews-for-woocommerce' ),
	'flow_not_live'              => __( 'Stopped: review requests are turned off in Reytd.', 'reytd-reviews-for-woocommerce' ),
);

$reytd_email_types = array(
	'review_request'  => __( 'Request', 'reytd-reviews-for-woocommerce' ),
	'review_reminder' => __( 'Reminder', 'reytd-reviews-for-woocommerce' ),
);

$reytd_email_statuses = array(
	'queued'     => __( 'queued', 'reytd-reviews-for-woocommerce' ),
	'skipped'    => __( 'not sent', 'reytd-reviews-for-woocommerce' ),
	'sent'       => __( 'sent', 'reytd-reviews-for-woocommerce' ),
	'delivered'  => __( 'delivered', 'reytd-reviews-for-woocommerce' ),
	'bounced'    => __( 'bounced', 'reytd-reviews-for-woocommerce' ),
	'complained' => __( 'marked as spam', 'reytd-reviews-for-woocommerce' ),
	'failed'     => __( 'failed', 'reytd-reviews-for-woocommerce' ),
);

$reytd_blocked_reasons = array(
	'bounced'        => __( 'an email to it bounced', 'reytd-reviews-for-woocommerce' ),
	'complained'     => __( 'the customer marked an email as spam', 'reytd-reviews-for-woocommerce' ),
	'unsubscribed'   => __( 'the customer unsubscribed', 'reytd-reviews-for-woocommerce' ),
	'added_by_store' => __( 'you blocked it in Reytd', 'reytd-reviews-for-woocommerce' ),
);

// Each product of the order once, with Reytd's review of it from this order, if any.
$reytd_reviews = array();

foreach ( (array) ( $remote['reviews'] ?? array() ) as $reytd_review ) {
	$reytd_product_id = is_array( $reytd_review ) ? (string) ( $reytd_review['product']['external_id'] ?? '' ) : '';

	if ( '' !== $reytd_product_id && ! isset( $reytd_reviews[ $reytd_product_id ] ) ) {
		$reytd_reviews[ $reytd_product_id ] = $reytd_review;
	}
}

$reytd_products = array();

foreach ( array_keys( Orders::quantities( $order ) ) as $reytd_item_id ) {
	$reytd_item = $order->get_item( $reytd_item_id );

	if ( $reytd_item instanceof WC_Order_Item_Product ) {
		$reytd_products[ (string) $reytd_item->get_product_id() ] ??= $reytd_item->get_name();
	}
}
?>
<?php if ( $reytd_on_plan ) : ?>
	<h4 class="reytd-order-box__heading"><?php esc_html_e( 'Review request', 'reytd-reviews-for-woocommerce' ); ?></h4>
	<?php if ( null === $reytd_request ) : ?>
		<p>
			<?php
			if ( ! empty( $remote['cancelled_at'] ) ) {
				esc_html_e( 'Not started: the order is cancelled.', 'reytd-reviews-for-woocommerce' );
			} elseif ( ! empty( $remote['suppress_review_requests'] ) ) {
				esc_html_e( 'Not started: review requests are off for this order.', 'reytd-reviews-for-woocommerce' );
			} elseif ( 'unfulfilled' === ( $remote['fulfillment_status'] ?? '' ) ) {
				esc_html_e( 'Not started yet: it starts once the order has shipped.', 'reytd-reviews-for-woocommerce' );
			} else {
				esc_html_e( 'Not started yet.', 'reytd-reviews-for-woocommerce' );
			}
			?>
		</p>
	<?php else : ?>
		<p>
			<?php
			$reytd_state  = (string) ( $reytd_request['state'] ?? '' );
			$reytd_emails = array_values( array_filter( (array) ( $reytd_request['emails'] ?? array() ), 'is_array' ) );

			$reytd_next     = OrderBox::time( $reytd_request['next_step_at'] ?? null );
			$reytd_finished = OrderBox::time( $reytd_request['finished_at'] ?? null );

			if ( 'waiting' === $reytd_state && '' === $reytd_next ) {
				esc_html_e( 'Waiting for its next step.', 'reytd-reviews-for-woocommerce' );
			} elseif ( 'waiting' === $reytd_state ) {
				echo esc_html(
					sprintf(
						/* translators: %s: a date and time */
						array() === $reytd_emails ? __( 'The request goes out on %s.', 'reytd-reviews-for-woocommerce' ) : __( 'Next step on %s.', 'reytd-reviews-for-woocommerce' ),
						$reytd_next
					)
				);
			} elseif ( 'active' === $reytd_state ) {
				esc_html_e( 'Sending now.', 'reytd-reviews-for-woocommerce' );
			} elseif ( 'completed' === $reytd_state && '' === $reytd_finished ) {
				esc_html_e( 'Finished.', 'reytd-reviews-for-woocommerce' );
			} elseif ( 'completed' === $reytd_state ) {
				/* translators: %s: a date and time */
				echo esc_html( sprintf( __( 'Finished on %s.', 'reytd-reviews-for-woocommerce' ), $reytd_finished ) );
			} elseif ( 'stopped' === $reytd_state ) {
				echo esc_html( $reytd_stopped[ (string) ( $reytd_request['stopped_reason'] ?? '' ) ] ?? __( 'Stopped.', 'reytd-reviews-for-woocommerce' ) );
			} elseif ( 'failed' === $reytd_state ) {
				esc_html_e( 'Something went wrong in Reytd, so it stopped.', 'reytd-reviews-for-woocommerce' );
			} else {
				/* translators: %s: a state Reytd named that the plugin doesn't know yet, shown as "other" */
				echo esc_html( sprintf( __( 'State: %s.', 'reytd-reviews-for-woocommerce' ), $reytd_other ) );
			}
			?>
		</p>
		<?php if ( array() !== $reytd_emails ) : ?>
			<ul class="reytd-order-box__list">
				<?php foreach ( $reytd_emails as $reytd_email ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: "Request" or "Reminder", 2: how its delivery went, e.g. "delivered" */
								__( '%1$s: %2$s', 'reytd-reviews-for-woocommerce' ),
								$reytd_email_types[ (string) ( $reytd_email['type'] ?? '' ) ] ?? __( 'Email', 'reytd-reviews-for-woocommerce' ),
								$reytd_email_statuses[ (string) ( $reytd_email['status'] ?? '' ) ] ?? $reytd_other
							)
						);
						?>
						<?php $reytd_at = OrderBox::time( $reytd_email['at'] ?? null ); ?>
						<?php if ( '' !== $reytd_at ) : ?>
							<span class="reytd-order-box__muted reytd-order-box__time"><?php echo esc_html( $reytd_at ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( null !== $reytd_blocked ) : ?>
		<p class="reytd-order-box__warning">
			<?php
			$reytd_reason = $reytd_blocked_reasons[ (string) ( $reytd_blocked['reason'] ?? '' ) ] ?? $reytd_other;
			$reytd_since  = OrderBox::time( $reytd_blocked['since'] ?? null );
			echo esc_html(
				'' === $reytd_since
					/* translators: %s: why, e.g. "the customer unsubscribed" */
					? sprintf( __( 'Reytd doesn’t email this address: %s.', 'reytd-reviews-for-woocommerce' ), $reytd_reason )
					/* translators: 1: why, e.g. "the customer unsubscribed", 2: since when */
					: sprintf( __( 'Reytd doesn’t email this address: %1$s (%2$s).', 'reytd-reviews-for-woocommerce' ), $reytd_reason, $reytd_since )
			);
			?>
		</p>
	<?php endif; ?>

	<?php if ( array() !== $reytd_products ) : ?>
		<h4 class="reytd-order-box__heading"><?php esc_html_e( 'Ratings', 'reytd-reviews-for-woocommerce' ); ?></h4>
		<ul class="reytd-order-box__list reytd-order-box__products">
			<?php foreach ( $reytd_products as $reytd_product_id => $reytd_name ) : ?>
				<li>
					<span class="reytd-order-box__product"><?php echo esc_html( $reytd_name ); ?></span>
					<?php
					$reytd_review = $reytd_reviews[ (string) $reytd_product_id ] ?? null;
					$reytd_rating = is_array( $reytd_review ) ? (int) ( $reytd_review['rating'] ?? 0 ) : 0;
					?>
					<?php if ( $reytd_rating >= 1 && $reytd_rating <= 5 ) : ?>
						<?php /* translators: %d: the stars given, 1 to 5 */ ?>
						<span class="reytd-order-box__stars" role="img" aria-label="<?php echo esc_attr( sprintf( __( 'Rated %d out of 5', 'reytd-reviews-for-woocommerce' ), $reytd_rating ) ); ?>"><?php echo esc_html( str_repeat( '★', $reytd_rating ) . str_repeat( '☆', 5 - $reytd_rating ) ); ?></span>
						<?php if ( 'pending' === ( $reytd_review['status'] ?? '' ) ) : ?>
							<span class="reytd-order-box__muted"><?php esc_html_e( 'waiting for you to approve it', 'reytd-reviews-for-woocommerce' ); ?></span>
						<?php elseif ( 'hidden' === ( $reytd_review['status'] ?? '' ) ) : ?>
							<span class="reytd-order-box__muted"><?php esc_html_e( 'hidden', 'reytd-reviews-for-woocommerce' ); ?></span>
						<?php endif; ?>
					<?php else : ?>
						<span class="reytd-order-box__muted"><?php esc_html_e( 'Not reviewed yet', 'reytd-reviews-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
<?php else : ?>
	<p><?php esc_html_e( 'Sent to Reytd.', 'reytd-reviews-for-woocommerce' ); ?></p>
	<p class="reytd-order-box__muted">
		<?php esc_html_e( 'On Reytd’s Pro plan, this box shows the order’s review request, how its emails went and the ratings.', 'reytd-reviews-for-woocommerce' ); ?>
		<a href="<?php echo esc_url( OrderBox::PRICING_URL ); ?>" target="_blank" rel="noopener">
			<?php esc_html_e( 'See the plans', 'reytd-reviews-for-woocommerce' ); ?>
			<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'reytd-reviews-for-woocommerce' ); ?></span>
		</a>
	</p>
<?php endif; ?>

<?php if ( '' !== $reytd_app_url ) : ?>
	<p class="reytd-order-box__footer">
		<a class="button" href="<?php echo esc_url( $reytd_app_url ); ?>" target="_blank" rel="noopener">
			<?php esc_html_e( 'Open in Reytd', 'reytd-reviews-for-woocommerce' ); ?>
			<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'reytd-reviews-for-woocommerce' ); ?></span>
		</a>
	</p>
<?php endif; ?>
