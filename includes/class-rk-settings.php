<?php
/**
 * Settings screen (WooCommerce → ReceiptKit).
 *
 * Two writers persist the single option array:
 *   - the classic options.php form saves the Connection + Advanced fields
 *     (api_key, api_base) and preserves the rules untouched;
 *   - the reactive rule builder autosaves the `rules[]` via wp_ajax_rkwc_save_rules
 *     and preserves the connection fields untouched.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Settings {

	const PAGE_SLUG    = 'receiptkit-woocommerce';
	const OPTION_GROUP = 'rkwc_settings_group';

	/** @var array */
	private $options;

	/** @var array|WP_Error|null Cached org config (bridges/printers/templates) for this request. */
	private $config_cache = null;

	/** @var string Admin page hook suffix, for scoping asset enqueues. */
	private $hook_suffix = '';

	/**
	 * @param array $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Wire up admin hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'wp_ajax_rkwc_test_print', array( $this, 'ajax_test_print' ) );
		add_action( 'wp_ajax_rkwc_load_lists', array( $this, 'ajax_load_lists' ) );
		add_action( 'wp_ajax_rkwc_save_rules', array( $this, 'ajax_save_rules' ) );
		add_action( 'wp_ajax_rkwc_test_rule', array( $this, 'ajax_test_rule' ) );
		add_action( 'wp_ajax_rkwc_get_template', array( $this, 'ajax_get_template' ) );
		add_action( 'admin_post_rkwc_printer_request', array( $this, 'handle_printer_request' ) );
		add_action( 'admin_post_rkwc_dismiss_nudge', array( $this, 'handle_dismiss_nudge' ) );
		add_action( 'admin_post_rkwc_update_previews', array( $this, 'handle_update_previews' ) );
		add_action( 'admin_post_rkwc_add_starters', array( $this, 'handle_add_starters' ) );
		add_action( 'wp_ajax_rkwc_store_sample_templates', array( $this, 'ajax_store_sample_templates' ) );
		add_action( 'wp_ajax_rkwc_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_test_notice' ) );
	}

	/**
	 * Add the submenu under WooCommerce.
	 */
	public function add_menu() {
		$this->hook_suffix = add_submenu_page(
			'woocommerce',
			__( 'ReceiptKit', 'receiptkit-for-woocommerce' ),
			__( 'ReceiptKit', 'receiptkit-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue the settings-page assets. Scoped to our page only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		if ( '' === $this->hook_suffix || $hook !== $this->hook_suffix ) {
			return;
		}

		$css_path = RKWC_PLUGIN_DIR . 'assets/css/admin.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : RKWC_VERSION;
		wp_enqueue_style( 'rkwc-admin', RKWC_PLUGIN_URL . 'assets/css/admin.css', array(), $css_ver );

		$admin_js_path = RKWC_PLUGIN_DIR . 'assets/js/admin.js';
		$admin_js_ver  = file_exists( $admin_js_path ) ? (string) filemtime( $admin_js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-admin', RKWC_PLUGIN_URL . 'assets/js/admin.js', array(), $admin_js_ver, true );

		$config = $this->get_config();

		// Tabs + the Templates tab's preview workspace. Previews render in the
		// browser with ReceiptKit's hosted renderer (same script the print page
		// loads) through the shared receipt-preview.js; the scripts wait for its
		// global, so the tabs still work if that script cannot load.
		$base = $this->api_base();
		wp_enqueue_script( RKWC_Browser_Print::SCRIPT_HANDLE, RKWC_Browser_Print::script_url( $base ), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- path is versioned.
		$preview_handle = ( new RKWC_Browser_Print( $this->options ) )->register_preview_script(
			array(
				// The Templates tab's order picker (RKWC_Order_Picker).
				'pickerAction' => RKWC_Order_Picker::ACTION,
				'pickerNonce'  => RKWC_Order_Picker::nonce(),
			)
		);
		$tabs_js_path = RKWC_PLUGIN_DIR . 'assets/js/templates-tab.js';
		$tabs_js_ver  = file_exists( $tabs_js_path ) ? (string) filemtime( $tabs_js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-templates-tab', RKWC_PLUGIN_URL . 'assets/js/templates-tab.js', array( $preview_handle ), $tabs_js_ver, true );
		if ( RKWC_Store_Setup::is_pending() ) {
			$setup_js_path = RKWC_PLUGIN_DIR . 'assets/js/store-setup.js';
			wp_enqueue_script( 'rkwc-store-setup', RKWC_PLUGIN_URL . 'assets/js/store-setup.js', array( $preview_handle ), file_exists( $setup_js_path ) ? (string) filemtime( $setup_js_path ) : RKWC_VERSION, true );
			wp_localize_script( 'rkwc-store-setup', 'rkwcSetup', RKWC_Store_Setup::script_config( $base ) );
		}
		$tpl_list = array();
		foreach ( $this->config_list( $config, 'templates' ) as $t ) {
			if ( ! empty( $t['id'] ) ) {
				$tpl_list[] = array(
					'id'   => (string) $t['id'],
					'name' => ! empty( $t['name'] ) ? (string) $t['name'] : (string) $t['id'],
				);
			}
		}
		wp_localize_script(
			'rkwc-templates-tab',
			'rkwcTemplates',
			array(
				'defaultTemplate' => self::default_template_id( $this->options, $tpl_list ),
				'i18n'            => array(
					'rendering'   => __( 'Rendering…', 'receiptkit-for-woocommerce' ),
					'loading'     => __( 'Loading…', 'receiptkit-for-woocommerce' ),
					'error'       => __( 'Error:', 'receiptkit-for-woocommerce' ),
					'renderError' => __( 'The preview could not be drawn. You can still open the print page.', 'receiptkit-for-woocommerce' ),
					'enterNumber' => __( 'Enter an order number.', 'receiptkit-for-woocommerce' ),
					'pickOrder'   => __( 'Choose an order to preview it.', 'receiptkit-for-woocommerce' ),
					'viewSample'  => __( 'View with sample data', 'receiptkit-for-woocommerce' ),
					'noOrders'    => __( 'No recent orders found.', 'receiptkit-for-woocommerce' ),
					/* translators: %s: order number. */
					'orderN'      => __( 'Order #%s', 'receiptkit-for-woocommerce' ),
					/* translators: 1: template name, 2: order number. */
					'altOrder'    => __( '%1$s with order #%2$s', 'receiptkit-for-woocommerce' ),
					/* translators: %s: template name. */
					'altSample'   => __( '%s with sample data', 'receiptkit-for-woocommerce' ),
					// "Update previews from my store": the template picker.
					'pickLoading' => __( 'Loading your templates…', 'receiptkit-for-woocommerce' ),
					'pickNone'    => __( 'No WooCommerce templates found.', 'receiptkit-for-woocommerce' ),
					'pickHint'    => __( 'Pre-selected: templates that still show made-up starter examples. Templates with preview data you chose yourself are not.', 'receiptkit-for-woocommerce' ),
					'pickAll'     => __( 'Select all', 'receiptkit-for-woocommerce' ),
					'pickClear'   => __( 'Select none', 'receiptkit-for-woocommerce' ),
					'pickSubmit'  => __( 'Update selected templates', 'receiptkit-for-woocommerce' ),
					'pickCancel'  => __( 'Cancel', 'receiptkit-for-woocommerce' ),
				),
				'previewsAction' => 'rkwc_store_sample_templates',
				'previewsNonce'  => wp_create_nonce( 'rkwc_store_sample_templates' ),
				'dismissNonce'   => wp_create_nonce( 'rkwc_dismiss_notice' ),
			)
		);

		wp_localize_script(
			'rkwc-admin',
			'rkwcLists',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'rkwc_load_lists' ),
				'connecting'     => __( 'Connecting…', 'receiptkit-for-woocommerce' ),
				'refreshing'     => __( 'Refreshing…', 'receiptkit-for-woocommerce' ),
				'connected'      => __( 'Connected — your bridges, printers and templates are loaded below.', 'receiptkit-for-woocommerce' ),
				'refreshed'      => __( 'Lists refreshed.', 'receiptkit-for-woocommerce' ),
				'failed'         => __( 'Could not connect:', 'receiptkit-for-woocommerce' ),
				'noKey'          => __( 'Enter your public key first.', 'receiptkit-for-woocommerce' ),
				'unknown'        => __( 'Unknown error.', 'receiptkit-for-woocommerce' ),
			)
		);

		// Everything the rule builder needs: the current rules, the org's lists,
		// the field/operator/recipe catalog, and its save/test endpoints.
		wp_localize_script(
			'rkwc-admin',
			'rkwcRules',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'saveNonce'      => wp_create_nonce( 'rkwc_save_rules' ),
				'testNonce'      => wp_create_nonce( 'rkwc_test_rule' ),
				'testPrintNonce' => wp_create_nonce( 'rkwc_test_print_ajax' ),
				// Sample-receipt print page (opens in a new tab); JS appends
				// template, printer and autoprint.
				'browserPrintUrl' => RKWC_Browser_Print::url( array( 'sample' => 1 ) ),
				'rules'      => array_values( $this->options['rules'] ),
				'bridges'    => $this->bridges_for_js( $config ),
				'printers'   => $this->printers_for_js( $config ),
				'templates'  => $this->templates_for_js( $config ),
				'catalog'    => RKWC_Rule_Catalog::to_js(),
				'i18n'       => $this->builder_i18n(),
			)
		);
	}

	/**
	 * Translatable strings for the rule builder.
	 *
	 * @return array
	 */
	private function builder_i18n() {
		return array(
			'previewPrint'    => __( 'Preview / Print', 'receiptkit-for-woocommerce' ),
			'previewPrintTip' => __( 'Open a sample receipt with this rule’s template and printer already selected — preview it, or print it from there.', 'receiptkit-for-woocommerce' ),
			'saving'          => __( 'Saving…', 'receiptkit-for-woocommerce' ),
			'saved'           => __( 'Saved', 'receiptkit-for-woocommerce' ),
			'saveFailed'      => __( 'Could not save:', 'receiptkit-for-woocommerce' ),
			'addRule'         => __( 'Add print rule', 'receiptkit-for-woocommerce' ),
			'addCondition'    => __( 'Add condition', 'receiptkit-for-woocommerce' ),
			'deleteRule'      => __( 'Delete rule', 'receiptkit-for-woocommerce' ),
			'deleteConfirm'   => __( 'Delete this print rule?', 'receiptkit-for-woocommerce' ),
			'duplicate'       => __( 'Duplicate', 'receiptkit-for-woocommerce' ),
			'edit'            => __( 'Edit', 'receiptkit-for-woocommerce' ),
			'done'            => __( 'Done', 'receiptkit-for-woocommerce' ),
			'test'            => __( 'Test', 'receiptkit-for-woocommerce' ),
			'testing'         => __( 'Testing…', 'receiptkit-for-woocommerce' ),
			'testPrint'       => __( 'Test print', 'receiptkit-for-woocommerce' ),
			'testSending'     => __( 'Sending…', 'receiptkit-for-woocommerce' ),
			'testSent'        => __( 'Sent ✓', 'receiptkit-for-woocommerce' ),
			'testFailed'      => __( 'Failed:', 'receiptkit-for-woocommerce' ),
			'testNotReady'    => __( 'Set a bridge, printer and template first', 'receiptkit-for-woocommerce' ),
			'enabled'         => __( 'Enabled', 'receiptkit-for-woocommerce' ),
			'offChip'         => __( 'Off', 'receiptkit-for-woocommerce' ),
			'offDetail'       => __( 'This rule won’t print — switch it on when you’re ready.', 'receiptkit-for-woocommerce' ),
			'newRuleOff'      => __( 'New rules start switched off — set it up, send a test print, then switch it on from the rules table.', 'receiptkit-for-woocommerce' ),
			'allowManual'     => __( 'Also add to the order “Print” actions menu', 'receiptkit-for-woocommerce' ),
			'runOnce'         => __( 'Only once per order', 'receiptkit-for-woocommerce' ),
			'when'            => __( 'When', 'receiptkit-for-woocommerce' ),
			'ifLead'          => __( 'If', 'receiptkit-for-woocommerce' ),
			'thenLead'        => __( 'Then print to', 'receiptkit-for-woocommerce' ),
			'ifAll'           => __( 'Match ALL of these', 'receiptkit-for-woocommerce' ),
			'ifAny'           => __( 'Match ANY of these', 'receiptkit-for-woocommerce' ),
			'matchLead'       => __( 'Print when', 'receiptkit-for-woocommerce' ),
			'noCondTitle'     => __( 'No conditions configured', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order status label, e.g. "Processing". */
			'noCondStatus'    => __( 'This rule prints every time an order changes to %s.', 'receiptkit-for-woocommerce' ),
			'noCondRefunded'  => __( 'This rule prints every time an order is refunded.', 'receiptkit-for-woocommerce' ),
			'noCondCreated'   => __( 'This rule prints every new order once, as soon as it is placed.', 'receiptkit-for-woocommerce' ),
			'createdHint'     => __( 'Prints when the order is placed, before payment is confirmed. Use it when orders stay “Pending payment”, such as pay on delivery or at pickup. For card payments, choose “Order status changes” to Processing so only paid orders print.', 'receiptkit-for-woocommerce' ),
			'noCondManual'    => __( 'This rule prints only when you run it from the order’s “Actions” menu.', 'receiptkit-for-woocommerce' ),
			'noCondAdd'       => __( 'Add a condition to limit it to only some orders.', 'receiptkit-for-woocommerce' ),
			'colField'        => __( 'Field', 'receiptkit-for-woocommerce' ),
			'colOperator'     => __( 'Condition', 'receiptkit-for-woocommerce' ),
			'colValue'        => __( 'Value', 'receiptkit-for-woocommerce' ),
			'selectField'     => __( '— Choose a field —', 'receiptkit-for-woocommerce' ),
			'selectTemplate'  => __( '— Select a template —', 'receiptkit-for-woocommerce' ),
			'selectPrinter'   => __( '— Select a printer —', 'receiptkit-for-woocommerce' ),
			'selectBridge'    => __( '— Select a bridge —', 'receiptkit-for-woocommerce' ),
			'toStatus'        => __( 'to', 'receiptkit-for-woocommerce' ),
			'copies'          => __( 'Copies', 'receiptkit-for-woocommerce' ),
			'drawerLabel'     => __( 'Cash drawer', 'receiptkit-for-woocommerce' ),
			'bridge'          => __( 'Bridge', 'receiptkit-for-woocommerce' ),
			'printer'         => __( 'Printer', 'receiptkit-for-woocommerce' ),
			'template'        => __( 'Template', 'receiptkit-for-woocommerce' ),
			'destination'     => __( 'Print destination', 'receiptkit-for-woocommerce' ),
			'startFromRecipe' => __( 'Start from a recipe', 'receiptkit-for-woocommerce' ),
			'ruleName'        => __( 'Rule name', 'receiptkit-for-woocommerce' ),
			'newRule'         => __( 'New print rule', 'receiptkit-for-woocommerce' ),
			'editRule'        => __( 'Edit print rule', 'receiptkit-for-woocommerce' ),
			'emptyTitle'      => __( 'No print rules yet', 'receiptkit-for-woocommerce' ),
			'emptyBody'       => __( 'A print rule decides what prints, where, and when. Add your first one, or start from a ready-made recipe.', 'receiptkit-for-woocommerce' ),
			'colRule'         => __( 'Rule', 'receiptkit-for-woocommerce' ),
			'colWhen'         => __( 'When', 'receiptkit-for-woocommerce' ),
			'colPrints'       => __( 'Prints to', 'receiptkit-for-woocommerce' ),
			'colStatus'       => __( 'Status', 'receiptkit-for-woocommerce' ),
			'colActions'      => __( 'Actions', 'receiptkit-for-woocommerce' ),
			'notSet'          => __( 'No printer set', 'receiptkit-for-woocommerce' ),
			'checking'        => __( 'Checking…', 'receiptkit-for-woocommerce' ),
			'off'             => __( 'Disabled', 'receiptkit-for-woocommerce' ),
			'notReady'        => __( 'Not ready', 'receiptkit-for-woocommerce' ),
			/* translators: %s: a natural-language list of what's missing, e.g. "bridge, printer and template". */
			'selectMissing'   => __( 'Select a %s', 'receiptkit-for-woocommerce' ),
			'andWord'         => __( 'and', 'receiptkit-for-woocommerce' ),
			'nBridge'         => __( 'bridge', 'receiptkit-for-woocommerce' ),
			'nPrinter'        => __( 'printer', 'receiptkit-for-woocommerce' ),
			'nTemplate'       => __( 'template', 'receiptkit-for-woocommerce' ),
				'templateMissingOption' => __( '⚠ Unavailable template', 'receiptkit-for-woocommerce' ),
				'templateMissingChip'   => __( 'Template unavailable', 'receiptkit-for-woocommerce' ),
				'templateMissingNote'   => __( 'This template isn’t available in your ReceiptKit account (archived, deleted, or from another account, e.g. settings copied from a test site). Orders for this rule may not print: choose a current template.', 'receiptkit-for-woocommerce' ),
			'noPrinterYet'    => __( 'Choose a template and printer', 'receiptkit-for-woocommerce' ),
			'destOnline'      => __( 'Bridge online', 'receiptkit-for-woocommerce' ),
			'destOffline'     => __( 'Bridge offline — start the Receipt Bridge app', 'receiptkit-for-woocommerce' ),
			'oneBridge'       => __( 'One bridge on your account', 'receiptkit-for-woocommerce' ),
			'noPrintersOnBridge' => __( 'No printers on this bridge.', 'receiptkit-for-woocommerce' ),
			'connectFirst'    => __( 'Connect your account above to load your bridges, printers and templates.', 'receiptkit-for-woocommerce' ),
			'testWouldPrint'  => __( 'This rule WOULD print for the tested order.', 'receiptkit-for-woocommerce' ),
			'testWouldNot'    => __( 'This rule would NOT print for the tested order.', 'receiptkit-for-woocommerce' ),
			'testNoOrder'     => __( 'No recent order found to test against.', 'receiptkit-for-woocommerce' ),
			'remove'          => __( 'Remove', 'receiptkit-for-woocommerce' ),
			'whenManual'      => __( 'Manual (order action)', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order status label, e.g. "Processing". */
			'whenStatus'      => __( 'Order → %s', 'receiptkit-for-woocommerce' ),
			'whenRefunded'    => __( 'Order refunded', 'receiptkit-for-woocommerce' ),
			'whenCreated'     => __( 'New order placed', 'receiptkit-for-woocommerce' ),
			/* translators: %d: number of conditions on a print rule. */
			'conditionCount'  => __( 'Conditions: %d', 'receiptkit-for-woocommerce' ),
			'refreshLists'    => __( 'Refresh lists', 'receiptkit-for-woocommerce' ),
			'untitledRule'    => __( '(untitled rule)', 'receiptkit-for-woocommerce' ),
			/* translators: %s: name of the print rule being duplicated. */
			'copyName'        => __( '%s (copy)', 'receiptkit-for-woocommerce' ),
			'close'           => __( 'Close', 'receiptkit-for-woocommerce' ),
			'ruleNamePlaceholder' => __( 'e.g. Order receipt', 'receiptkit-for-woocommerce' ),
			'testRecent'      => __( 'Test against a recent order', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order number. */
			'testedOrder'     => __( '(order %s)', 'receiptkit-for-woocommerce' ),
			'error'           => __( 'Error', 'receiptkit-for-woocommerce' ),
		);
	}

	/**
	 * Shape the config's bridges for the browser: { value, label }.
	 *
	 * @param array|WP_Error|null $config Config result.
	 * @return array
	 */
	private function bridges_for_js( $config ) {
		$out = array();
		foreach ( $this->config_list( $config, 'bridges' ) as $b ) {
			$bid = isset( $b['bridgeId'] ) ? $b['bridgeId'] : '';
			if ( '' === $bid ) {
				continue;
			}
			$out[] = array( 'value' => $bid, 'label' => ! empty( $b['name'] ) ? $b['name'] : $bid );
		}
		return $out;
	}

	/**
	 * Shape the config's printers for the browser: { value, label, bridgeId }.
	 *
	 * @param array|WP_Error|null $config Config result.
	 * @return array
	 */
	private function printers_for_js( $config ) {
		$out = array();
		foreach ( $this->config_list( $config, 'printers' ) as $p ) {
			$endpoint = isset( $p['printerEndpoint'] ) ? $p['printerEndpoint'] : '';
			if ( '' === $endpoint ) {
				continue;
			}
			$label = ! empty( $p['name'] ) ? $p['name'] : $endpoint;
			if ( ! empty( $p['model'] ) ) {
				$label .= ' (' . $p['model'] . ')';
			}
			$out[] = array(
				'value'    => $endpoint,
				'label'    => $label,
				'bridgeId' => isset( $p['bridgeId'] ) ? $p['bridgeId'] : '',
			);
		}
		return $out;
	}

	/**
	 * Shape the config's templates for the browser: { value, label }.
	 *
	 * @param array|WP_Error|null $config Config result.
	 * @return array
	 */
	private function templates_for_js( $config ) {
		$out = array();
		foreach ( $this->config_list( $config, 'templates' ) as $t ) {
			$id = isset( $t['id'] ) ? $t['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			$out[] = array( 'value' => $id, 'label' => ! empty( $t['name'] ) ? $t['name'] : $id );
		}
		return $out;
	}

	/**
	 * Register the single option array + its sanitizer.
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			RKWC_Plugin::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize the stored option. This runs on EVERY update_option() for our key,
	 * not just the Connection/Advanced form submit — register_setting() hooks it
	 * onto sanitize_option_{key}, and admin_init (where we register it) fires on
	 * admin-ajax.php too. So the rule-builder's own AJAX save flows through here as
	 * well, and we must honor the rules it sends:
	 *
	 *   • Full save (AJAX rule builder) — $input carries the rules; trust them.
	 *   • Connection/Advanced form — $input has only api_base/api_key (no rules);
	 *     preserve whatever is already stored so the form never wipes them.
	 *
	 * Reading rules unconditionally from the DB here was the bug: it silently
	 * reverted every rule-builder save back to the previously stored copy.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();

		$api_base = isset( $input['api_base'] ) ? esc_url_raw( trim( $input['api_base'] ) ) : RKWC_DEFAULT_API_BASE;
		if ( '' === $api_base ) {
			$api_base = RKWC_DEFAULT_API_BASE;
		}

		if ( array_key_exists( 'rules', $input ) && is_array( $input['rules'] ) ) {
			$rules = RKWC_Rules::sanitize_rules( $input['rules'] );
		} else {
			$stored = get_option( RKWC_Plugin::OPTION_KEY, array() );
			$rules  = RKWC_Rules::from_options( is_array( $stored ) ? $stored : array() );
		}

		// Extra order fields: the settings form posts a textarea (one meta key per
		// line, optional "| Label"); other writers (the rules AJAX save) omit the
		// field entirely, so preserve whatever is stored.
		if ( array_key_exists( 'meta_keys', $input ) ) {
			$meta_keys = self::sanitize_meta_keys( $input['meta_keys'] );
		} else {
			$stored_mk = get_option( RKWC_Plugin::OPTION_KEY, array() );
			$meta_keys = ( is_array( $stored_mk ) && ! empty( $stored_mk['meta_keys'] ) && is_array( $stored_mk['meta_keys'] ) ) ? $stored_mk['meta_keys'] : array();
		}

		// The settings form always posts it (a hidden 0 before the checkbox);
		// other writers omit it, so keep what is stored (default on).
		if ( array_key_exists( 'hide_name_options', $input ) ) {
			$hide_name_options = ! empty( $input['hide_name_options'] );
		} else {
			$hide_name_options = RKWC_Order_Mapper::hide_name_options();
		}

		// Custom item fields and the Variant field: like the two above, only
		// the settings form posts them; other writers keep what is stored.
		$stored_items = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$stored_items = is_array( $stored_items ) ? $stored_items : array();
		if ( array_key_exists( 'item_meta_keys', $input ) ) {
			$item_meta_keys = self::sanitize_meta_keys( $input['item_meta_keys'] );
		} else {
			$item_meta_keys = ! empty( $stored_items['item_meta_keys'] ) && is_array( $stored_items['item_meta_keys'] ) ? $stored_items['item_meta_keys'] : array();
		}
		if ( array_key_exists( 'variant_field', $input ) ) {
			$variant_field = ! empty( $input['variant_field'] );
		} else {
			$variant_field = ! empty( $stored_items['variant_field'] );
		}

		$api_key = isset( $input['api_key'] ) ? trim( sanitize_text_field( $input['api_key'] ) ) : '';

		// A different key or host means a different org: cached templates are stale.
		$prev = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$prev = is_array( $prev ) ? $prev : array();
		if ( ( isset( $prev['api_key'] ) ? $prev['api_key'] : '' ) !== $api_key || ( isset( $prev['api_base'] ) ? $prev['api_base'] : '' ) !== $api_base ) {
			RKWC_Template_Cache::clear();
			delete_option( RKWC_Browser_Print::LAST_TEMPLATE );
		}

		return array(
			'api_base'          => $api_base,
			'api_key'           => $api_key,
			'rules'             => $rules,
			'meta_keys'         => $meta_keys,
			'hide_name_options' => $hide_name_options,
			'item_meta_keys'    => $item_meta_keys,
			'variant_field'     => $variant_field,
		);
	}

	/**
	 * Normalize the "Extra order fields" textarea into an array of clean
	 * "meta_key" / "meta_key | Label" lines.
	 *
	 * @param mixed $raw Textarea string (or already-parsed array).
	 * @return array
	 */
	private static function sanitize_meta_keys( $raw ) {
		$lines = is_array( $raw ) ? $raw : preg_split( '/[\r\n]+/', (string) $raw );
		$out   = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( sanitize_text_field( (string) $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 50 );
	}

	/**
	 * Fields the store's recent orders actually carry, for the Extra order
	 * fields and Custom item fields pickers. Read here and shown only on this
	 * page: nothing leaves the store until the merchant adds a field and saves
	 * (then only that field's value is sent, with each print). Two small
	 * queries per kind on WooCommerce's own tables; cached for 10 minutes.
	 * Fields already chosen are left in: the picker hides them, so removing
	 * one puts it back in the list.
	 *
	 * @return array{orders: array{total:int, keys:array}, items: array{total:int, keys:array}}
	 */
	private static function field_suggestions() {
		$cached = get_transient( 'rkwc_field_suggestions' );
		if ( is_array( $cached ) && isset( $cached['orders'], $cached['items'] ) ) {
			return $cached;
		}
		$out = array(
			'orders' => self::order_field_suggestions(),
			'items'  => self::item_field_suggestions(),
		);
		set_transient( 'rkwc_field_suggestions', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Order meta keys on the last 100 orders (HPOS orders meta, or post meta
	 * for the legacy store), WooCommerce bookkeeping and fields already sent
	 * on their own left out.
	 *
	 * @return array{total:int, keys:array<int, array{key:string, label:string, example:string, count:int}>}
	 */
	private static function order_field_suggestions() {
		global $wpdb;

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only scan, cached in a transient by the caller.
		if ( $hpos ) {
			$ids  = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' ORDER BY date_created_gmt DESC, id DESC LIMIT 100" );
			$ids  = array_map( 'absint', (array) $ids );
			$rows = empty( $ids ) ? array() : $wpdb->get_results(
				'SELECT order_id AS parent, meta_key, LEFT(meta_value, 300) AS meta_value FROM ' . $wpdb->prefix . 'wc_orders_meta WHERE order_id IN (' . implode( ',', $ids ) . ') ORDER BY order_id DESC, id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer ids only.
				ARRAY_A
			);
		} else {
			$ids  = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status NOT IN ('auto-draft', 'trash') ORDER BY post_date_gmt DESC, ID DESC LIMIT 100" );
			$ids  = array_map( 'absint', (array) $ids );
			$rows = empty( $ids ) ? array() : $wpdb->get_results(
				'SELECT post_id AS parent, meta_key, LEFT(meta_value, 300) AS meta_value FROM ' . $wpdb->postmeta . ' WHERE post_id IN (' . implode( ',', $ids ) . ') ORDER BY post_id DESC, meta_id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer ids only.
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$scan = self::scan_meta_rows( (array) $rows, array( __CLASS__, 'is_internal_meta_key' ) );
		$keys = array();
		foreach ( $scan as $key => $info ) {
			// A key that is already words ("Gift message") is its own label.
			$key    = (string) $key;
			$keys[] = array(
				'key'     => $key,
				'label'   => preg_match( '/[_-]/', $key ) || strtolower( $key ) === $key ? RKWC_Order_Mapper::humanize_meta_key( $key ) : $key,
				'example' => $info['example'],
				'count'   => $info['count'],
			);
		}
		return array(
			'total' => count( $ids ),
			'keys'  => self::sort_suggestions( $keys, 40 ),
		);
	}

	/**
	 * Item meta keys on the last 200 product lines (WooCommerce's order item
	 * tables, the same with HPOS and without), plus the store's global
	 * attributes ("pa_size"). Labels are what WooCommerce shows on the order
	 * ("Size", an add-on's name); the example is the newest line's value.
	 *
	 * @return array{total:int, keys:array<int, array{key:string, label:string, example:string, count:int}>}
	 */
	private static function item_field_suggestions() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only scan, cached in a transient by the caller.
		$ids  = $wpdb->get_col( "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_type = 'line_item' ORDER BY order_item_id DESC LIMIT 200" );
		$ids  = array_map( 'absint', (array) $ids );
		$rows = empty( $ids ) ? array() : $wpdb->get_results(
			'SELECT order_item_id AS parent, meta_key, LEFT(meta_value, 300) AS meta_value FROM ' . $wpdb->prefix . 'woocommerce_order_itemmeta WHERE order_item_id IN (' . implode( ',', $ids ) . ') ORDER BY order_item_id DESC, meta_id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer ids only.
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$scan = self::scan_meta_rows( (array) $rows, array( __CLASS__, 'is_internal_item_meta_key' ) );

		// What WooCommerce shows for the visible keys: read from the newest line
		// carrying each (a few lines at most).
		$shown = array();
		$lines = array();
		foreach ( $scan as $key => $info ) {
			if ( '_' !== substr( (string) $key, 0, 1 ) ) {
				$lines[ $info['parent'] ] = true;
			}
		}
		foreach ( array_slice( array_keys( $lines ), 0, 25 ) as $item_id ) {
			$item = WC_Order_Factory::get_order_item( (int) $item_id );
			if ( ! $item || ! is_callable( array( $item, 'get_formatted_meta_data' ) ) ) {
				continue;
			}
			foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
				if ( ! isset( $shown[ (string) $meta->key ] ) ) {
					$shown[ (string) $meta->key ] = array(
						'label' => RKWC_Order_Mapper::money_text( $meta->display_key ),
						'value' => RKWC_Order_Mapper::money_text( $meta->display_value ),
					);
				}
			}
		}

		$keys = array();
		foreach ( $scan as $key => $info ) {
			$key = (string) $key;
			if ( $info['serialized'] && '_' === substr( $key, 0, 1 ) ) {
				continue; // A hidden list (an add-on plugin's own data): prints nothing as a field.
			}
			// WooCommerce's label, unless it's only the raw slug ("spice-level").
			if ( isset( $shown[ $key ] ) && '' !== $shown[ $key ]['label'] && ( $shown[ $key ]['label'] !== $key || ! preg_match( '/[_-]/', $key ) ) ) {
				$label = $shown[ $key ]['label'];
			} elseif ( 0 === strpos( $key, 'pa_' ) ) {
				$label = wc_attribute_label( $key );
			} else {
				$label = RKWC_Order_Mapper::humanize_meta_key( (string) preg_replace( '/^(attribute_)?(pa_)?/i', '', $key ) );
			}
			$example = isset( $shown[ $key ] ) && '' !== $shown[ $key ]['value'] ? $shown[ $key ]['value'] : $info['example'];
			$keys[ $key ] = array(
				'key'     => $key,
				'label'   => $label,
				'example' => self::shorten( $example ),
				'count'   => $info['count'],
			);
		}

		// The store's global attributes, ordered or not yet.
		foreach ( (array) wc_get_attribute_taxonomies() as $tax ) {
			$key = 'pa_' . (string) $tax->attribute_name;
			if ( ! isset( $keys[ $key ] ) ) {
				$keys[ $key ] = array(
					'key'     => $key,
					'label'   => (string) $tax->attribute_label,
					'example' => '',
					'count'   => 0,
				);
			}
		}

		return array(
			'total' => count( $ids ),
			'keys'  => self::sort_suggestions( array_values( $keys ), 60 ),
		);
	}

	/**
	 * Meta rows (newest parent first) → per key: how many parents carry it, the
	 * newest example and that parent's id.
	 *
	 * @param array    $rows   Rows of { parent, meta_key, meta_value }.
	 * @param callable $hidden Returns true for keys to leave out.
	 * @return array<string, array{count:int, example:string, parent:int, serialized:bool}>
	 */
	private static function scan_meta_rows( array $rows, $hidden ) {
		$scan = array();
		$seen = array();
		foreach ( $rows as $row ) {
			$key    = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
			$parent = isset( $row['parent'] ) ? (int) $row['parent'] : 0;
			if ( '' === $key || isset( $seen[ $parent ][ $key ] ) || call_user_func( $hidden, $key ) ) {
				continue;
			}
			$seen[ $parent ][ $key ] = true;
			$value                   = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
			if ( ! isset( $scan[ $key ] ) ) {
				$serialized   = is_serialized( $value ) || ( strlen( $value ) >= 300 && preg_match( '/^[aOs]:\d+:/', $value ) );
				$scan[ $key ] = array(
					'count'      => 0,
					'example'    => $serialized ? __( '(a list of values)', 'receiptkit-for-woocommerce' ) : self::shorten( wp_strip_all_tags( $value ) ),
					'parent'     => $parent,
					'serialized' => (bool) $serialized,
				);
			}
			++$scan[ $key ]['count'];
		}
		return $scan;
	}

	/**
	 * Most used first, then by label; at most $limit.
	 *
	 * @param array $keys  Suggestions.
	 * @param int   $limit Cap.
	 * @return array
	 */
	private static function sort_suggestions( array $keys, $limit ) {
		usort(
			$keys,
			static function ( $a, $b ) {
				return $b['count'] !== $a['count'] ? $b['count'] - $a['count'] : strcasecmp( $a['label'], $b['label'] );
			}
		);
		return array_slice( $keys, 0, $limit );
	}

	/**
	 * A one-line example, at most 40 characters.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function shorten( $text ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
		return mb_strlen( $text ) > 40 ? mb_substr( $text, 0, 39 ) . '…' : $text;
	}

	/**
	 * Order meta that is WooCommerce bookkeeping, payment-gateway internals, or
	 * already sent as its own field: not useful on a receipt, so the picker
	 * hides it. Kept narrow: a plugin's own keys (_delivery_time, pickup_date)
	 * always show.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_internal_meta_key( $key ) {
		if ( preg_match( '/^_?(wc_|_wc|rkwc_|stripe|ppcp|paypal|wcpay|square|braintree|mollie|klarna|afterpay|payment_|transaction|order_stock|recorded_|new_order_email|download_permissions|cart_hash|cart_discount|edit_lock|edit_last|customer_user|customer_ip_address|created_via|order_version|order_key|order_currency|order_total|order_shipping|order_tax|order_number|prices_include_tax|is_vat_exempt|date_paid|date_completed|paid_date|completed_date|wp_)/i', $key ) ) {
			return true;
		}
		// Address parts: already sent as the billing / shipping fields.
		if ( preg_match( '/^_?(billing|shipping)_(first_name|last_name|company|address_1|address_2|city|state|postcode|country|email|phone|address_index)$/i', $key ) ) {
			return true;
		}
		if ( preg_match( '/(token|fingerprint|intent|secret|_hash$)/i', $key ) ) {
			return true;
		}
		// Orderable's own data is already sent as serviceType, serviceDateTime, etc.
		if ( RKWC_Integration_Orderable::is_active() && preg_match( '/^_?orderable_/i', $key ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Line item meta WooCommerce keeps for itself (product, quantity, totals,
	 * stock and refund bookkeeping, shipping/tax line fields).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_internal_item_meta_key( $key ) {
		return in_array(
			strtolower( (string) $key ),
			array( '_product_id', '_variation_id', '_qty', '_tax_class', '_line_subtotal', '_line_subtotal_tax', '_line_total', '_line_tax', '_line_tax_data', '_reduced_stock', '_restock_refunded_items', '_refunded_item_id', 'method_id', 'cost', 'total_tax', 'taxes' ),
			true
		);
	}

	/**
	 * Org config (bridges/printers/templates + orgId), fetched once per request
	 * and briefly cached.
	 *
	 * @return array|WP_Error
	 */
	private function get_config() {
		if ( null === $this->config_cache ) {
			$this->config_cache = RKWC_Api_Client::get_config_cached( $this->options['api_base'], $this->options['api_key'] );
			// This page has the config anyway: refresh the site-wide "no printer" state.
			RKWC_Print_Health::record_from_config( $this->config_cache );
		}
		return $this->config_cache;
	}

	/**
	 * Extract a list ('bridges'|'printers'|'templates') from a config result.
	 *
	 * @param array|WP_Error|null $config Config result.
	 * @param string              $key    List key.
	 * @return array
	 */
	private function config_list( $config, $key ) {
		return ( is_array( $config ) && isset( $config[ $key ] ) && is_array( $config[ $key ] ) ) ? $config[ $key ] : array();
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$o         = $this->options;
		$has_key   = '' !== $o['api_key'] && 0 === strpos( $o['api_key'], 'rk_' );
		$this->maybe_refresh_lists( $o );
		$config    = $has_key ? $this->get_config() : null;
		$connected = is_array( $config );
		$org_name  = ( $connected && ! empty( $config['orgName'] ) ) ? $config['orgName'] : '';
		?>
		<div class="wrap rkwc-wrap" data-rkwc-connected="<?php echo $connected ? '1' : '0'; ?>">
			<div class="rkwc-hero">
				<span class="rkwc-hero__mark"><?php echo $this->receipt_icon_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG. ?></span>
				<div class="rkwc-hero__text">
					<h1><?php esc_html_e( 'ReceiptKit for WooCommerce', 'receiptkit-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Automatically print WooCommerce orders and refunds to a Star Micronics, Epson, Rongta, Munbyn, or ESC/POS-compatible thermal printer — designed templates, sub-second printing, driven by rules you control.', 'receiptkit-for-woocommerce' ); ?></p>
				</div>
				<div class="rkwc-hero__actions">
					<?php if ( $connected ) : ?>
						<span class="rkwc-connpill" title="<?php esc_attr_e( 'Connected to ReceiptKit', 'receiptkit-for-woocommerce' ); ?>">
							<span class="rkwc-connpill__dot"></span>
							<?php
							if ( '' !== $org_name ) {
								/* translators: %s: organization name. */
								printf( esc_html__( 'Connected · %s', 'receiptkit-for-woocommerce' ), esc_html( $org_name ) );
							} else {
								esc_html_e( 'Connected', 'receiptkit-for-woocommerce' );
							}
							?>
						</span>
					<?php endif; ?>
				</div>
			</div>
			<hr class="wp-header-end" />

			<?php RKWC_Connect::render_notices(); ?>
			<?php
			if ( $connected ) {
				RKWC_Store_Setup::render_card();
			}
			?>
			<?php $this->render_nudge_notice(); ?>
			<?php $this->render_printer_notice(); ?>
			<?php $this->render_orderable_notice(); ?>

			<?php if ( $connected ) : ?>
				<?php $this->render_tabs( true ); ?>
				<div id="rkwc-tab-rules" class="rkwc-tabpanel" role="tabpanel" aria-labelledby="rkwc-tabbtn-rules">
					<?php $this->render_rules_section( true ); ?>
					<?php $this->render_handraise(); ?>
				</div>
				<div id="rkwc-tab-templates" class="rkwc-tabpanel" role="tabpanel" aria-labelledby="rkwc-tabbtn-templates" hidden>
					<?php $this->render_templates_tab( $config ); ?>
				</div>
				<div id="rkwc-tab-printers" class="rkwc-tabpanel" role="tabpanel" aria-labelledby="rkwc-tabbtn-printers" hidden>
					<?php $this->render_printers_tab( $config ); ?>
				</div>
			<?php else : ?>
				<?php $this->render_tabs( false ); ?>
				<div id="rkwc-tab-connect" class="rkwc-tabpanel" role="tabpanel" aria-labelledby="rkwc-tabbtn-connect">
					<?php
					if ( $has_key ) {
						// A key is stored but ReceiptKit refused it or could not be reached.
						$this->render_connection_notice( $has_key, $config );
					}
					?>
					<div class="rkwc-connect-cta">
						<h2><?php esc_html_e( 'Connect your ReceiptKit account to start printing', 'receiptkit-for-woocommerce' ); ?></h2>
						<?php if ( RKWC_Connect::is_available() ) : ?>
							<p><?php esc_html_e( 'Sign in or create a free account. We’ll set up your receipt templates; then add rules to print your orders.', 'receiptkit-for-woocommerce' ); ?></p>
							<div class="rkwc-connect-cta__actions">
								<?php RKWC_Connect::render_connect_button( __( 'Connect with ReceiptKit', 'receiptkit-for-woocommerce' ), 'button button-primary button-hero' ); ?>
							</div>
							<p class="rkwc-connect-cta__alt">
								<?php esc_html_e( 'Already have a public key?', 'receiptkit-for-woocommerce' ); ?>
								<a href="<?php echo esc_url( self::settings_tab_url() ); ?>" data-rkwc-open-settings="key"><?php esc_html_e( 'Paste it instead', 'receiptkit-for-woocommerce' ); ?></a>
							</p>
						<?php else : ?>
							<p><?php esc_html_e( 'Paste your public key to link this store, then build print rules that send WooCommerce orders to your receipt printer. (One-click connect needs an https:// store.)', 'receiptkit-for-woocommerce' ); ?></p>
							<a class="button button-primary" href="<?php echo esc_url( self::settings_tab_url() ); ?>" data-rkwc-open-settings="key"><?php esc_html_e( 'Connect ReceiptKit', 'receiptkit-for-woocommerce' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
			<div id="rkwc-tab-settings" class="rkwc-tabpanel" role="tabpanel" aria-labelledby="rkwc-tabbtn-settings" hidden>
				<?php $this->render_settings_tab( $o, $has_key, $config ); ?>
			</div>
		</div>
		<?php
	}

	/* ───────────────────────────── Tabs ──────────────────────────────── */

	/**
	 * The tab bar. Connected: Print rules (default) / Templates / Printers &
	 * bridges / Settings. Not connected: Connect (default) / Settings.
	 * Hash-based (#templates, or ?tab=templates), remembered in localStorage by
	 * assets/js/templates-tab.js.
	 *
	 * @param bool $connected Whether the account is connected.
	 */
	private function render_tabs( $connected ) {
		if ( $connected ) {
			$tabs = array(
				'rules'     => __( 'Print rules', 'receiptkit-for-woocommerce' ),
				'templates' => __( 'Templates', 'receiptkit-for-woocommerce' ),
				'printers'  => __( 'Printers & bridges', 'receiptkit-for-woocommerce' ),
			);
		} else {
			$tabs = array(
				'connect' => __( 'Connect', 'receiptkit-for-woocommerce' ),
			);
		}
		$tabs['settings'] = __( 'Settings', 'receiptkit-for-woocommerce' );
		$first            = (string) key( $tabs );
		echo '<nav class="nav-tab-wrapper rkwc-tabs" role="tablist" aria-label="' . esc_attr__( 'ReceiptKit sections', 'receiptkit-for-woocommerce' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$active = $first === $key;
			$icon   = 'settings' === $key ? $this->gear_icon_svg() : '';
			printf(
				'<a href="#%1$s" id="rkwc-tabbtn-%1$s" class="nav-tab rkwc-tab-%1$s%2$s" role="tab" aria-selected="%3$s" aria-controls="rkwc-tab-%1$s" data-rkwc-tab="%1$s">%5$s%4$s</a>',
				esc_attr( $key ),
				$active ? ' nav-tab-active' : '',
				$active ? 'true' : 'false',
				esc_html( $label ),
				$icon // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG.
			);
		}
		echo '</nav>';
	}

	/**
	 * URL of the Settings tab (the deep link that replaced the old Settings
	 * dialog).
	 *
	 * @return string Unescaped URL.
	 */
	public static function settings_tab_url() {
		return add_query_arg(
			array(
				'page' => self::PAGE_SLUG,
				'tab'  => 'settings',
			),
			admin_url( 'admin.php' )
		) . '#settings';
	}

	/**
	 * The template a preview starts with: the first enabled print rule's, then
	 * any rule's, then a "Customer Receipt", then the first. Shared by the
	 * Templates tab and the order-screen preview.
	 *
	 * @param array $options   Plugin options (for the rules).
	 * @param array $templates [ { id, name } ].
	 * @return string Template id or ''.
	 */
	public static function default_template_id( array $options, array $templates ) {
		$ids   = array_map( 'strval', wp_list_pluck( $templates, 'id' ) );
		$rules = isset( $options['rules'] ) && is_array( $options['rules'] ) ? $options['rules'] : array();
		foreach ( array( true, false ) as $enabled_only ) {
			foreach ( $rules as $rule ) {
				if ( ( $enabled_only && empty( $rule['enabled'] ) ) || empty( $rule['template_id'] ) ) {
					continue;
				}
				if ( in_array( (string) $rule['template_id'], $ids, true ) ) {
					return (string) $rule['template_id'];
				}
			}
		}
		foreach ( $templates as $t ) {
			if ( false !== stripos( (string) $t['name'], 'customer receipt' ) ) {
				return (string) $t['id'];
			}
		}
		return ! empty( $ids ) ? $ids[0] : '';
	}

	/**
	 * Templates tab: a preview workspace. Left, the org's templates (small
	 * thumbnail, name, "Used by N rules"; a select on narrow screens); right, a
	 * large live preview of the selected one with sample data or one of the
	 * store's orders, plus Print… and Edit in ReceiptKit.
	 * templates-tab.js drives it; previews render in the browser and the order
	 * is never sent to ReceiptKit to draw one.
	 *
	 * @param array $config Org config.
	 */
	private function render_templates_tab( $config ) {
		$base        = $this->api_base();
		$templates   = $this->config_list( $config, 'templates' );
		$gallery_url = self::link( $base, '/dashboard/templates/gallery?category=woocommerce', 'templates-tab' );
		$refresh_url = wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&rkwc_refresh=1' ), 'rkwc_refresh_lists' );
		$rules       = isset( $this->options['rules'] ) && is_array( $this->options['rules'] ) ? $this->options['rules'] : array();

		echo '<div class="rkwc-card rkwc-templates-card">';
		echo '<div class="rkwc-card__head rkwc-card__head--row">';
		echo '<div><h2>' . esc_html__( 'Templates', 'receiptkit-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'The receipts, tickets and slips on your ReceiptKit account. Pick one to preview it with sample data or one of your orders. Design and edit them in the ReceiptKit editor; print rules and the order screen pick from this list.', 'receiptkit-for-woocommerce' ) . '</p></div>';
		echo '<div class="rkwc-card__actions">';
		echo '<a class="button button-primary" href="' . $gallery_url . '" target="_blank" rel="noopener">' . esc_html__( '+ New from the gallery', 'receiptkit-for-woocommerce' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() returns an esc_url()'d URL.
		echo '<a class="button" href="' . esc_url( $refresh_url ) . '">' . esc_html__( 'Refresh', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '</div></div>';

		// One click: the store sample (best sellers, prices and dates in this
		// store's formats, tax names; a made-up customer) into every
		// WooCommerce template's sample data. Designs are not changed.
		if ( ! empty( $templates ) ) {
			echo '<form class="rkwc-update-previews" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="rkwc_update_previews" />';
			wp_nonce_field( 'rkwc_update_previews' );
			// The button opens the picker (templates-tab.js); without script it
			// submits and updates every WooCommerce template.
			echo '<button type="submit" class="button" data-rkwc-previews-open>' . esc_html__( 'Update previews from my store', 'receiptkit-for-woocommerce' ) . '</button> ';
			echo '<span class="description">' . esc_html__( 'Refreshes your WooCommerce templates’ preview data with your store’s currency, date format, tax names and a few example items from your catalog. Your designs aren’t changed, and no customer or order data is included.', 'receiptkit-for-woocommerce' ) . '</span>';
			echo '<div class="rkwc-previews-pick" data-rkwc-previews-panel hidden></div>';
			echo '</form>';
		}

		// New copies of the latest starter designs, made with this store's
		// sample (an upgraded plugin never sent one at connect). Existing
		// templates and print rules stay as they are.
		echo '<form class="rkwc-update-previews rkwc-add-starters" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rkwc_add_starters" />';
		wp_nonce_field( 'rkwc_add_starters' );
		echo '<button type="submit" class="button">' . esc_html__( 'Add the latest starter templates', 'receiptkit-for-woocommerce' ) . '</button> ';
		echo '<span class="description">' . esc_html__( 'Adds new copies of the latest Customer Receipt and Kitchen Ticket designs, with your store’s logo, currency and a few example items from your catalog. Your existing templates and print rules aren’t changed, and no customer or order data is included.', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '</form>';

		if ( empty( $templates ) ) {
			echo '<div class="rkwc-empty">';
			echo '<h3>' . esc_html__( 'No templates yet', 'receiptkit-for-woocommerce' ) . '</h3>';
			echo '<p>' . esc_html__( 'A template is the design of a receipt — logo, line items, totals, QR codes, whatever you want on the paper. Start from a WooCommerce starter in the gallery: it is already mapped to the order fields this plugin sends, so it prints correctly without editing.', 'receiptkit-for-woocommerce' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . $gallery_url . '" target="_blank" rel="noopener">' . esc_html__( 'Open the WooCommerce gallery', 'receiptkit-for-woocommerce' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url()'d above.
			echo '</div></div>';
			return;
		}

		$items = array();
		foreach ( $templates as $t ) {
			$id = isset( $t['id'] ) ? (string) $t['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			$used = 0;
			foreach ( $rules as $rule ) {
				if ( isset( $rule['template_id'] ) && (string) $rule['template_id'] === $id ) {
					$used++;
				}
			}
			$items[] = array(
				'id'   => $id,
				'name' => ! empty( $t['name'] ) ? (string) $t['name'] : $id,
				'used' => $used,
				'edit' => self::link( $base, '/dashboard/templates/' . rawurlencode( $id ) . '/edit', 'templates-tab' ),
			);
		}

		echo '<div class="rkwc-tplws" data-rkwc-tplws>';

		// ── Left: the list (a select on narrow screens) ──
		echo '<div class="rkwc-tplws__side">';
		echo '<label class="rkwc-tplws__selectlabel" for="rkwc-tplws-select">' . esc_html__( 'Template', 'receiptkit-for-woocommerce' ) . '</label>';
		echo '<select id="rkwc-tplws-select" class="rkwc-tplws__select" data-rkwc-tplws-select>';
		foreach ( $items as $it ) {
			echo '<option value="' . esc_attr( $it['id'] ) . '">' . esc_html( $it['name'] ) . '</option>';
		}
		echo '</select>';
		echo '<ul class="rkwc-tplws__list" aria-label="' . esc_attr__( 'Templates', 'receiptkit-for-woocommerce' ) . '">';
		foreach ( $items as $it ) {
			echo '<li><button type="button" class="rkwc-tplitem" aria-pressed="false" data-rkwc-tplitem data-template-id="' . esc_attr( $it['id'] ) . '" data-template-name="' . esc_attr( $it['name'] ) . '" data-edit-url="' . $it['edit'] . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- edit URL esc_url()'d by link().
			echo '<span class="rkwc-tplitem__thumb" aria-hidden="true"></span>';
			echo '<span class="rkwc-tplitem__text"><span class="rkwc-tplitem__name">' . esc_html( $it['name'] ) . '</span>';
			if ( $it['used'] > 0 ) {
				echo '<span class="rkwc-tplitem__meta">' . esc_html( sprintf( /* translators: %d: number of rules. */ _n( 'Used by %d rule', 'Used by %d rules', $it['used'], 'receiptkit-for-woocommerce' ), $it['used'] ) ) . '</span>';
			}
			echo '</span></button></li>';
		}
		echo '</ul></div>';

		// ── Right: the preview ──
		echo '<div class="rkwc-tplws__main">';
		echo '<fieldset class="rkwc-tplws__show"><legend>' . esc_html__( 'Show with:', 'receiptkit-for-woocommerce' ) . '</legend>';
		echo '<label><input type="radio" name="rkwc-tplws-source" value="sample" data-rkwc-tplws-source checked /> ' . esc_html__( 'Sample data', 'receiptkit-for-woocommerce' ) . '</label>';
		echo '<label><input type="radio" name="rkwc-tplws-source" value="order" data-rkwc-tplws-source /> ' . esc_html__( 'An order', 'receiptkit-for-woocommerce' ) . '</label>';
		echo '</fieldset>';

		echo '<div class="rkwc-tplws__order" data-rkwc-tplws-order hidden>';
		echo '<form class="rkwc-tplws__find" data-rkwc-tplws-find role="search">';
		echo '<label class="screen-reader-text" for="rkwc-tplws-number">' . esc_html__( 'Find an order by number', 'receiptkit-for-woocommerce' ) . '</label>';
		echo '<span class="rkwc-input-group"><input type="search" id="rkwc-tplws-number" inputmode="numeric" autocomplete="off" aria-describedby="rkwc-tplws-msg" placeholder="' . esc_attr__( 'Find order #…', 'receiptkit-for-woocommerce' ) . '" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Show', 'receiptkit-for-woocommerce' ) . '</button></span>';
		echo '</form>';
		echo '<label class="rkwc-tplws__recent"><span>' . esc_html__( 'or a recent order', 'receiptkit-for-woocommerce' ) . '</span> ';
		echo '<select data-rkwc-tplws-recent><option value="">' . esc_html__( '— Choose an order —', 'receiptkit-for-woocommerce' ) . '</option></select></label>';
		echo '<span class="rkwc-samples-inline-msg" id="rkwc-tplws-msg" data-rkwc-tplws-msg role="status"></span>';
		echo '</div>';

		echo '<div class="rkwc-tplws__preview" data-rkwc-tplws-preview aria-live="polite"></div>';
		echo '<p class="description rkwc-tplws__privacy"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Previews are drawn in your browser; the order isn’t sent to ReceiptKit.', 'receiptkit-for-woocommerce' ) . '</p>';

		echo '<div class="rkwc-tplws__actions">';
		echo '<a class="button button-primary" href="#" target="_blank" rel="noopener" data-rkwc-tplws-print>' . esc_html__( 'Print…', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '<a class="button" href="#" target="_blank" rel="noopener" data-rkwc-tplws-edit>' . esc_html__( 'Edit in ReceiptKit', 'receiptkit-for-woocommerce' ) . ' <span class="dashicons dashicons-external" aria-hidden="true"></span></a>';
		echo '</div>';
		echo '</div>'; // main

		echo '</div>'; // workspace
		echo '</div>'; // card
	}

	/**
	 * Printers & bridges tab: "Browser print dialog" (always available for browser
	 * printing), then the live devices panel that bridge-status.js fills into
	 * #rkwc-devices, or the "get the bridge" pitch when the org has none.
	 *
	 * @param array $config Org config.
	 */
	private function render_printers_tab( $config ) {
		$base      = $this->api_base();
		$bridges   = $this->config_list( $config, 'bridges' );
		$downloads = self::link( $base, '/dashboard/downloads', 'printers-tab' );
		$docs      = self::link( $base, '/docs/getting-started', 'printers-tab' );

		echo '<div class="rkwc-card rkwc-printers-card">';
		echo '<div class="rkwc-card__head"><h2>' . esc_html__( 'Printers & bridges', 'receiptkit-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Two ways to print. With the browser’s print dialog: click Print and choose any printer on the computer you’re using. With the free Receipt Bridge: receipts go straight to your receipt printer with no dialog, automatically when a print rule matches and whenever you click Print.', 'receiptkit-for-woocommerce' ) . '</p></div>';

		echo '<div class="rkwc-device rkwc-device--local">';
		echo '<div class="rkwc-device__head"><span class="rkwc-dot" style="background:#22c55e"></span>';
		echo '<span class="rkwc-device__name">' . esc_html__( 'Browser print dialog', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '<span class="rkwc-device__state rkwc-device__state--ready">' . esc_html__( 'Always available', 'receiptkit-for-woocommerce' ) . '</span></div>';
		echo '<p class="rkwc-device__note description">' . esc_html__( 'Click Print on an order and choose any printer installed on the computer you’re using. The print dialog opens each time. No bridge needed.', 'receiptkit-for-woocommerce' ) . '</p>';
		echo '</div>';

		if ( empty( $bridges ) ) {
			echo '<div class="rkwc-empty rkwc-empty--bridge">';
			echo '<h3>' . esc_html__( 'Print straight to your receipt printer with a Receipt Bridge', 'receiptkit-for-woocommerce' ) . '</h3>';
			echo '<p>' . esc_html__( 'Install the free Receipt Bridge on this computer, or on any Windows PC, Mac or Raspberry Pi connected to your receipt printer. Orders then print in under a second with no dialog: automatically when a print rule matches, or when you click Print on an order, even from another computer or your phone. Browser printing stays free and unlimited either way.', 'receiptkit-for-woocommerce' ) . '</p>';
			echo '<p class="rkwc-empty__actions">';
			echo '<a class="button button-primary" href="' . $downloads . '" target="_blank" rel="noopener">' . esc_html__( 'Get the bridge', 'receiptkit-for-woocommerce' ) . '</a> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url()'d by link().
			echo '<a class="rkwc-empty__docs" href="' . $docs . '" target="_blank" rel="noopener">' . esc_html__( 'Read the 5-minute setup guide', 'receiptkit-for-woocommerce' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url()'d by link().
			echo '</p></div>';
		} else {
			echo '<h3 class="rkwc-devices__title">' . esc_html__( 'Receipt Bridges', 'receiptkit-for-woocommerce' ) . '</h3>';
			echo '<div id="rkwc-devices" class="rkwc-devices"><p class="rkwc-devices__empty description">' . esc_html__( 'Connecting to your devices…', 'receiptkit-for-woocommerce' ) . '</p></div>';
			echo '<p class="description rkwc-devices__foot">' . wp_kses(
				sprintf(
					/* translators: %s: downloads page URL. */
					__( 'Status is live from your bridges. Add another printer or bridge from the <a href="%s" target="_blank" rel="noopener">ReceiptKit dashboard</a>.', 'receiptkit-for-woocommerce' ),
					$downloads
				),
				array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
			) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * ?rkwc_refresh=1 (nonced): drop the cached org config and template JSON so
	 * the page re-fetches — the Templates tab's Refresh button.
	 *
	 * @param array $o Options.
	 */
	private function maybe_refresh_lists( array $o ) {
		if ( empty( $_GET['rkwc_refresh'] ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'rkwc_refresh_lists' ) ) {
			return;
		}
		$base = untrailingslashit( ! empty( $o['api_base'] ) ? $o['api_base'] : RKWC_DEFAULT_API_BASE );
		delete_transient( 'rkwc_cfg_' . md5( $base . '|' . $o['api_key'] ) );
		RKWC_Template_Cache::clear();
		$this->config_cache = null;
	}

	/**
	 * AJAX: a template's JSON for the Templates tab thumbnails (via the local
	 * cache, so repeat loads never hit ReceiptKit).
	 */
	public function ajax_get_template() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_get_template' );
		$id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'No template selected.', 'receiptkit-for-woocommerce' ) ), 400 );
		}
		$client   = new RKWC_Api_Client( $this->options['api_base'], $this->options['api_key'] );
		$cache    = new RKWC_Template_Cache( $client );
		$template = $cache->get( $id );
		if ( is_wp_error( $template ) ) {
			wp_send_json_error( array( 'message' => $template->get_error_message() ) );
		}
		wp_send_json_success( array( 'template' => $template ) );
	}

	/**
	 * Public wrapper for tracked_url() so other classes can build attributed
	 * receiptkit.io links. Returns an esc_url()'d URL.
	 *
	 * @param string $base     API base URL.
	 * @param string $path     Path on the site.
	 * @param string $campaign utm_campaign value.
	 * @return string
	 */
	public static function link( $base, $path, $campaign ) {
		return self::tracked_url( $base, $path, $campaign );
	}

	/**
	 * @return string Configured API base.
	 */
	private function api_base() {
		return ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
	}
	/**
	 * The Settings tab: Connection, Extra order fields, Advanced, and the setup
	 * guide (what used to be the Settings dialog). Saving posts to options.php
	 * (page reload, back to this tab), which is also what starts the
	 * live-status MQTT after a first connect.
	 *
	 * @param array               $o       Plugin options.
	 * @param bool                $has_key Whether a key is set.
	 * @param array|WP_Error|null $config  Config result, or null.
	 */
	private function render_settings_tab( $o, $has_key, $config ) {
		$connected = is_array( $config );
		$one_click = RKWC_Connect::is_available();
		?>
		<div class="rkwc-card rkwc-settings-card">
			<?php
			// "Settings saved." after options.php redirects back here.
			settings_errors();
			$this->render_connection_notice( $has_key, $config );
			?>

			<h2 class="rkwc-settings-section"><?php esc_html_e( 'Connection', 'receiptkit-for-woocommerce' ); ?></h2>
			<?php if ( $connected ) : ?>
				<div class="rkwc-connect-actions">
					<?php if ( $one_click ) : ?>
						<?php RKWC_Connect::render_connect_button( __( 'Switch to a different account', 'receiptkit-for-woocommerce' ), 'button', false ); ?>
					<?php endif; ?>
					<?php RKWC_Connect::render_disconnect_button(); ?>
				</div>
				<?php if ( $one_click ) : ?>
					<?php RKWC_Connect::render_connect_note(); ?>
				<?php endif; ?>
				<p class="description rkwc-connect-actions__hint"><?php esc_html_e( 'Switching signs you in to ReceiptKit and lets you pick another organization; the current key is replaced. Disconnecting keeps your print rules.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php elseif ( $one_click ) : ?>
				<p class="description rkwc-connect-actions__hint rkwc-connect-actions__hint--above"><?php esc_html_e( 'Sign in or create a free account; we create the key for you.', 'receiptkit-for-woocommerce' ); ?></p>
				<div class="rkwc-connect-actions">
					<?php RKWC_Connect::render_connect_button( __( 'Connect with ReceiptKit', 'receiptkit-for-woocommerce' ), 'button button-primary' ); ?>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php" class="rkwc-settings-form">
				<?php
				// settings_fields() without its referer, so saving returns to this tab.
				echo '<input type="hidden" name="option_page" value="' . esc_attr( self::OPTION_GROUP ) . '" />';
				echo '<input type="hidden" name="action" value="update" />';
				wp_nonce_field( self::OPTION_GROUP . '-options', '_wpnonce', false );
				echo '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( wp_make_link_relative( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'settings' ), admin_url( 'admin.php' ) ) ) ) . '" />';
				?>

				<details class="rkwc-disclosure rkwc-manual-key" id="rkwc-manual-key"<?php echo ( $connected || $one_click ) ? '' : ' open'; ?>>
					<summary><?php echo $connected ? esc_html__( 'Change the key manually', 'receiptkit-for-woocommerce' ) : esc_html__( 'Paste a public key instead', 'receiptkit-for-woocommerce' ); ?></summary>
					<div class="rkwc-frow">
						<label class="rkwc-frow__label" for="rkwc_api_key"><?php esc_html_e( 'ReceiptKit public key', 'receiptkit-for-woocommerce' ); ?></label>
						<input name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[api_key]" id="rkwc_api_key" type="password" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $o['api_key'] ); ?>" placeholder="rk_pub_…" />
						<span class="rkwc-frow__hint description">
							<?php
							printf(
								/* translators: %s: URL to the API keys settings page. */
								wp_kses( __( 'Your <strong>public</strong> key (starts with <code>rk_pub_</code>), from your <a href="%s" target="_blank" rel="noopener">ReceiptKit dashboard → API Keys</a>. Safe to store here: it can print and read printer status, and it can’t see or change anything else in your ReceiptKit account.', 'receiptkit-for-woocommerce' ), array( 'code' => array(), 'strong' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ),
								esc_url( self::tracked_url( $o['api_base'], '/dashboard/api-keys', 'connection-hint' ) )
							);
							?>
						</span>
					</div>
				</details>

				<?php $rkwc_suggest = self::field_suggestions(); ?>
				<h2 class="rkwc-settings-section"><?php esc_html_e( 'Extra order fields', 'receiptkit-for-woocommerce' ); ?></h2>
				<div class="rkwc-frow">
					<label class="rkwc-frow__label" for="rkwc_meta_keys" id="rkwc_meta_keys_label"><?php esc_html_e( 'Order fields to send', 'receiptkit-for-woocommerce' ); ?></label>
					<span class="rkwc-frow__hint description">
						<?php esc_html_e( 'Data other plugins attach to orders: delivery or pickup times, tips, gift messages. Each field you add gets its own template field (shown on its chip) and also comes in the repeatable “metaFields” list (label + value). Only the fields you add are sent, never a dump of hidden fields.', 'receiptkit-for-woocommerce' ); ?>
					</span>
					<?php $this->render_field_picker( 'order', ! empty( $o['meta_keys'] ) && is_array( $o['meta_keys'] ) ? $o['meta_keys'] : array(), $rkwc_suggest['orders'] ); ?>
				</div>

				<h2 class="rkwc-settings-section"><?php esc_html_e( 'Line items', 'receiptkit-for-woocommerce' ); ?></h2>
				<div class="rkwc-frow">
					<label class="rkwc-frow__label" for="rkwc_item_meta_keys" id="rkwc_item_meta_keys_label"><?php esc_html_e( 'Item fields to send', 'receiptkit-for-woocommerce' ); ?></label>
					<span class="rkwc-frow__hint description">
						<?php esc_html_e( 'Each field you add becomes its own item field (shown on its chip) and is taken out of the item details (meta), so it doesn’t print twice. Add the field to your template to print it.', 'receiptkit-for-woocommerce' ); ?>
					</span>
					<div class="rkwc-fieldpick__fixed">
						<input type="hidden" name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[variant_field]" value="0" />
						<label class="rkwc-chipopt" for="rkwc_variant_field">
							<input name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[variant_field]" id="rkwc_variant_field" type="checkbox" value="1" <?php checked( ! empty( $o['variant_field'] ) ); ?> />
							<span class="rkwc-chipopt__label"><?php esc_html_e( 'Variant (all of a variation’s options)', 'receiptkit-for-woocommerce' ); ?></span>
							<span aria-hidden="true">→</span>
							<code class="rkwc-chip__field">{{items.variant}}</code>
						</label>
						<span class="rkwc-frow__hint description"><?php esc_html_e( '{{items.variant}} always has a variation’s options (“Small”). When on, the product name prints without them (“Ramen”, not “Ramen - Small”) and the item details leave them out too. Add a Variant line to your template first, or the options won’t print.', 'receiptkit-for-woocommerce' ); ?></span>
					</div>
					<?php $this->render_field_picker( 'item', ! empty( $o['item_meta_keys'] ) && is_array( $o['item_meta_keys'] ) ? $o['item_meta_keys'] : array(), $rkwc_suggest['items'] ); ?>
				</div>
				<div class="rkwc-frow<?php echo ! empty( $o['variant_field'] ) ? ' rkwc-frow--muted' : ''; ?>" id="rkwc_hide_name_options_row">
					<input type="hidden" name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[hide_name_options]" value="0" />
					<label for="rkwc_hide_name_options">
						<input name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[hide_name_options]" id="rkwc_hide_name_options" type="checkbox" value="1" <?php checked( ! empty( $o['hide_name_options'] ) ); ?> />
						<?php esc_html_e( 'Don’t repeat options that are already in the product name', 'receiptkit-for-woocommerce' ); ?>
					</label>
					<span class="rkwc-frow__hint description"><?php esc_html_e( 'Example: for “Ramen - Small”, the “Size: Small” line is left out because the name already says it. Other options and add-ons still print. WooCommerce’s order emails do the same.', 'receiptkit-for-woocommerce' ); ?></span>
					<span class="rkwc-frow__hint description rkwc-variant-note"<?php echo empty( $o['variant_field'] ) ? ' hidden' : ''; ?>><?php esc_html_e( 'Not needed while variations are sent as their own Variant field: the name no longer shows the options.', 'receiptkit-for-woocommerce' ); ?></span>
				</div>

				<h2 class="rkwc-settings-section"><?php esc_html_e( 'Advanced', 'receiptkit-for-woocommerce' ); ?></h2>
				<div class="rkwc-frow">
					<label class="rkwc-frow__label" for="rkwc_api_base"><?php esc_html_e( 'ReceiptKit URL', 'receiptkit-for-woocommerce' ); ?></label>
					<input name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY ); ?>[api_base]" id="rkwc_api_base" type="url" class="regular-text" value="<?php echo esc_attr( $o['api_base'] ); ?>" />
					<span class="rkwc-frow__hint description"><?php esc_html_e( 'Leave as the default unless directed otherwise.', 'receiptkit-for-woocommerce' ); ?></span>
				</div>

				<div class="rkwc-settings-foot">
					<?php submit_button( $connected ? __( 'Save', 'receiptkit-for-woocommerce' ) : __( 'Save & connect', 'receiptkit-for-woocommerce' ), 'primary', 'submit', false ); ?>
				</div>
			</form>

			<?php RKWC_Diagnostics::render_section(); ?>

			<details class="rkwc-disclosure rkwc-setupguide"<?php echo $connected ? '' : ' open'; ?>>
				<summary><?php esc_html_e( 'Setup guide', 'receiptkit-for-woocommerce' ); ?></summary>
				<?php $this->render_getting_started_steps(); ?>
			</details>
		</div>
		<?php
	}

	/**
	 * A field picker (Extra order fields or Custom item fields): the chosen
	 * fields as chips, the fields found on recent orders to add, and a key
	 * typed by hand. admin.js draws it from the textarea, which stays the form
	 * field ("meta_key | Label" per line) and is what shows without JS.
	 *
	 * @param string $kind    "order" or "item".
	 * @param array  $lines   Stored lines.
	 * @param array  $suggest { total, keys } from field_suggestions().
	 */
	private function render_field_picker( $kind, array $lines, array $suggest ) {
		$item = 'item' === $kind;
		$name = $item ? 'item_meta_keys' : 'meta_keys';
		$id   = 'rkwc_' . $name;
		$i18n = array(
			/* translators: %s: field label. */
			'remove'     => __( 'Remove %s', 'receiptkit-for-woocommerce' ),
			/* translators: %s: field label. */
			'edit'       => __( 'Change the label of %s', 'receiptkit-for-woocommerce' ),
			/* translators: %s: meta key. */
			'labelFor'   => __( 'Label for %s (leave empty for the default)', 'receiptkit-for-woocommerce' ),
			/* translators: %s: field label. */
			'add'        => __( 'Add %s', 'receiptkit-for-woocommerce' ),
			/* translators: %s: field label. */
			'added'      => __( '%s added. Save to keep it.', 'receiptkit-for-woocommerce' ),
			/* translators: %s: field label. */
			'removed'    => __( '%s removed. Save to keep the change.', 'receiptkit-for-woocommerce' ),
			/* translators: %s: example value. */
			'example'    => __( 'e.g. %s', 'receiptkit-for-woocommerce' ),
			/* translators: 1: number of orders or items with the field, 2: number scanned. */
			'onRecent'   => $item ? __( 'on %1$s of the last %2$s items', 'receiptkit-for-woocommerce' ) : __( 'on %1$s of the last %2$s orders', 'receiptkit-for-woocommerce' ),
			'notOrdered' => __( 'a store attribute, not on recent orders yet', 'receiptkit-for-woocommerce' ),
			'none'       => __( 'No fields added yet.', 'receiptkit-for-woocommerce' ),
			'noMatch'    => __( 'No fields match.', 'receiptkit-for-woocommerce' ),
			'allAdded'   => __( 'Every field found is added.', 'receiptkit-for-woocommerce' ),
			'reserved'   => __( 'Not sent: a standard item field already has this name.', 'receiptkit-for-woocommerce' ),
			'duplicate'  => __( 'Not sent: another field above has the same name.', 'receiptkit-for-woocommerce' ),
			/* translators: %s: meta key. */
			'key'        => __( 'Meta key: %s', 'receiptkit-for-woocommerce' ),
			'labelHint'  => __( 'Enter to save, Esc to cancel', 'receiptkit-for-woocommerce' ),
		);
		if ( $item ) {
			$empty = __( 'No item fields found on your recent orders. Options, attributes and add-ons show up here once orders carry them.', 'receiptkit-for-woocommerce' );
		} else {
			$empty = __( 'No extra fields on your recent orders. Other plugins add them (delivery dates, gift messages, pickup times); they will show up here once orders carry them.', 'receiptkit-for-woocommerce' );
		}
		?>
		<div class="rkwc-fieldpick" data-rkwc-fieldpick="<?php echo esc_attr( $kind ); ?>" data-total="<?php echo esc_attr( (string) (int) $suggest['total'] ); ?>" data-suggestions="<?php echo esc_attr( (string) wp_json_encode( array_values( $suggest['keys'] ) ) ); ?>" data-i18n="<?php echo esc_attr( (string) wp_json_encode( $i18n ) ); ?>">
			<textarea name="<?php echo esc_attr( RKWC_Plugin::OPTION_KEY . '[' . $name . ']' ); ?>" id="<?php echo esc_attr( $id ); ?>" class="large-text code rkwc-fieldpick__source" rows="3" placeholder="<?php echo esc_attr( $item ? "pa_size | Size\n_monogram" : "_delivery_date | Delivery date\npickup_time" ); ?>"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
			<div class="rkwc-fieldpick__ui" hidden>
				<ul class="rkwc-fieldpick__chips" aria-labelledby="<?php echo esc_attr( $id . '_label' ); ?>"></ul>
				<p class="rkwc-fieldpick__none description" hidden><?php echo esc_html( $i18n['none'] ); ?></p>
				<div class="rkwc-fieldpick__add">
					<div class="rkwc-fieldpick__addhead">
						<span class="rkwc-fieldpick__addlabel" id="<?php echo esc_attr( $id . '_addlabel' ); ?>"><?php esc_html_e( 'Add a field', 'receiptkit-for-woocommerce' ); ?></span>
						<input type="search" class="rkwc-fieldpick__filter" placeholder="<?php esc_attr_e( 'Filter…', 'receiptkit-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Filter the fields to add', 'receiptkit-for-woocommerce' ); ?>" hidden />
					</div>
					<div class="rkwc-fieldpick__suggest" role="group" aria-labelledby="<?php echo esc_attr( $id . '_addlabel' ); ?>"></div>
					<p class="rkwc-fieldpick__nosuggest description" hidden><?php echo esc_html( $empty ); ?></p>
					<?php if ( $suggest['total'] > 0 ) : ?>
						<p class="rkwc-fieldpick__from description">
							<?php
							if ( $item ) {
								/* translators: %d: number of recent order items scanned. */
								echo esc_html( sprintf( _n( 'Found on your last %d order item and shown only here. Nothing is sent until you add a field and save.', 'Found on your last %d order items and shown only here. Nothing is sent until you add a field and save.', (int) $suggest['total'], 'receiptkit-for-woocommerce' ), (int) $suggest['total'] ) );
							} else {
								/* translators: %d: number of recent orders scanned. */
								echo esc_html( sprintf( _n( 'Found on your last %d order and shown only here. Nothing is sent until you add a field and save.', 'Found on your last %d orders and shown only here. Nothing is sent until you add a field and save.', (int) $suggest['total'], 'receiptkit-for-woocommerce' ), (int) $suggest['total'] ) );
							}
							?>
						</p>
					<?php endif; ?>
					<details class="rkwc-fieldpick__manual">
						<summary><?php esc_html_e( 'Can’t find it? Add a key by hand', 'receiptkit-for-woocommerce' ); ?></summary>
						<div class="rkwc-fieldpick__manualrow">
							<label class="screen-reader-text" for="<?php echo esc_attr( $id . '_manual' ); ?>"><?php esc_html_e( 'Meta key', 'receiptkit-for-woocommerce' ); ?></label>
							<input type="text" id="<?php echo esc_attr( $id . '_manual' ); ?>" class="regular-text code rkwc-fieldpick__manualkey" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( $item ? '_monogram' : '_delivery_time' ); ?>" />
							<button type="button" class="button rkwc-fieldpick__manualadd"><?php esc_html_e( 'Add', 'receiptkit-for-woocommerce' ); ?></button>
						</div>
						<span class="description">
							<?php
							if ( $item ) {
								esc_html_e( 'The item meta key exactly as WooCommerce stores it, e.g. “pa_size” for a global attribute or “_monogram” for a hidden add-on field. For a field orders don’t have yet.', 'receiptkit-for-woocommerce' );
							} else {
								esc_html_e( 'The order meta key exactly as the plugin that adds it stores it, e.g. “_delivery_time”. For a field orders don’t have yet.', 'receiptkit-for-woocommerce' );
							}
							?>
						</span>
					</details>
				</div>
				<p class="screen-reader-text" aria-live="polite" data-rkwc-fieldpick-status></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The Print Rules card. The rich builder is rendered by admin.js into
	 * #rkwc-rules-app; this provides the shell, heading, and a no-JS fallback.
	 *
	 * @param bool $connected Whether the account is connected.
	 */
	private function render_rules_section( $connected ) {
		echo '<div class="rkwc-card rkwc-rules-card">';
		echo '<div class="rkwc-card__head">';
		echo '<h2>' . esc_html__( 'Print rules', 'receiptkit-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Decide what prints, where, and when. Each rule runs when an order event happens, checks any conditions you set against the order’s data, then prints one or more receipts. Changes save automatically.', 'receiptkit-for-woocommerce' ) . '</p>';
		echo '</div>';

		// Mount point for the reactive builder.
		echo '<div id="rkwc-rules-app" class="rkwc-rules-app" data-connected="' . ( $connected ? '1' : '0' ) . '">';

		// No-JS fallback: a readable summary of the stored rules.
		echo '<noscript>';
		if ( empty( $this->options['rules'] ) ) {
			echo '<p class="description">' . esc_html__( 'No print rules configured yet. Enable JavaScript to add rules.', 'receiptkit-for-woocommerce' ) . '</p>';
		} else {
			echo '<ul class="rkwc-rules-fallback">';
			foreach ( $this->options['rules'] as $rule ) {
				echo '<li>' . esc_html( $rule['name'] ) . ' — ' . ( ! empty( $rule['enabled'] ) ? esc_html__( 'enabled', 'receiptkit-for-woocommerce' ) : esc_html__( 'disabled', 'receiptkit-for-woocommerce' ) ) . '</li>';
			}
			echo '</ul>';
			echo '<p class="description">' . esc_html__( 'Enable JavaScript to edit these rules.', 'receiptkit-for-woocommerce' ) . '</p>';
		}
		echo '</noscript>';

		echo '</div>'; // #rkwc-rules-app
		echo '</div>'; // card
	}

	/**
	 * Small refresh button (reused by the builder toolbar via JS).
	 *
	 * @param string $target Data attribute value.
	 */
	private function render_refresh_button( $target ) {
		$title = __( 'Refresh lists', 'receiptkit-for-woocommerce' );
		echo '<button type="button" class="button rkwc-refresh rkwc-icon-btn" data-rkwc-target="' . esc_attr( $target ) . '" title="' . esc_attr( $title ) . '" aria-label="' . esc_attr( $title ) . '">';
		echo $this->refresh_icon_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG.
		echo '</button>';
	}

	/**
	 * Inline "refresh" glyph.
	 *
	 * @return string SVG markup.
	 */
	private function refresh_icon_svg() {
		return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8" />'
			. '<path d="M21 3v5h-5" />'
			. '<path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16" />'
			. '<path d="M3 21v-5h5" />'
			. '</svg>';
	}

	/**
	 * Inline "receipt" glyph for the header mark.
	 *
	 * @return string SVG markup.
	 */
	private function receipt_icon_svg() {
		return '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<path d="M4 2v20l2.5-1.5L9 22l2.5-1.5L14 22l2.5-1.5L19 22l1-.6V2l-1 .6L16.5 2 14 3.5 11.5 2 9 3.5 6.5 2 4 3.5Z" />'
			. '<path d="M8 7.5h8" />'
			. '<path d="M8 11.5h8" />'
			. '<path d="M8 15.5h5" />'
			. '</svg>';
	}

	/**
	 * The "Getting started" steps, rendered inside the Settings tab's Setup guide
	 * disclosure (no card wrapper).
	 */
	private function render_getting_started_steps() {
		$base          = ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
		$site_url      = self::tracked_url( $base, '/', 'setup-guide' );
		$downloads_url = self::tracked_url( $base, '/dashboard/downloads', 'setup-guide' );
		$templates_url = self::tracked_url( $base, '/dashboard/templates', 'setup-guide' );
		$keys_url      = self::tracked_url( $base, '/dashboard/api-keys', 'setup-guide' );
		$docs_url      = self::tracked_url( $base, '/docs/getting-started', 'setup-guide' );
		$link          = array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) );

		$has_key   = ! empty( $this->options['api_key'] ) && 0 === strpos( $this->options['api_key'], 'rk_' );
		$sample_url = $has_key ? RKWC_Browser_Print::url( array( 'sample' => 1 ) ) : '';

		echo '<p class="description">' . esc_html__( 'Print your first receipt in about two minutes — no printer software needed. Add the Receipt Bridge later for automatic printing.', 'receiptkit-for-woocommerce' ) . '</p>';

		echo '<ol class="rkwc-steps">';

		echo '<li><span class="rkwc-step-t">' . esc_html__( 'Create your ReceiptKit account', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '<span class="rkwc-step-d">' . wp_kses( sprintf(
			/* translators: %s: receiptkit.io URL. */
			__( 'Sign up free at <a href="%s" target="_blank" rel="noopener">receiptkit.io</a>.', 'receiptkit-for-woocommerce' ),
			$site_url
		), $link ) . '</span></li>';

		echo '<li><span class="rkwc-step-t">' . esc_html__( 'Create a receipt template', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '<span class="rkwc-step-d">' . wp_kses( sprintf(
			/* translators: %s: templates page URL. */
			__( 'Design your receipt in the <a href="%s" target="_blank" rel="noopener">template editor</a>, or start from a ready-made "WooCommerce Order" or "WooCommerce Refund" template in the gallery.', 'receiptkit-for-woocommerce' ),
			$templates_url
		), $link ) . '</span></li>';

		echo '<li><span class="rkwc-step-t">' . esc_html__( 'Paste your public key above', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '<span class="rkwc-step-d">' . wp_kses( sprintf(
			/* translators: %s: API keys page URL. */
			__( 'Copy your public key from <a href="%s" target="_blank" rel="noopener">Settings → API Keys</a>, paste it into the Connection field above, and save.', 'receiptkit-for-woocommerce' ),
			$keys_url
		), $link ) . '</span></li>';

		echo '<li><span class="rkwc-step-t">' . esc_html__( 'Print your first receipt from your browser', 'receiptkit-for-woocommerce' ) . '</span>';
		if ( '' !== $sample_url ) {
			echo '<span class="rkwc-step-d">' . wp_kses( sprintf(
				/* translators: %s: sample print page URL. */
				__( '<a href="%s" target="_blank" rel="noopener">Print a sample receipt</a> to any printer installed on this computer, or open any order and click Print in its ReceiptKit box.', 'receiptkit-for-woocommerce' ),
				esc_url( $sample_url )
			), $link ) . '</span></li>';
		} else {
			echo '<span class="rkwc-step-d">' . esc_html__( 'Once connected, print a sample receipt to any printer installed on this computer, or open any order and click Print in its ReceiptKit box.', 'receiptkit-for-woocommerce' ) . '</span></li>';
		}

		echo '<li><span class="rkwc-step-t">' . esc_html__( 'Optional: install a Receipt Bridge for automatic printing', 'receiptkit-for-woocommerce' ) . '</span>';
		echo '<span class="rkwc-step-d">' . wp_kses( sprintf(
			/* translators: %s: downloads page URL. */
			__( 'Download the free <a href="%s" target="_blank" rel="noopener">Receipt Bridge</a> onto the computer or Raspberry Pi next to your receipt printer, then add a print rule. Orders then print by themselves — no dialog, no clicks.', 'receiptkit-for-woocommerce' ),
			$downloads_url
		), $link ) . '</span></li>';

		echo '</ol>';

		echo '<p class="rkwc-onboard__cta">';
		echo '<a class="button button-primary" href="' . esc_url( $site_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Create your free account →', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '<a class="rkwc-onboard__docs" href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Read the 5-minute setup guide', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '</p>';
	}

	/**
	 * A receiptkit.io link tagged so the ReceiptKit side can attribute signups
	 * to this plugin (utm_source=woocommerce-plugin). Escaped for use in href.
	 *
	 * @param string $base     API base URL (from options or RKWC_DEFAULT_API_BASE).
	 * @param string $path     Path on the site, e.g. '/dashboard/api-keys'.
	 * @param string $campaign Which plugin screen/link this is, for utm_campaign.
	 * @return string Escaped URL.
	 */
	private static function tracked_url( $base, $path, $campaign ) {
		$url = untrailingslashit( $base ) . $path;
		return esc_url(
			add_query_arg(
				array(
					'utm_source'   => 'woocommerce-plugin',
					'utm_medium'   => 'plugin',
					'utm_campaign' => $campaign,
				),
				$url
			)
		);
	}

	/**
	 * Inline "gear" glyph for the Settings button.
	 *
	 * @return string SVG markup.
	 */
	private function gear_icon_svg() {
		return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<circle cx="12" cy="12" r="3" />'
			. '<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />'
			. '</svg>';
	}

	/**
	 * Connection status banner.
	 *
	 * @param bool                $has_key Whether a key is set.
	 * @param array|WP_Error|null $config  Result of a config fetch, or null.
	 */
	private function render_connection_notice( $has_key, $config ) {
		if ( ! $has_key ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Not connected yet. Connect with ReceiptKit below, or paste a public key and save.', 'receiptkit-for-woocommerce' ) . '</p></div>';
			return;
		}
		if ( is_wp_error( $config ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf(
				/* translators: %s: error message. */
				__( 'Could not connect to ReceiptKit: %s', 'receiptkit-for-woocommerce' ),
				$config->get_error_message()
			) ) . '</p></div>';
			return;
		}
		$bridges  = $this->config_list( $config, 'bridges' );
		$printers = $this->config_list( $config, 'printers' );
		$bridge_text  = sprintf(
			/* translators: %d: number of bridges. */
			_n( '%d bridge', '%d bridges', count( $bridges ), 'receiptkit-for-woocommerce' ),
			count( $bridges )
		);
		$printer_text = sprintf(
			/* translators: %d: number of printers. */
			_n( '%d printer', '%d printers', count( $printers ), 'receiptkit-for-woocommerce' ),
			count( $printers )
		);
		echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf(
			/* translators: 1: bridge count, e.g. "2 bridges", 2: printer count, e.g. "3 printers". */
			__( 'Connected to ReceiptKit — %1$s and %2$s available.', 'receiptkit-for-woocommerce' ),
			$bridge_text,
			$printer_text
		) ) . '</p></div>';
	}

	/**
	 * AJAX: save the full rules array. Preserves connection fields.
	 */
	public function ajax_save_rules() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_save_rules' );

		$raw = isset( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded + deep-sanitized below.
		$decoded = json_decode( is_string( $raw ) ? $raw : '', true );
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid rules payload.', 'receiptkit-for-woocommerce' ) ) );
		}

		$rules = RKWC_Rules::sanitize_rules( $decoded );

		$stored          = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$stored          = is_array( $stored ) ? $stored : array();
		$stored['rules'] = $rules;

		update_option( RKWC_Plugin::OPTION_KEY, $stored );

		wp_send_json_success( array( 'rules' => array_values( $rules ) ) );
	}

	/**
	 * AJAX: evaluate a (possibly unsaved) rule against the most recent order and
	 * report, per condition, what passed — without printing anything.
	 */
	public function ajax_test_rule() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_test_rule' );

		$raw     = isset( $_POST['rule'] ) ? wp_unslash( $_POST['rule'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded + sanitized below.
		$decoded = json_decode( is_string( $raw ) ? $raw : '', true );
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid rule payload.', 'receiptkit-for-woocommerce' ) ) );
		}
		$rule = RKWC_Rules::sanitize_rule( $decoded );

		$orders = wc_get_orders( array( 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'objects' ) );
		if ( empty( $orders ) ) {
			wp_send_json_success( array( 'hasOrder' => false ) );
		}
		$order = $orders[0];

		$args = array();
		if ( 'refunded' === $rule['event'] ) {
			$refunds = $order->get_refunds();
			if ( ! empty( $refunds ) ) {
				$args['refund'] = $refunds[0];
			}
		} elseif ( 'status_changed' === $rule['event'] ) {
			$args['previous_status'] = '';
		}

		$context = RKWC_Rule_Context::build( $order, $rule['event'], $args );

		$results = array();
		foreach ( $rule['conditions'] as $condition ) {
			$actual    = array_key_exists( $condition['field'], $context ) ? $context[ $condition['field'] ] : null;
			$results[] = array(
				'field'    => $condition['field'],
				'operator' => $condition['operator'],
				'value'    => $condition['value'],
				'actual'   => is_array( $actual ) ? implode( ', ', array_map( 'strval', $actual ) ) : (string) $actual,
				'passed'   => RKWC_Rule_Evaluator::evaluate_condition( $condition, $context ),
			);
		}

		wp_send_json_success(
			array(
				'hasOrder'    => true,
				'orderNumber' => $order->get_order_number(),
				'matched'     => RKWC_Rule_Evaluator::matches( $rule, $context ),
				'conditions'  => $results,
			)
		);
	}

	/**
	 * AJAX: send a test print to a specific rule's destination. The rule (as shown
	 * in the table, possibly with unsaved edits) is posted as JSON, sanitized, and
	 * printed to its own bridge/printer/template with representative sample data —
	 * refund-shaped for a refund rule, order-shaped otherwise.
	 */
	public function ajax_test_print() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_test_print_ajax' );

		$raw     = isset( $_POST['rule'] ) ? wp_unslash( $_POST['rule'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded + sanitized below.
		$decoded = json_decode( is_string( $raw ) ? $raw : '', true );
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid rule payload.', 'receiptkit-for-woocommerce' ) ) );
		}
		$rule = RKWC_Rules::sanitize_rule( $decoded );

		if ( ! RKWC_Rules::rule_is_printable( $rule ) ) {
			wp_send_json_error( array( 'message' => __( 'This rule needs a printer and a template before it can be tested.', 'receiptkit-for-woocommerce' ) ) );
		}

		$client = new RKWC_Api_Client( $this->options['api_base'], $this->options['api_key'] );

		$data   = 'refunded' === $rule['event'] ? self::sample_refund_data() : self::sample_data();
		$start  = microtime( true );
		$result = $client->print_receipt(
			$rule['printer_endpoint'],
			$rule['template_id'],
			$data,
			! empty( $rule['drawer'] ) ? $rule['drawer'] : 'NONE',
			! empty( $rule['bridge_id'] ) ? $rule['bridge_id'] : '',
			array(
				'kind'   => 'test',
				'ruleId' => $rule['id'],
				'event'  => $rule['event'],
			)
		);
		$elapsed_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		// Accepted, but the rule's bridge is offline or gone: the test won't print.
		$delivery = RKWC_Print_Delivery::from_result( $result );
		if ( '' !== $delivery['warning'] ) {
			wp_send_json_error( array( 'message' => RKWC_Print_Delivery::reason_text( $delivery['warning'] ) ) );
		}

		wp_send_json_success( array( 'elapsedMs' => $elapsed_ms ) );
	}

	/**
	 * AJAX handler for the "Connect" / "Refresh" buttons.
	 */
	public function ajax_load_lists() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_load_lists' );

		$api_key  = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$api_base = isset( $_POST['api_base'] ) ? trim( esc_url_raw( wp_unslash( $_POST['api_base'] ) ) ) : '';
		if ( '' === $api_base ) {
			$api_base = RKWC_DEFAULT_API_BASE;
		}

		if ( '' === $api_key || 0 !== strpos( $api_key, 'rk_' ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid key (it starts with rk_pub_ or rk_live_).', 'receiptkit-for-woocommerce' ) ) );
		}

		$client = new RKWC_Api_Client( $api_base, $api_key );
		$config = $client->get_config();
		if ( is_wp_error( $config ) ) {
			wp_send_json_error( array( 'message' => $config->get_error_message() ) );
		}

		// A Connect/Refresh is the merchant asking for fresh data: drop the
		// browser-print template cache too so edited templates show up next print.
		RKWC_Template_Cache::clear();

		wp_send_json_success(
			array(
				'bridges'   => $this->bridges_for_js( $config ),
				'printers'  => $this->printers_for_js( $config ),
				'templates' => $this->templates_for_js( $config ),
			)
		);
	}

	/**
	 * A short printer-compatibility callout shown near the top of the page.
	 * Names the tested models, links the public compatibility matrix, and
	 * points merchants at the "Using a different printer?" form for anything else.
	 */
	private function render_printer_notice() {
		// Read once: closing it (×) hides it for this user for good.
		if ( get_user_meta( get_current_user_id(), self::PRINTER_NOTICE_DISMISSED, true ) ) {
			return;
		}
		$matrix_url = untrailingslashit( ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE ) . '/docs/supported-printers';
		echo '<div class="notice notice-info inline is-dismissible rkwc-printer-notice" data-rkwc-dismiss="printer">';
		echo '<p>';
		echo wp_kses(
			sprintf(
				/* translators: 1: recommended printer model pre-wrapped in <strong>, 2: supported-printers docs URL. */
				__( 'Recommended printer: %1$s — the model we run in production. We have also tested the Star TSP100/TSP143 series, Epson TM-T88 series, Rongta RP326, and Munbyn 80mm printers end-to-end, and most other ESC/POS-compatible printers are supported. Look up your model in the <a href="%2$s" target="_blank" rel="noopener">printer compatibility matrix</a>. Printer not working? Tell us with the “Using a different printer?” form below; we prioritize support by demand and will contact you once it’s added.', 'receiptkit-for-woocommerce' ),
				'<strong>Star Micronics mC-Print3</strong>',
				esc_url( $matrix_url )
			),
			array( 'strong' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
		);
		echo '</p></div>';
	}

	/** User meta: the "Recommended printer" notice was closed. */
	const PRINTER_NOTICE_DISMISSED = 'rkwc_printer_notice_dismissed';

	/** User meta: the "Using a different printer?" card was closed. */
	const HANDRAISE_DISMISSED = 'rkwc_handraise_dismissed';

	/**
	 * AJAX: remember that this user closed a notice (data-rkwc-dismiss).
	 */
	public function ajax_dismiss_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'rkwc_dismiss_notice' );
		$which = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';
		$keys  = array(
			'printer'   => self::PRINTER_NOTICE_DISMISSED,
			'handraise' => self::HANDRAISE_DISMISSED,
		);
		if ( ! isset( $keys[ $which ] ) ) {
			wp_send_json_error( null, 400 );
		}
		update_user_meta( get_current_user_id(), $keys[ $which ], time() );
		wp_send_json_success();
	}

	/** Option holding the "remind me later" expiry for the bridge nudge. */
	const NUDGE_DISMISS_OPTION = 'rkwc_nudge_dismissed_until';

	/**
	 * Browser-print upgrade nudge: the merchant printed 10+ receipts by hand in
	 * the last 7 days and has no bridge. ReceiptKit computes the numbers
	 * (`usage` in /api/org/config); this only decides whether to show them.
	 * "Remind me later" hides it for 14 days. Silent otherwise.
	 */
	private function render_nudge_notice() {
		$config = $this->get_config();
		if ( ! is_array( $config ) || empty( $config['usage'] ) || ! is_array( $config['usage'] ) ) {
			return;
		}
		$usage = $config['usage'];
		if ( empty( $usage['nudge'] ) ) {
			return;
		}
		$dismissed_until = (int) get_option( self::NUDGE_DISMISS_OPTION, 0 );
		if ( $dismissed_until > time() ) {
			return;
		}
		// The site-wide "auto-print rule on, no printer" warning already says this.
		if ( ( new RKWC_Print_Health( $this->options ) )->notice_visible() ) {
			return;
		}

		$count   = isset( $usage['browserPrints7d'] ) ? (int) $usage['browserPrints7d'] : 0;
		$base    = ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
		$dl_url  = self::tracked_url( $base, '/dashboard/downloads', 'browser-print-nudge' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=rkwc_dismiss_nudge' ), 'rkwc_dismiss_nudge' );

		echo '<div class="notice notice-warning inline rkwc-nudge-notice"><p>';
		echo '<strong>' . esc_html(
			sprintf(
				/* translators: %d: number of browser prints in the last 7 days. */
				_n( 'You printed %d receipt by hand this week.', 'You printed %d receipts by hand this week.', $count, 'receiptkit-for-woocommerce' ),
				$count
			)
		) . '</strong> ';
		echo wp_kses(
			sprintf(
				/* translators: 1: bridge download URL, 2: dismiss URL. */
				__( 'Install the free Receipt Bridge and they print themselves the moment an order comes in — no dialog, nobody at the computer. The first 500 automatic prints every month are free, and browser printing stays free and unlimited. <a href="%1$s" target="_blank" rel="noopener">Get the bridge</a> · <a href="%2$s">Remind me later</a>', 'receiptkit-for-woocommerce' ),
				esc_url( $dl_url ),
				esc_url( $dismiss )
			),
			array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
		);
		echo '</p></div>';
	}

	/**
	 * "Update previews from my store": send the store sample with apply=all,
	 * then show the result on the Templates tab.
	 */
	public function handle_update_previews() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_update_previews' );

		// The picker's choice (template ids); no picker (no script): every template.
		$ids = null;
		if ( isset( $_POST['rkwc_picker'] ) ) {
			$ids = array();
			$raw = isset( $_POST['template_ids'] ) && is_array( $_POST['template_ids'] ) ? wp_unslash( $_POST['template_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is matched against a UUID pattern below.
			foreach ( $raw as $id ) {
				$id = is_string( $id ) ? strtolower( trim( $id ) ) : '';
				if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ) {
					$ids[] = $id;
				}
			}
		}
		$res  = RKWC_Store_Sample::send( 'all', $ids );
		$args = array( 'page' => self::PAGE_SLUG );
		if ( is_wp_error( $res ) ) {
			$args['rkwc_previews'] = 'error';
			$args['rkwc_message']  = rawurlencode( $res->get_error_message() );
		} else {
			$args['rkwc_previews'] = 'ok';
			$args['rkwc_count']    = isset( $res['updated'] ) ? (int) $res['updated'] : 0;
			// Previews here read the templates through this cache.
			RKWC_Template_Cache::clear();
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#templates' );
		exit;
	}

	/**
	 * "Add the latest starter templates": send the store sample with
	 * apply=starters, then show the result on the Templates tab.
	 */
	public function handle_add_starters() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_add_starters' );
		$res  = RKWC_Store_Sample::send( 'starters' );
		$args = array( 'page' => self::PAGE_SLUG );
		if ( is_wp_error( $res ) ) {
			$args['rkwc_starters'] = 'error';
			$args['rkwc_message']  = rawurlencode( $res->get_error_message() );
		} else {
			$args['rkwc_starters'] = 'ok';
			$args['rkwc_count']    = isset( $res['updated'] ) ? (int) $res['updated'] : 0;
			// The new templates appear in the lists right away.
			RKWC_Template_Cache::clear();
			$base = untrailingslashit( ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE );
			delete_transient( 'rkwc_cfg_' . md5( $base . '|' . trim( (string) $this->options['api_key'] ) ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#templates' );
		exit;
	}

	/**
	 * AJAX: the account's WooCommerce templates for the "Update previews"
	 * picker ({ id, name, suggested }).
	 */
	public function ajax_store_sample_templates() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( 'rkwc_store_sample_templates' );
		$client = new RKWC_Api_Client( $this->options['api_base'], $this->options['api_key'] );
		$res    = $client->get_store_sample_templates();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$out = array();
		foreach ( isset( $res['templates'] ) && is_array( $res['templates'] ) ? $res['templates'] : array() as $t ) {
			if ( empty( $t['id'] ) ) {
				continue;
			}
			$out[] = array(
				'id'        => (string) $t['id'],
				'name'      => isset( $t['name'] ) ? (string) $t['name'] : (string) $t['id'],
				'suggested' => ! empty( $t['suggested'] ),
			);
		}
		wp_send_json_success( array( 'templates' => $out ) );
	}

	/**
	 * "Remind me later" on the nudge: hide it for 14 days, then back to settings.
	 */
	public function handle_dismiss_nudge() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_dismiss_nudge' );
		update_option( self::NUDGE_DISMISS_OPTION, time() + 14 * DAY_IN_SECONDS, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Orderable detected: tell the merchant the integration is on and where the
	 * matching templates and recipes are. Silent when Orderable isn't active.
	 */
	private function render_orderable_notice() {
		if ( ! RKWC_Integration_Orderable::is_active() ) {
			return;
		}
		$base        = untrailingslashit( ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE );
		$gallery_url = self::tracked_url( $base, '/dashboard/templates/gallery?category=woocommerce', 'orderable-notice' );
		$docs_url    = self::tracked_url( $base, '/docs/orderable', 'orderable-notice' );
		echo '<div class="notice notice-success inline rkwc-printer-notice"><p>';
		echo wp_kses(
			sprintf(
				/* translators: 1: template gallery URL, 2: Orderable docs URL. */
				__( '<strong>Orderable detected.</strong> Service type, delivery/pickup date and time slot, location, table number and tip are available in your templates as {{serviceType}}, {{serviceDateTime}}, {{locationName}}, {{tableNumber}} and {{tip}} — nothing to configure. Start from the <a href="%1$s" target="_blank" rel="noopener">“Orderable” templates in the gallery</a> and the “Orderable” recipes below. <a href="%2$s" target="_blank" rel="noopener">Orderable setup guide</a>.', 'receiptkit-for-woocommerce' ),
				esc_url( $gallery_url ),
				esc_url( $docs_url )
			),
			array( 'strong' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
		);
		echo '</p></div>';
	}

	/**
	 * "Hand-raise" request form for printers we don't support yet.
	 */
	private function render_handraise() {
		// Read once: closing it (×) hides it for this user for good.
		if ( get_user_meta( get_current_user_id(), self::HANDRAISE_DISMISSED, true ) ) {
			return;
		}
		echo '<div class="rkwc-card rkwc-card--closable" data-rkwc-dismiss="handraise">';
		echo '<button type="button" class="rkwc-card__close" data-rkwc-close aria-label="' . esc_attr__( 'Dismiss', 'receiptkit-for-woocommerce' ) . '"><span aria-hidden="true">×</span></button>';
		echo '<div class="rkwc-card__head"><h2>' . esc_html__( 'Using a different printer?', 'receiptkit-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'ReceiptKit prints to Star Micronics, Epson, Rongta, Munbyn, and most ESC/POS-compatible thermal printers. If yours isn’t working or isn’t covered, tell us what you have — we add printer support based on demand, and we will email you when yours is supported.', 'receiptkit-for-woocommerce' ) . '</p></div>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rkwc_printer_request" />';
		wp_nonce_field( 'rkwc_printer_request' );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="rkwc_req_model">' . esc_html__( 'Printer make & model', 'receiptkit-for-woocommerce' ) . '</label></th>';
		echo '<td><input name="printer_model" id="rkwc_req_model" type="text" class="regular-text" required placeholder="' . esc_attr__( 'e.g. Epson TM-T20III', 'receiptkit-for-woocommerce' ) . '" /></td></tr>';

		echo '<tr><th scope="row"><label for="rkwc_req_volume">' . esc_html__( 'Orders per month', 'receiptkit-for-woocommerce' ) . '</label></th>';
		echo '<td><input name="order_volume" id="rkwc_req_volume" type="text" class="regular-text" placeholder="' . esc_attr__( 'e.g. 300', 'receiptkit-for-woocommerce' ) . '" /></td></tr>';

		echo '<tr><th scope="row"><label for="rkwc_req_email">' . esc_html__( 'Your email', 'receiptkit-for-woocommerce' ) . '</label></th>';
		echo '<td><input name="email" id="rkwc_req_email" type="email" class="regular-text" required value="' . esc_attr( get_option( 'admin_email' ) ) . '" /></td></tr>';

		echo '<tr><th scope="row"><label for="rkwc_req_note">' . esc_html__( 'Anything else?', 'receiptkit-for-woocommerce' ) . '</label></th>';
		echo '<td><textarea name="note" id="rkwc_req_note" class="large-text" rows="3"></textarea></td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Request printer support', 'receiptkit-for-woocommerce' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Handle a "Request printer support" submission.
	 */
	public function handle_printer_request() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_printer_request' );

		$model  = isset( $_POST['printer_model'] ) ? sanitize_text_field( wp_unslash( $_POST['printer_model'] ) ) : '';
		$volume = isset( $_POST['order_volume'] ) ? sanitize_text_field( wp_unslash( $_POST['order_volume'] ) ) : '';
		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$note   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		if ( '' === $model || '' === $email || ! is_email( $email ) ) {
			$this->redirect_request( 'error', __( 'Please provide a printer model and a valid email.', 'receiptkit-for-woocommerce' ) );
			return;
		}

		$message = sprintf(
			"WooCommerce printer support request\n\nPrinter: %s\nOrders/month: %s\nStore: %s\nPlugin version: %s\n\nNote:\n%s",
			$model,
			'' !== $volume ? $volume : '(not provided)',
			home_url(),
			RKWC_VERSION,
			'' !== $note ? $note : '(none)'
		);

		$result = RKWC_Api_Client::submit_contact(
			! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE,
			array(
				'name'    => get_bloginfo( 'name' ),
				'email'   => $email,
				'subject' => 'WooCommerce printer request: ' . $model,
				'message' => $message,
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->redirect_request( 'error', $result->get_error_message() );
			return;
		}
		$this->redirect_request( 'ok', '' );
	}

	/**
	 * Redirect back to the settings page with a request-result flag.
	 *
	 * @param string $status "ok" or "error".
	 * @param string $message Optional error message.
	 */
	private function redirect_request( $status, $message ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => self::PAGE_SLUG,
					'rkwc_req'     => $status,
					'rkwc_message' => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * A representative sample payload for test prints.
	 *
	 * @return array
	 */
	public static function sample_data() {
		$money = static function ( $amount ) {
			return RKWC_Order_Mapper::money_text( wc_price( $amount ) );
		};
		$now  = new WC_DateTime();
		$data = array(
			'storeName'       => get_bloginfo( 'name' ),
			'storeAddress'    => "123 Main Street\nSpringfield, IL 62704",
			'storePhone'      => '(555) 010-1000',
			'orderNumber'     => 'TEST-1001',
			'orderDate'       => wc_format_datetime( $now ),
			'orderTime'       => wc_format_datetime( $now, wc_time_format() ),
			'orderDateTime'   => wc_format_datetime( $now, wc_date_format() . ' ' . wc_time_format() ),
			'orderStatus'     => __( 'Processing', 'receiptkit-for-woocommerce' ),
			'shippingMethod'  => __( 'Local pickup', 'receiptkit-for-woocommerce' ),
			'items'           => array(
				array( 'name' => __( 'Sample Widget', 'receiptkit-for-woocommerce' ), 'sku' => 'SKU-001', 'qty' => '2', 'price' => $money( 9.99 ), 'total' => $money( 19.98 ), 'priceInclTax' => $money( 10.99 ), 'totalInclTax' => $money( 21.98 ), 'meta' => "Size: Large\nColor: Blue" ),
				array( 'name' => __( 'Sample Gadget', 'receiptkit-for-woocommerce' ), 'sku' => 'SKU-002', 'qty' => '1', 'price' => $money( 4.50 ), 'total' => $money( 4.50 ), 'priceInclTax' => $money( 4.95 ), 'totalInclTax' => $money( 4.95 ), 'meta' => '' ),
			),
			'subtotal'        => $money( 24.48 ),
			'subtotalInclTax' => $money( 26.93 ),
			// Empty when there is none, exactly as the order mapper sends it, so the
			// templates' "hide when empty" rows behave the same in a sample print.
			'discount'       => '',
			'coupons'        => '',
			'couponLines'    => array(),
			'shipping'       => $money( 5.00 ),
			'fees'           => '',
			'feeLines'       => array(),
			// With tax (prices-include-tax stores print these; 1.7.0+).
			'discountInclTax'  => '',
			'shippingInclTax'  => $money( 5.00 ),
			'feesInclTax'      => '',
			'pricesIncludeTax' => false,
			'tax'            => $money( 2.45 ),
			'taxLines'       => array(
				array( 'label' => __( 'Tax', 'receiptkit-for-woocommerce' ), 'amount' => $money( 2.45 ) ),
			),
			'total'          => $money( 31.93 ),
			// Plain-number twins of the totals (RKWC_Order_Mapper::amounts).
			'subtotalAmount' => 24.48,
			'discountAmount' => 0,
			'shippingAmount' => 5.0,
			'feesAmount'     => 0,
			'taxAmount'      => 2.45,
			'totalAmount'    => 31.93,
			'paymentMethod'  => __( 'Test payment', 'receiptkit-for-woocommerce' ),
			'payments'       => array(
				array( 'label' => __( 'Test payment', 'receiptkit-for-woocommerce' ), 'amount' => $money( 31.93 ) ),
			),
			'customerName'   => 'Jane Sample',
			'customerEmail'  => 'jane@example.com',
			// Shaped like the real thing: WooCommerce's formatted addresses start
			// with the recipient's name, one part per line.
			'customerPhone'  => '(555) 010-2222',
			'shippingAddress' => "Jane Sample\n123 Main Street\nApt 4\nSpringfield, IL 62704",
			'billingAddress' => "Jane Sample\n123 Main Street\nApt 4\nSpringfield, IL 62704",
			'customerNote'   => __( 'This is a ReceiptKit test print.', 'receiptkit-for-woocommerce' ),
			'metaFields'     => array(
				array( 'label' => __( 'Pickup time', 'receiptkit-for-woocommerce' ), 'value' => '6:30 PM' ),
			),
			// Matches the "Delivery/Pickup Ticket" starter's Extra-order-fields example.
			'deliveryTime'   => __( 'Today 6:30 PM', 'receiptkit-for-woocommerce' ),
		);

		// Integration fields, so the "Orderable" starters render fully on a test print.
		if ( RKWC_Integration_Orderable::is_active() ) {
			$data = array_merge( $data, RKWC_Integration_Orderable::sample_fields() );
		}

		return $data;
	}

	/**
	 * A representative sample refund payload for test prints of refund rules.
	 * Keys match the "WooCommerce Refund" starter template.
	 *
	 * @return array
	 */
	public static function sample_refund_data() {
		$money = static function ( $amount ) {
			return RKWC_Order_Mapper::money_text( wc_price( $amount ) );
		};
		$now     = new WC_DateTime();
		$ordered = new WC_DateTime( '-2 days' );
		$payment = __( 'Test payment', 'receiptkit-for-woocommerce' );
		// One Sample Widget (-9.99, tax -1.00) and its shipping (-5.00): -15.99.
		return array_merge(
			array(
				'context'          => 'refund',
				'storeName'        => get_bloginfo( 'name' ),
				'storeAddress'     => "123 Main Street\nSpringfield, IL 62704",
				'storePhone'       => '(555) 010-1000',
				'refundNumber'     => 'TEST-R-2001',
				'refundDate'       => wc_format_datetime( $now ),
				'refundTime'       => wc_format_datetime( $now, wc_time_format() ),
				'refundDateTime'   => wc_format_datetime( $now, wc_date_format() . ' ' . wc_time_format() ),
				'refundReason'     => __( 'Damaged in transit (test)', 'receiptkit-for-woocommerce' ),
				'refundedVia'      => $payment,
				'orderNumber'      => 'TEST-1001',
				'orderDate'        => wc_format_datetime( $ordered ),
				'orderTime'        => wc_format_datetime( $ordered, wc_time_format() ),
				'orderDateTime'    => wc_format_datetime( $ordered, wc_date_format() . ' ' . wc_time_format() ),
				'orderStatus'      => wc_get_order_status_name( 'completed' ),
				'orderTotal'       => $money( 31.93 ),
				'totalRefunded'    => $money( 15.99 ),
				'remainingTotal'   => $money( 15.94 ),
				'shippingMethod'   => '',
				'items'            => array(
					array(
						'name'         => __( 'Sample Widget', 'receiptkit-for-woocommerce' ),
						'sku'          => 'SKU-001',
						'qty'          => '1',
						'price'        => $money( -9.99 ),
						'total'        => $money( -9.99 ),
						'priceInclTax' => $money( -10.99 ),
						'totalInclTax' => $money( -10.99 ),
						'meta'         => '',
					),
				),
				'subtotal'         => $money( -9.99 ),
				'subtotalInclTax'  => $money( -10.99 ),
				'discount'         => '',
				'coupons'          => '',
				'couponLines'      => array(),
				'discountInclTax'  => '',
				'shipping'         => $money( -5.00 ),
				'shippingInclTax'  => $money( -5.00 ),
				'fees'             => '',
				'feesInclTax'      => '',
				'feeLines'         => array(),
				'pricesIncludeTax' => wc_prices_include_tax(),
				'tax'              => $money( -1.00 ),
				'taxLines'         => array(
					array( 'label' => __( 'Tax', 'receiptkit-for-woocommerce' ), 'amount' => $money( -1.00 ) ),
				),
				'total'            => $money( -15.99 ),
				'paymentMethod'    => $payment,
				'payments'         => array(
					array( 'label' => $payment, 'amount' => $money( -15.99 ) ),
				),
				'customerName'     => 'Jane Sample',
				'customerEmail'    => 'jane@example.com',
				'customerPhone'    => '(555) 010-2222',
				'shippingAddress'  => "Jane Sample\n456 Oak Avenue\nSpringfield, IL 62704",
				'billingAddress'   => "Jane Sample\n456 Oak Avenue\nSpringfield, IL 62704",
			),
			RKWC_Order_Mapper::amounts( -9.99, 0, -5.00, 0, -1.00, -15.99 )
		);
	}

	/**
	 * Show the result of a printer-support request after a redirect.
	 */
	public function maybe_render_test_notice() {
		// Read-only status display after our own wp_safe_redirect() — no state change,
		// so nonce verification is unnecessary here (mirrors core's settings-updated=true).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}

		if ( ! empty( $_GET['rkwc_previews'] ) ) {
			if ( 'ok' === sanitize_key( wp_unslash( $_GET['rkwc_previews'] ) ) ) {
				$count = isset( $_GET['rkwc_count'] ) ? absint( $_GET['rkwc_count'] ) : 0;
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf(
					/* translators: %d: number of templates updated. */
					_n( 'Updated the preview data of %d template with your store’s products and formats.', 'Updated the preview data of %d templates with your store’s products and formats.', $count, 'receiptkit-for-woocommerce' ),
					$count
				) ) . '</p></div>';
			} else {
				$msg = isset( $_GET['rkwc_message'] ) ? sanitize_text_field( wp_unslash( $_GET['rkwc_message'] ) ) : '';
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf(
					/* translators: %s: error message. */
					__( 'Could not update the previews: %s', 'receiptkit-for-woocommerce' ),
					$msg
				) ) . '</p></div>';
			}
		}

		if ( ! empty( $_GET['rkwc_starters'] ) ) {
			if ( 'ok' === sanitize_key( wp_unslash( $_GET['rkwc_starters'] ) ) ) {
				$count = isset( $_GET['rkwc_count'] ) ? absint( $_GET['rkwc_count'] ) : 0;
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf(
					/* translators: %d: number of templates added. */
					_n( 'Added %d starter template with your store’s logo, currency and products. Find it in the list below.', 'Added %d starter templates with your store’s logo, currency and products. Find them in the list below.', $count, 'receiptkit-for-woocommerce' ),
					$count
				) ) . '</p></div>';
			} else {
				$msg = isset( $_GET['rkwc_message'] ) ? sanitize_text_field( wp_unslash( $_GET['rkwc_message'] ) ) : '';
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf(
					/* translators: %s: error message. */
					__( 'Could not add the starter templates: %s', 'receiptkit-for-woocommerce' ),
					$msg
				) ) . '</p></div>';
			}
		}

		if ( ! empty( $_GET['rkwc_req'] ) ) {
			$status = sanitize_key( wp_unslash( $_GET['rkwc_req'] ) );
			if ( 'ok' === $status ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Thanks — your printer request was sent. We will email you when it is supported.', 'receiptkit-for-woocommerce' ) . '</p></div>';
			} else {
				$msg = isset( $_GET['rkwc_message'] ) ? sanitize_text_field( wp_unslash( $_GET['rkwc_message'] ) ) : '';
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf(
					/* translators: %s: error message. */
					__( 'Could not send request: %s', 'receiptkit-for-woocommerce' ),
					$msg
				) ) . '</p></div>';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}
}
