<?php
/**
 * How syncing with Reytd is going: the first sync, the last send, queued and failed jobs, and
 * recent problems. While something is sending (`data-sending`, Backfill::sending()),
 * assets/admin.js brings what changed up to date on WordPress's Heartbeat (SyncCard).
 *
 * @package Reytd\WooCommerce
 */

use Reytd\WooCommerce\Admin\ConnectionActions;
use Reytd\WooCommerce\Admin\RefundNote;
use Reytd\WooCommerce\Connection;
use Reytd\WooCommerce\Jobs;
use Reytd\WooCommerce\Sync\Backfill;
use Reytd\WooCommerce\Sync\Log;

defined( 'ABSPATH' ) || exit;

// Which parts are sending before what they say: a job finishing in between then costs one more
// beat, not a false "stopped".
$reytd_sending   = Backfill::sending();
$reytd_backfill  = Backfill::status();
$reytd_can_send  = Connection::can_send();
$reytd_jobs      = Jobs::counts();
$reytd_last_sent = Log::last_sent();
$reytd_problems  = array_slice( Log::problems(), 0, 5 );
$reytd_jobs_url  = admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=' . Jobs::GROUP );

/**
 * One part of the first sync: its state, an icon for it, and what to say about it. "Running"
 * with no job left to run it stopped, too: the connection was lost, or its job died.
 *
 * @return array{0: string, 1: string, 2: string}
 */
$reytd_part = static function ( ?array $part, bool $sending ) use ( $reytd_can_send ): array {
	$sent    = (int) ( $part['sent'] ?? 0 );
	$state   = $part['state'] ?? '';
	$stopped = array( 'failed', 'dashicons-warning', __( 'Stopped: Reytd couldn’t be reached, or the token stopped working', 'reytd-reviews-for-woocommerce' ) );

	if ( 'running' === $state && ! $sending ) {
		return $reytd_can_send
			? array( 'failed', 'dashicons-warning', __( 'Stopped before it finished: send it again', 'reytd-reviews-for-woocommerce' ) )
			: $stopped;
	}

	return match ( $state ) {
		/* translators: %s: how many were sent so far */
		'running' => array( 'running', 'dashicons-update', sprintf( __( 'Sending… %s so far', 'reytd-reviews-for-woocommerce' ), number_format_i18n( $sent ) ) ),
		/* translators: %s: how many were sent */
		'done'    => array( 'done', 'dashicons-yes-alt', sprintf( __( 'Done: %s sent', 'reytd-reviews-for-woocommerce' ), number_format_i18n( $sent ) ) ),
		'failed'  => $stopped,
		default   => array( 'waiting', 'dashicons-clock', __( 'Not started', 'reytd-reviews-for-woocommerce' ) ),
	};
};

$reytd_rows = array(
	array(
		__( 'Products', 'reytd-reviews-for-woocommerce' ),
		$reytd_part( $reytd_backfill['products'] ?? null, $reytd_sending['products'] ),
		ConnectionActions::RESYNC_PRODUCTS,
		__( 'Send every product again', 'reytd-reviews-for-woocommerce' ),
	),
	array(
		__( 'Orders', 'reytd-reviews-for-woocommerce' ),
		$reytd_part( $reytd_backfill['orders'] ?? null, $reytd_sending['orders'] ),
		ConnectionActions::RESYNC_ORDERS,
		__( 'Send the last 30 days’ orders again', 'reytd-reviews-for-woocommerce' ),
	),
);
?>
<section class="reytd-card" id="reytd-sync"<?php echo in_array( true, $reytd_sending, true ) ? ' data-sending' : ''; ?>>
	<h2><?php esc_html_e( 'Sync', 'reytd-reviews-for-woocommerce' ); ?></h2>
	<p class="reytd-card__lead"><?php esc_html_e( 'New and changed products and orders are sent as they happen, in the background.', 'reytd-reviews-for-woocommerce' ); ?></p>

	<?php foreach ( $reytd_rows as list( $reytd_label, list( $reytd_state, $reytd_icon, $reytd_text ), $reytd_action, $reytd_button ) ) : ?>
		<?php
		/* translators: what a screen reader says when a part finishes. 1: Products or Orders, 2: how it went, e.g. "Done: 17 sent" */
		$reytd_said = sprintf( __( '%1$s: %2$s.', 'reytd-reviews-for-woocommerce' ), $reytd_label, $reytd_text );
		?>
		<div class="reytd-sync-row reytd-sync-row--<?php echo esc_attr( $reytd_state ); ?>" data-said="<?php echo esc_attr( $reytd_said ); ?>">
			<span class="reytd-sync-row__icon dashicons <?php echo esc_attr( $reytd_icon ); ?>" aria-hidden="true"></span>
			<div class="reytd-sync-row__text">
				<strong><?php echo esc_html( $reytd_label ); ?></strong>
				<span><?php echo esc_html( $reytd_text ); ?></span>
			</div>
			<?php ConnectionActions::button( $reytd_action, $reytd_button ); ?>
		</div>
	<?php endforeach; ?>

	<p class="reytd-note"><?php esc_html_e( 'The first sync sends the last 30 days’ orders: Reytd doesn’t take older ones.', 'reytd-reviews-for-woocommerce' ); ?></p>
	<p class="reytd-note">
		<?php esc_html_e( 'Refunded products aren’t asked about, sent back or kept. A refund of an amount only, or of shipping or a fee, changes nothing.', 'reytd-reviews-for-woocommerce' ); ?>
		<a href="<?php echo esc_url( RefundNote::GUIDE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How refunds count', 'reytd-reviews-for-woocommerce' ); ?></a>
	</p>

	<dl class="reytd-facts">
		<dt><?php esc_html_e( 'Last sent', 'reytd-reviews-for-woocommerce' ); ?></dt>
		<dd>
			<?php
			echo esc_html(
				null === $reytd_last_sent
					? __( 'Nothing yet', 'reytd-reviews-for-woocommerce' )
					/* translators: %s: a time span, e.g. "5 minutes" */
					: sprintf( __( '%s ago', 'reytd-reviews-for-woocommerce' ), human_time_diff( $reytd_last_sent ) )
			);
			?>
		</dd>
		<dt><?php esc_html_e( 'Background jobs', 'reytd-reviews-for-woocommerce' ); ?></dt>
		<dd>
			<?php
			printf(
				/* translators: 1: jobs waiting, 2: jobs failed */
				esc_html__( '%1$s waiting, %2$s failed.', 'reytd-reviews-for-woocommerce' ),
				esc_html( number_format_i18n( $reytd_jobs['pending'] ) ),
				esc_html( number_format_i18n( $reytd_jobs['failed'] ) )
			);
			?>
			<a href="<?php echo esc_url( $reytd_jobs_url ); ?>"><?php esc_html_e( 'See them in Scheduled Actions', 'reytd-reviews-for-woocommerce' ); ?></a>
		</dd>
	</dl>
</section>

<?php if ( array() !== $reytd_problems ) : ?>
	<section class="reytd-card reytd-card--wide" id="reytd-not-sent">
		<h2><?php esc_html_e( 'Not sent', 'reytd-reviews-for-woocommerce' ); ?></h2>
		<p class="reytd-card__lead"><?php esc_html_e( 'All of them are in WooCommerce › Status › Logs, under “reytd”.', 'reytd-reviews-for-woocommerce' ); ?></p>
		<ul class="reytd-problems">
			<?php foreach ( $reytd_problems as $reytd_problem_row ) : ?>
				<li>
					<strong><?php echo esc_html( $reytd_problem_row['what'] ); ?></strong>:
					<?php echo esc_html( $reytd_problem_row['message'] ); ?>
					<time>
						<?php
						/* translators: %s: a time span, e.g. "5 minutes" */
						echo esc_html( sprintf( __( '%s ago', 'reytd-reviews-for-woocommerce' ), human_time_diff( $reytd_problem_row['at'] ) ) );
						?>
					</time>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
