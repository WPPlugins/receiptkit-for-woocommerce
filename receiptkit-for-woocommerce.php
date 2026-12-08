<?php
/**
 * Plugin Name:       ReceiptKit for WooCommerce
 * Plugin URI:        https://www.receiptkit.io/docs/woocommerce?utm_source=woocommerce-plugin&utm_medium=plugin&utm_campaign=plugin-uri
 * Description:        Print designed receipts for online orders on thermal printers. Print from your browser for free on any printer with a driver, or add the Receipt Bridge for silent automatic printing. Pre-made, custom-designed, or AI-generated templates.
 * Version:           1.11.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            ReceiptKit
 * Author URI:        https://www.receiptkit.io
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       receiptkit-for-woocommerce
 * Domain Path:       /languages
 *
 * WC requires at least: 8.0
 * WC tested up to:      11.1
 *
 * @package ReceiptKit_WooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RKWC_VERSION', '1.11.1' );

// Version of ReceiptKit's hosted browser-print renderer this plugin loads
// (the path is versioned, so a plugin release always gets the build it was
// tested with). See readme "External services".
define( 'RKWC_BROWSER_PRINT_VERSION', '1.0.0' );
define( 'RKWC_PLUGIN_FILE', __FILE__ );
define( 'RKWC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'RKWC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'RKWC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Default ReceiptKit cloud endpoint. Overridable via the settings screen so
// staging/self-hosted deployments can point elsewhere.
define( 'RKWC_DEFAULT_API_BASE', 'https://www.receiptkit.io' );

/**
 * Declare High-Performance Order Storage (HPOS) compatibility.
 *
 * This plugin only reads orders through the abstract CRUD API
 * (wc_get_order + WC_Order getters), so it is compatible with both the
 * legacy post storage and HPOS custom tables.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				RKWC_PLUGIN_FILE,
				true
			);
		}
	}
);

/**
 * Load the translations bundled in languages/. WordPress.org language packs
 * (wp-content/languages/plugins/) are loaded automatically and take
 * precedence; this only adds the plugin's own .mo files as a fallback.
 */
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'receiptkit-for-woocommerce', false, dirname( RKWC_PLUGIN_BASENAME ) . '/languages' );
	}
);

/**
 * Boot the plugin once all plugins (including WooCommerce) are loaded.
 */
add_action(
	'plugins_loaded',
	static function () {
		// Hard dependency: WooCommerce must be active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'ReceiptKit for WooCommerce requires WooCommerce to be installed and active.', 'receiptkit-for-woocommerce' );
					echo '</p></div>';
				}
			);
			return;
		}

		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-api-client.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rules.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rules-sync.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-integration-orderable.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-order-mapper.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-store-logo.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-store-sample.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-store-setup.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rule-context.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rule-evaluator.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rule-catalog.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-rule-engine.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-bridge-status.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-print-log.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-print-delivery.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-template-cache.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-browser-print.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-order-ui.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-print-health.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-order-picker.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-connect.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-settings.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-feedback.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-diagnostics.php';
		require_once RKWC_PLUGIN_DIR . 'includes/class-rk-plugin.php';

		RKWC_Plugin::instance();
	}
);
