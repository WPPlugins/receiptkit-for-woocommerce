<?php
/**
 * Main plugin orchestrator (singleton).
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Plugin {

	const OPTION_KEY = 'rkwc_options';

	/** @var RKWC_Plugin|null */
	private static $instance = null;

	/** @var RKWC_Settings */
	private $settings;

	/**
	 * Singleton accessor.
	 *
	 * @return RKWC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$options = self::get_options();

		// Third-party integrations. Each one no-ops unless its plugin is active.
		RKWC_Integration_Orderable::register();

		// Admin settings UI.
		// One-click "Connect with ReceiptKit" (admin-post handlers).
		$connect = new RKWC_Connect( $options );
		$connect->register();

		// Order lookups for the Templates tab's "Show with: An order" picker.
		$picker = new RKWC_Order_Picker();
		$picker->register();

		// "Setting up your receipts" after connecting (store preview data + logo).
		$setup = new RKWC_Store_Setup();
		$setup->register();

		$this->settings = new RKWC_Settings( $options );
		$this->settings->register();

		// Rule engine: evaluates every enabled rule's When/If and prints its single
		// destination, and registers per-rule "Order actions" for manual/reprintable
		// rules.
		$engine = new RKWC_Rule_Engine( $options );
		$engine->register();

		// A read-only copy of the rules on the ReceiptKit account (dashboard + support).
		$rules_sync = new RKWC_Rules_Sync();
		$rules_sync->register();

		// Support: the deactivation feedback dialog and "Send diagnostics".
		( new RKWC_Feedback() )->register();
		( new RKWC_Diagnostics() )->register();

		// Live device status on the settings page (browser MQTT). Powers the
		// devices overview panel and the per-rule health in the rules table.
		// Self-contained — remove this block, includes/class-rk-bridge-status.php,
		// assets/js/bridge-status.js and assets/js/vendor/mqtt.min.js to fully remove.
		$bridge_status = new RKWC_Bridge_Status( $options );
		$bridge_status->register();

		// Browser printing: the hidden "Print receipt" page (renders the designed
		// receipt in the browser via ReceiptKit's hosted renderer and prints
		// through the OS dialog) plus the order-screen meta box, list action, and
		// print history.
		$browser_print = new RKWC_Browser_Print( $options );
		$browser_print->register();

		$order_ui = new RKWC_Order_UI( $options, $browser_print );
		$order_ui->register();

		// "Your auto-print rule is on, but no printer is connected": a warning on
		// every admin page, from a state cached for an hour (never an API call
		// inline on an ordinary admin page).
		( new RKWC_Print_Health( $options ) )->register();

		// "Settings" link on the Plugins screen.
		add_filter( 'plugin_action_links_' . RKWC_PLUGIN_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Default option values merged with stored ones.
	 *
	 * @return array
	 */
	public static function get_options() {
		$defaults = array(
			'api_base'          => RKWC_DEFAULT_API_BASE,
			'api_key'           => '',
			'meta_keys'         => array(),
			// Leave out item options the product name already shows (RKWC_Order_Mapper::split_item_meta).
			'hide_name_options' => true,
			// Custom item fields: item meta keys sent as their own item fields.
			'item_meta_keys'    => array(),
			// A variation's options as their own `variant` item field.
			'variant_field'     => false,
		);
		$stored  = get_option( self::OPTION_KEY, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$options = wp_parse_args( $stored, $defaults );

		// Rules are the new home for what/where/when to print. Legacy single-route
		// installs are migrated in-memory until the merchant saves via the new UI.
		$options['rules'] = RKWC_Rules::from_options( $stored );

		return $options;
	}

	/**
	 * Add a Settings link to the plugin row.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url  = admin_url( 'admin.php?page=receiptkit-woocommerce' );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'receiptkit-for-woocommerce' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}
}
