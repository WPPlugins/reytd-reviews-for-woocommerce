<?php
/**
 * WooCommerce › Settings › Reytd.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce\Admin;

use Reytd\WooCommerce\Widgets\Settings as WidgetSettings;
use WC_Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's tab in WooCommerce's settings. The connection section has its own form actions
 * (admin-post.php), since connecting is an action, not a setting to save.
 */
final class SettingsPage extends WC_Settings_Page {

	public const ID = 'reytd';

	public function __construct() {
		$this->id    = self::ID;
		$this->label = __( 'Reytd', 'reytd-reviews-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_own_sections() {
		return array(
			''        => __( 'Connection', 'reytd-reviews-for-woocommerce' ),
			'widgets' => __( 'Widgets', 'reytd-reviews-for-woocommerce' ),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	protected function get_settings_for_widgets_section() {
		return WidgetSettings::fields();
	}

	public function output() {
		global $current_section, $hide_save_button;

		echo '<div class="reytd-admin">';
		require __DIR__ . '/views/header.php';

		if ( '' !== $current_section ) {
			echo '<div class="reytd-cards"><section class="reytd-card reytd-card--wide reytd-card--settings">';
			parent::output();
			echo '</section></div></div>';

			return;
		}

		$hide_save_button = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own switch for its Save button.

		Notices::output();
		require __DIR__ . '/views/connection.php';
		echo '</div>';
	}

	/**
	 * The tab's styles, on the tab only, and the script that keeps the Sync card up to date, on
	 * its Connection section only.
	 */
	public static function enqueue_assets( string $hook ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which tab and section are open.
		$tab     = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$section = sanitize_key( wp_unslash( $_GET['section'] ?? '' ) );
		// phpcs:enable

		if ( 'woocommerce_page_wc-settings' !== $hook || self::ID !== $tab ) {
			return;
		}

		wp_enqueue_style( 'reytd-admin', plugins_url( 'assets/admin.css', REYTD_WC_FILE ), array(), REYTD_WC_VERSION );

		if ( '' !== $section ) {
			return;
		}

		wp_enqueue_script(
			'reytd-admin',
			plugins_url( 'assets/admin.js', REYTD_WC_FILE ),
			array( 'jquery', 'heartbeat', 'wp-a11y' ),
			REYTD_WC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * The settings tab's address, optionally of one section.
	 */
	public static function url( string $section = '' ): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::ID . ( '' === $section ? '' : '&section=' . $section ) );
	}
}
