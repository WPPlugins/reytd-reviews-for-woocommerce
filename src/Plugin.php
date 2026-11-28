<?php
/**
 * Boots the plugin.
 *
 * @package Reytd\WooCommerce
 */

namespace Reytd\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Reytd\WooCommerce\Admin\ConnectionActions;
use Reytd\WooCommerce\Admin\OrderBox;
use Reytd\WooCommerce\Admin\RefundNote;
use Reytd\WooCommerce\Admin\SettingsPage;
use Reytd\WooCommerce\Admin\SyncCard;
use Reytd\WooCommerce\Sync\Backfill;
use Reytd\WooCommerce\Sync\Orders;
use Reytd\WooCommerce\Sync\Products;
use Reytd\WooCommerce\Sync\Upgrade;
use Reytd\WooCommerce\Widgets\Blocks;
use Reytd\WooCommerce\Widgets\Widgets;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );
		add_action( 'woocommerce_loaded', array( self::class, 'start' ) );
	}

	/**
	 * Everything else needs WooCommerce, so it starts once WooCommerce has loaded.
	 */
	public static function start(): void {
		Products::register();
		Orders::register();
		Backfill::register();
		Upgrade::register();
		Widgets::register();
		Blocks::register();
		Privacy::register();

		if ( is_admin() ) {
			add_filter( 'woocommerce_get_settings_pages', array( self::class, 'add_settings_page' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( REYTD_WC_FILE ), array( self::class, 'add_settings_link' ) );
			add_action( 'admin_enqueue_scripts', array( SettingsPage::class, 'enqueue_assets' ) );
			SyncCard::register();
			ConnectionActions::register();
			RefundNote::register();
			OrderBox::register();
		}
	}

	/**
	 * Orders are read through WooCommerce's CRUD only, so they work in HPOS and the posts table alike.
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', REYTD_WC_FILE, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', REYTD_WC_FILE, true );
		}
	}

	/**
	 * @param array<int, mixed> $pages
	 * @return array<int, mixed>
	 */
	public static function add_settings_page( array $pages ): array {
		$pages[] = new SettingsPage();

		return $pages;
	}

	/**
	 * @param array<string, string> $links
	 * @return array<string, string>
	 */
	public static function add_settings_link( array $links ): array {
		return array(
			'settings' => sprintf( '<a href="%s">%s</a>', esc_url( SettingsPage::url() ), esc_html__( 'Settings', 'reytd-reviews-for-woocommerce' ) ),
		) + $links;
	}
}
