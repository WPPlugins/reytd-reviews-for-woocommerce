<?php
/**
 * Removes everything the plugin stored when it's deleted: its options, its marks on products and
 * orders, and its queued jobs. Reytd keeps what was sent; the store deletes it there.
 *
 * @package Reytd\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'reytd_connection', 'reytd_sync_log', 'reytd_backfill', 'reytd_backfill_order_ids', 'reytd_replace_reviews', 'reytd_stars_under_title', 'reytd_reviews_placement', 'reytd_version', 'reytd_resend_pending' ) as $reytd_option ) {
	delete_option( $reytd_option );
}

delete_post_meta_by_key( '_reytd_synced_hash' );

if ( function_exists( 'wc_get_orders' ) ) {
	$reytd_keys = array( '_reytd_synced_hash', '_reytd_fulfillments', '_reytd_cancelled_at', '_reytd_too_old', '_reytd_locale', '_reytd_returns', '_reytd_return_refused', '_reytd_custom_returns' );

	foreach ( $reytd_keys as $reytd_key ) {
		do {
			$reytd_orders = wc_get_orders(
				array(
					'limit'      => 200,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once, on uninstall.
					'meta_query' => array(
						array(
							'key'     => $reytd_key,
							'compare' => 'EXISTS',
						),
					),
				)
			);

			foreach ( $reytd_orders as $reytd_order ) {
				$reytd_order->delete_meta_data( $reytd_key );
				$reytd_order->save_meta_data();
			}

			$reytd_more = 200 === count( $reytd_orders );
		} while ( $reytd_more );
	}
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'reytd' );
}
