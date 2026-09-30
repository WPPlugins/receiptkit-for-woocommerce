<?php
/**
 * Store sample orders: send a few of the store's real orders to ReceiptKit so
 * the template designer can preview real receipts.
 *
 * Opt-in and owner-reviewed by design:
 *   - nothing is sent at connect, on a schedule, or from WooCommerce's own
 *     order screens;
 *   - the review UI on the settings page's Sample orders tab is the ONLY
 *     place that sends, and only when the owner clicks "Send to ReceiptKit"
 *     (the old admin.php?page=receiptkit-sample-orders redirects there);
 *   - each order is previewed exactly as it will be sent: the same
 *     RKWC_Order_Mapper output a print uses, after the chosen hiding;
 *   - customer details are hidden by default (replaced with placeholders in
 *     every mapped field), and notes / extra fields can be hidden too.
 *
 * ReceiptKit keeps at most 5 store samples per account, used only for
 * previews in the owner's own templates, until they are deleted (from the
 * settings page here, or in ReceiptKit) or the account is deleted.
 *
 * Orders are read only through WooCommerce's order API (wc_get_orders /
 * wc_get_order + WC_Order getters), so both post storage and HPOS work.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Sample_Orders {

	/** Hidden admin page (the old review screen; now redirects to the tab). */
	const PAGE_SLUG = 'receiptkit-sample-orders';

	/** The settings page tab this feature lives on (#sample-orders / ?tab=sample-orders). */
	const TAB = 'sample-orders';

	/**
	 * Settings for this feature (not autoloaded). last_sent is the last
	 * successful send: { count, at, orders: [ { id, label } ] }, so the review
	 * screen can start from what is on ReceiptKit now (the API's GET returns
	 * labels, not order refs).
	 */
	const OPTION = 'rkwc_sample_orders';

	/** Nonce action shared by the feature's AJAX endpoints. */
	const NONCE = 'rkwc_sample_orders';

	/** Per-user transient: the owner ticked the opt-in on the connect step. */
	const CONNECT_OPTIN = 'rkwc_connect_samples_';

	/** Most samples ReceiptKit keeps per store. */
	const MAX = 5;

	/** Longest label ReceiptKit accepts. */
	const LABEL_MAX = 60;

	/** Largest data object per sample ReceiptKit accepts (bytes of JSON). */
	const DATA_MAX = 65536;

	/** How many recent orders the suggestions and "Browse" look through. */
	const SCAN_LIMIT = 200;

	/** Rows per page in "Browse recent orders". */
	const PER_PAGE = 20;

	/** Top-level keys the order mapper always sets (anything else came from extra fields or integrations). */
	const MAPPER_KEYS = array(
		'storeName', 'orderNumber', 'orderDate', 'orderTime', 'orderDateTime', 'orderStatus', 'shippingMethod',
		'items', 'subtotal', 'subtotalInclTax', 'discount', 'coupons', 'shipping', 'fees', 'tax', 'taxLines',
		'total', 'paymentMethod', 'customerName', 'customerEmail', 'customerPhone', 'shippingAddress',
		'billingAddress', 'customerNote', 'metaFields',
	);

	/** @var array */
	private $options;

	/** @var string Admin page hook suffix. */
	private $hook_suffix = '';

	/** @var WC_Order[]|null Recent orders, loaded once per request. */
	private $recent = null;

	/**
	 * @param array $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Wire up hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 20 );
		add_action( 'wp_ajax_rkwc_samples_orders', array( $this, 'ajax_orders' ) );
		add_action( 'wp_ajax_rkwc_samples_preview', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_rkwc_samples_send', array( $this, 'ajax_send' ) );
		add_action( 'wp_ajax_rkwc_samples_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_rkwc_samples_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_rkwc_samples_settings', array( $this, 'ajax_settings' ) );
	}

	/* ─────────────────────────── Settings ────────────────────────────── */

	/**
	 * Feature settings merged over defaults.
	 *
	 * @return array{enabled:bool, hide_customer:bool, hide_notes:bool, new_seen:bool, last_sent:array}
	 */
	public static function get_settings() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$out    = wp_parse_args(
			$stored,
			array(
				'enabled'       => false,
				'hide_customer' => true,
				'hide_notes'    => false,
				'new_seen'      => false,
				'last_sent'     => array(),
			)
		);
		foreach ( array( 'enabled', 'hide_customer', 'hide_notes', 'new_seen' ) as $flag ) {
			$out[ $flag ] = (bool) $out[ $flag ];
		}
		$out['last_sent'] = is_array( $out['last_sent'] ) ? $out['last_sent'] : array();
		return $out;
	}

	/**
	 * Merge changes into the stored settings.
	 *
	 * @param array $changes Keys from get_settings().
	 * @return array The new settings.
	 */
	public static function update_settings( array $changes ) {
		$settings = array_merge( self::get_settings(), $changes );
		update_option( self::OPTION, $settings, false );
		return $settings;
	}

	/**
	 * URL of the settings page's Sample orders tab (where the review UI lives).
	 *
	 * @param array $args Extra query args.
	 * @return string Unescaped URL.
	 */
	public static function tab_url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => RKWC_Settings::PAGE_SLUG,
					'tab'  => self::TAB,
				),
				$args
			),
			admin_url( 'admin.php' )
		) . '#' . self::TAB;
	}

	/* ─────────────────────────── Admin page ──────────────────────────── */

	/**
	 * Register the old review screen without a menu entry (an empty parent
	 * keeps it reachable by URL; see RKWC_Browser_Print::add_page()). It only
	 * redirects to the Sample orders tab now, before any output.
	 */
	public function add_page() {
		$this->hook_suffix = add_submenu_page(
			'',
			__( 'Choose sample orders', 'receiptkit-for-woocommerce' ),
			__( 'Choose sample orders', 'receiptkit-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'redirect_to_tab' )
		);
		if ( $this->hook_suffix ) {
			add_action( 'load-' . $this->hook_suffix, array( $this, 'redirect_to_tab' ) );
		}
	}

	/**
	 * The template a preview starts with: the first enabled print rule's, then
	 * any rule's, then a "Customer Receipt", then the first. Shared by the
	 * Sample orders previews, the Templates tab and the order-screen preview.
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
	 * Receipt previews in the review UI: the org's templates (from the
	 * briefly cached config the Templates tab uses), the default one, and what
	 * sample-orders.js needs to fetch a template (the Templates tab's cached
	 * rkwc_get_template endpoint) and render it in the browser with the hosted
	 * renderer browser printing uses. Rendering happens in the browser: no
	 * order data goes anywhere to draw a preview.
	 *
	 * @return array { templates, defaultTemplate, templateAction, templateNonce, fontBaseUrl }
	 */
	private function render_config() {
		$key       = isset( $this->options['api_key'] ) ? (string) $this->options['api_key'] : '';
		$base      = ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
		$templates = array();
		if ( '' !== $key && 0 === strpos( $key, 'rk_' ) ) {
			$config = RKWC_Api_Client::get_config_cached( $base, $key );
			if ( is_array( $config ) && ! empty( $config['templates'] ) && is_array( $config['templates'] ) ) {
				foreach ( $config['templates'] as $t ) {
					if ( is_array( $t ) && ! empty( $t['id'] ) ) {
						$templates[] = array(
							'id'   => (string) $t['id'],
							'name' => ! empty( $t['name'] ) ? (string) $t['name'] : (string) $t['id'],
						);
					}
				}
			}
		}

		return array(
			'templates'       => $templates,
			'defaultTemplate' => self::default_template_id( $this->options, $templates ),
			'templateAction'  => 'rkwc_get_template',
			'templateNonce'   => wp_create_nonce( 'rkwc_get_template' ),
			'fontBaseUrl'     => untrailingslashit( $base ),
		);
	}

	/**
	 * Sample orders tab assets; called by RKWC_Settings::enqueue_assets() on
	 * the settings page (which already loads admin.css and the hosted
	 * renderer). sample-orders.js starts nothing until the tab is shown.
	 */
	public function enqueue_tab_assets() {
		$js_path = RKWC_PLUGIN_DIR . 'assets/js/sample-orders.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-sample-orders', RKWC_PLUGIN_URL . 'assets/js/sample-orders.js', array(), $js_ver, true );

		$settings = self::get_settings();
		$data     = array_merge(
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE ),
				'max'          => self::MAX,
				'labelMax'     => self::LABEL_MAX,
				'enabled'      => $settings['enabled'],
				'hideCustomer' => $settings['hide_customer'],
				'hideNotes'    => $settings['hide_notes'],
				'i18n'         => self::js_i18n(),
			),
			$this->render_config()
		);
		wp_localize_script( 'rkwc-sample-orders', 'rkwcSamples', $data );
	}

	/**
	 * Strings for sample-orders.js (the repo translates JS text in PHP).
	 *
	 * @return array
	 */
	private static function js_i18n() {
		return array(
			'loading'        => __( 'Loading…', 'receiptkit-for-woocommerce' ),
			'error'          => __( 'Error:', 'receiptkit-for-woocommerce' ),
			'unknown'        => __( 'Unknown error.', 'receiptkit-for-woocommerce' ),
			'noOrders'       => __( 'No orders found yet. Sample orders come from your store’s real orders, so come back after your first few orders.', 'receiptkit-for-woocommerce' ),
			'noMatches'      => __( 'No recent orders match these filters.', 'receiptkit-for-woocommerce' ),
			'include'        => __( 'Include', 'receiptkit-for-woocommerce' ),
			'label'          => __( 'Name in the designer', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order number. */
			'includeN'       => __( 'Include order #%s', 'receiptkit-for-woocommerce' ),
			'notIncluded'    => __( 'Not included', 'receiptkit-for-woocommerce' ),
			'buildingPreview' => __( 'Building the preview…', 'receiptkit-for-woocommerce' ),
			'sendFailed'     => __( 'The sample orders were not sent.', 'receiptkit-for-woocommerce' ),
			'remove'         => __( 'Remove', 'receiptkit-for-woocommerce' ),
			'add'            => __( 'Add', 'receiptkit-for-woocommerce' ),
			'added'          => __( 'Added', 'receiptkit-for-woocommerce' ),
			'rawData'        => __( 'For developers: the exact data sent (raw JSON)', 'receiptkit-for-woocommerce' ),
			'hiddenTag'      => __( 'hidden', 'receiptkit-for-woocommerce' ),
			'hiddenLegend'   => __( 'Highlighted values are placeholders: the real values are not sent.', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order number. */
			'orderN'         => __( 'Order #%s', 'receiptkit-for-woocommerce' ),
			/* translators: 1: number of orders selected, 2: the maximum (5). */
			'selectedCount'  => __( '%1$d of %2$d selected', 'receiptkit-for-woocommerce' ),
			'sending'        => __( 'Sending…', 'receiptkit-for-woocommerce' ),
			'nothingPicked'  => __( 'Select at least one order to send.', 'receiptkit-for-woocommerce' ),
			'alreadyListed'  => __( 'That order is already in the list.', 'receiptkit-for-woocommerce' ),
			'enterNumber'    => __( 'Enter an order number.', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order number being added. */
			'replaceTitle'   => __( 'Which order should #%s replace?', 'receiptkit-for-woocommerce' ),
			/* translators: %d: the maximum number of sample orders (5). */
			'replaceDesc'    => __( 'You can send up to %d orders. Choose the one to swap out.', 'receiptkit-for-woocommerce' ),
			'replace'        => __( 'Replace this one', 'receiptkit-for-woocommerce' ),
			'cancel'         => __( 'Cancel', 'receiptkit-for-woocommerce' ),
			'prev'           => __( '‹ Newer', 'receiptkit-for-woocommerce' ),
			'next'           => __( 'Older ›', 'receiptkit-for-woocommerce' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'         => __( 'Page %1$d of %2$d', 'receiptkit-for-woocommerce' ),
			'colDate'        => __( 'Date', 'receiptkit-for-woocommerce' ),
			'colOrder'       => __( 'Order', 'receiptkit-for-woocommerce' ),
			'colTotal'       => __( 'Total', 'receiptkit-for-woocommerce' ),
			'colShipping'    => __( 'Shipping method', 'receiptkit-for-woocommerce' ),
			'colDetails'     => __( 'Details', 'receiptkit-for-woocommerce' ),
			'tagNote'        => __( 'note', 'receiptkit-for-woocommerce' ),
			'tagExtra'       => __( 'extra fields', 'receiptkit-for-woocommerce' ),
			'tagRefund'      => __( 'refund', 'receiptkit-for-woocommerce' ),
			'noShipping'     => __( 'No shipping', 'receiptkit-for-woocommerce' ),
			'rItems'         => __( 'Items', 'receiptkit-for-woocommerce' ),
			'rSubtotal'      => __( 'Subtotal', 'receiptkit-for-woocommerce' ),
			'rDiscount'      => __( 'Discount', 'receiptkit-for-woocommerce' ),
			'rShipping'      => __( 'Shipping', 'receiptkit-for-woocommerce' ),
			'rFees'          => __( 'Fees', 'receiptkit-for-woocommerce' ),
			'rTax'           => __( 'Tax', 'receiptkit-for-woocommerce' ),
			'rTotal'         => __( 'Total', 'receiptkit-for-woocommerce' ),
			'rPayment'       => __( 'Payment', 'receiptkit-for-woocommerce' ),
			'rCustomer'      => __( 'Customer', 'receiptkit-for-woocommerce' ),
			'rShipTo'        => __( 'Ship to', 'receiptkit-for-woocommerce' ),
			'rBillTo'        => __( 'Bill to', 'receiptkit-for-woocommerce' ),
			'rNote'          => __( 'Note', 'receiptkit-for-woocommerce' ),
			'rRefund'        => __( 'Refund', 'receiptkit-for-woocommerce' ),
			'rReason'        => __( 'Reason', 'receiptkit-for-woocommerce' ),
			'checking'       => __( 'Checking ReceiptKit…', 'receiptkit-for-woocommerce' ),
			'deleteConfirm'  => __( 'Delete your sample orders from ReceiptKit? Templates that use them go back to their own sample data. Nothing changes in your store.', 'receiptkit-for-woocommerce' ),
			'deleting'       => __( 'Deleting…', 'receiptkit-for-woocommerce' ),
			'saved'          => __( 'Saved', 'receiptkit-for-woocommerce' ),
			/* translators: %d: number of orders in the list. */
			'tabSelected'    => __( 'Selected orders (%d)', 'receiptkit-for-woocommerce' ),
			'viewAs'         => __( 'Preview as', 'receiptkit-for-woocommerce' ),
			'viewReceipt'    => __( 'Receipt', 'receiptkit-for-woocommerce' ),
			'viewData'       => __( 'Data sent', 'receiptkit-for-woocommerce' ),
			'rendering'      => __( 'Rendering…', 'receiptkit-for-woocommerce' ),
			/* translators: %s: order number. */
			'receiptAlt'     => __( 'Receipt preview for order #%s', 'receiptkit-for-woocommerce' ),
			'placeholders'   => __( 'Customer details shown as placeholders', 'receiptkit-for-woocommerce' ),
			'turnOnFirst'    => __( 'Sample orders are off. Turn them on and add this order to your selection? Nothing is sent until you click “Send to ReceiptKit”.', 'receiptkit-for-woocommerce' ),
			'renderFailed'   => __( 'The receipt preview is not available right now, so this shows the data sent.', 'receiptkit-for-woocommerce' ),
		);
	}

	/**
	 * The old standalone review screen: kept only so old links (and bookmarks)
	 * land on the settings page's Sample orders tab, which now holds the UI.
	 * Runs on load-{hook}, before any output.
	 */
	public function redirect_to_tab() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Read-only: carry the connect notice through (see RKWC_Connect::render_notices()).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$args = array();
		foreach ( array( 'rkwc_connect', 'rkwc_org', 'rkwc_seeded' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$args[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		wp_safe_redirect( self::tab_url( $args ) );
		exit;
	}

	/**
	 * The settings page's Sample orders tab: a compact strip (on/off switch,
	 * status, delete), then the review UI when the feature is on. The review
	 * UI is a static shell; sample-orders.js fills it the first time the tab
	 * is shown (nothing is fetched before that).
	 */
	public static function render_tab() {
		$s = self::get_settings();

		// ── Strip ──
		echo '<div class="rkwc-card rkwc-samples-card rkwc-samples-strip' . ( $s['enabled'] ? ' is-on' : '' ) . '" data-rkwc-samples-card>';
		echo '<div class="rkwc-samples-strip__row">';
		echo '<label class="rkwc-switch"><input type="checkbox" id="rkwc-samples-enabled" data-rkwc-samples-setting="enabled" aria-describedby="rkwc-samples-enabled-desc"' . checked( $s['enabled'], true, false ) . ' /><span class="rkwc-switch__track" aria-hidden="true"></span></label>';
		echo '<label class="rkwc-samples-strip__title" for="rkwc-samples-enabled"><strong>' . esc_html__( 'Use my store’s orders as sample data', 'receiptkit-for-woocommerce' ) . '</strong></label>';
		echo '<span class="rkwc-samples-card__status"><span class="dashicons dashicons-cloud" aria-hidden="true"></span><span data-rkwc-samples-status></span></span>';
		echo '<button type="button" class="button-link rkwc-btn-danger-link rkwc-samples-strip__delete" data-rkwc-samples-delete hidden>' . esc_html__( 'Delete my samples from ReceiptKit', 'receiptkit-for-woocommerce' ) . '</button>';
		echo '<span class="rkwc-samples-inline-msg" data-rkwc-samples-card-msg role="status"></span>';
		if ( ! $s['new_seen'] ) {
			echo '<button type="button" class="button-link rkwc-samples-dismiss" data-rkwc-samples-dismiss>' . esc_html__( 'Dismiss', 'receiptkit-for-woocommerce' ) . '</button>';
		}
		echo '</div>';
		// Off: what the feature is, instead of the selection UI.
		echo '<div class="rkwc-samples-strip__off" data-rkwc-samples-offinfo' . ( $s['enabled'] ? ' hidden' : '' ) . '>';
		echo '<p>' . esc_html__( 'Choose a few of your store’s real orders for the ReceiptKit designer to use as sample data, so your templates preview with real items, prices, notes and extra fields instead of made-up data. Come back here any time to change or delete them.', 'receiptkit-for-woocommerce' ) . '</p>';
		echo '<p class="description" id="rkwc-samples-enabled-desc">' . esc_html__( 'You choose and review every order before anything is sent, and customer details are hidden by default. Nothing is ever sent automatically.', 'receiptkit-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';

		// ── Review UI (on) ──
		$settings     = $s;
		$opts         = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$base         = is_array( $opts ) && ! empty( $opts['api_base'] ) ? $opts['api_base'] : RKWC_DEFAULT_API_BASE;
		$designer_url = RKWC_Settings::link( $base, '/dashboard/templates', 'sample-orders' );
		?>
		<div class="rkwc-samples-page rkwc-samples-review" data-rkwc-samples-review<?php echo $s['enabled'] ? '' : ' hidden'; ?>>
			<p class="rkwc-samples-lead"><?php esc_html_e( 'Pick up to 5 orders. The ReceiptKit designer uses them as sample data, so you see real items, prices, notes and extra fields while you design.', 'receiptkit-for-woocommerce' ); ?></p>

			<?php // Action bar: stays at the top while scrolling through the previews. ?>
			<div class="rkwc-samples-bar" data-rkwc-samples-bar>
				<div class="rkwc-samples-bar__row">
					<span class="rkwc-samples-bar__count" data-rkwc-samples-count></span>
					<fieldset class="rkwc-samples-hide">
						<legend class="screen-reader-text"><?php esc_html_e( 'Privacy', 'receiptkit-for-woocommerce' ); ?></legend>
						<label title="<?php esc_attr_e( 'Names, email, phone, company and billing/shipping addresses are replaced with placeholders everywhere they appear.', 'receiptkit-for-woocommerce' ); ?>">
							<input type="checkbox" data-rkwc-samples-hide="customer"<?php checked( $settings['hide_customer'] ); ?> />
							<?php esc_html_e( 'Hide customer details', 'receiptkit-for-woocommerce' ); ?>
						</label>
						<label title="<?php esc_attr_e( 'Customer notes, refund reasons and your extra order fields are free text that can contain personal details. Check them below, or hide them.', 'receiptkit-for-woocommerce' ); ?>">
							<input type="checkbox" data-rkwc-samples-hide="notes"<?php checked( $settings['hide_notes'] ); ?> />
							<?php esc_html_e( 'Hide notes and extra fields', 'receiptkit-for-woocommerce' ); ?>
						</label>
					</fieldset>
					<span class="description rkwc-samples-bar__note"><?php esc_html_e( 'Nothing is sent until you click Send.', 'receiptkit-for-woocommerce' ); ?></span>
					<button type="button" class="button button-primary rkwc-samples-bar__send" data-rkwc-samples-send disabled><?php esc_html_e( 'Send to ReceiptKit', 'receiptkit-for-woocommerce' ); ?></button>
				</div>
				<div class="rkwc-samples-bar__tpl" data-rkwc-samples-tplrow hidden>
					<label for="rkwc-samples-template"><?php esc_html_e( 'Preview with:', 'receiptkit-for-woocommerce' ); ?></label>
					<select id="rkwc-samples-template" data-rkwc-samples-template></select>
				</div>
				<p class="description rkwc-samples-bar__replace" data-rkwc-samples-replacing></p>
			</div>
			<div class="rkwc-samples-result" data-rkwc-samples-result role="status" aria-live="polite" hidden></div>
			<p class="rkwc-samples-done" data-rkwc-samples-done hidden>
				<a class="button button-primary" href="<?php echo $designer_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url()'d by link(). ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open your templates in ReceiptKit', 'receiptkit-for-woocommerce' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
			</p>
			<p class="rkwc-samples-privacy">
				<span class="dashicons dashicons-shield" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Hidden details are replaced with placeholders, and each preview shows exactly what is sent. Sample orders are only used for previews in your own templates; nothing is printed or shared.', 'receiptkit-for-woocommerce' ); ?></span>
			</p>

			<div class="nav-tab-wrapper rkwc-tabs rkwc-samples-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Sample orders', 'receiptkit-for-woocommerce' ); ?>">
				<button type="button" class="nav-tab nav-tab-active" role="tab" id="rkwc-samples-tab-selected" aria-controls="rkwc-samples-panel-selected" aria-selected="true" data-rkwc-samples-tab="selected"><?php esc_html_e( 'Selected orders', 'receiptkit-for-woocommerce' ); ?></button>
				<button type="button" class="nav-tab" role="tab" id="rkwc-samples-tab-browse" aria-controls="rkwc-samples-panel-browse" aria-selected="false" tabindex="-1" data-rkwc-samples-tab="browse"><?php esc_html_e( 'Browse your orders', 'receiptkit-for-woocommerce' ); ?></button>
			</div>

			<div class="rkwc-card rkwc-samples-panel" id="rkwc-samples-panel-selected" role="tabpanel" aria-labelledby="rkwc-samples-tab-selected" tabindex="0">
				<p class="description rkwc-samples-intro" data-rkwc-samples-suggested-desc><?php esc_html_e( 'Suggested from your recent orders for variety: different shipping methods, a customer note, extra fields and a refund where your store has them. Change the list as you like.', 'receiptkit-for-woocommerce' ); ?></p>
				<div class="rkwc-samples-current" data-rkwc-samples-current hidden>
					<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
					<p>
						<span data-rkwc-samples-current-text></span>
						<button type="button" class="button-link" data-rkwc-samples-startover><?php esc_html_e( 'Start over with suggested orders', 'receiptkit-for-woocommerce' ); ?></button>
					</p>
				</div>
				<p class="description rkwc-samples-missing" data-rkwc-samples-missing hidden></p>
				<div class="rkwc-samples-list" data-rkwc-samples-list aria-live="polite" aria-busy="true">
					<p class="rkwc-samples-loading"><span class="spinner is-active"></span><?php esc_html_e( 'Loading…', 'receiptkit-for-woocommerce' ); ?></p>
					<?php for ( $i = 0; $i < 3; $i++ ) : ?>
						<div class="rkwc-samples-item rkwc-samples-item--skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
					<?php endfor; ?>
				</div>
			</div>

			<div class="rkwc-card rkwc-samples-panel" id="rkwc-samples-panel-browse" role="tabpanel" aria-labelledby="rkwc-samples-tab-browse" tabindex="0" hidden>
				<form class="rkwc-samples-bynumber" data-rkwc-samples-bynumber role="search">
					<label class="screen-reader-text" for="rkwc-samples-number"><?php esc_html_e( 'Find an order by number', 'receiptkit-for-woocommerce' ); ?></label>
					<span class="rkwc-input-group">
						<input type="search" id="rkwc-samples-number" inputmode="numeric" autocomplete="off" aria-describedby="rkwc-samples-number-msg" placeholder="<?php esc_attr_e( 'Find order #…', 'receiptkit-for-woocommerce' ); ?>" />
						<button type="submit" class="button"><?php esc_html_e( 'Add', 'receiptkit-for-woocommerce' ); ?></button>
					</span>
					<span class="rkwc-samples-inline-msg" id="rkwc-samples-number-msg" data-rkwc-samples-bynumber-msg role="status"></span>
				</form>
				<div class="rkwc-samples-filters">
					<label><input type="checkbox" data-rkwc-samples-filter="note" /> <?php esc_html_e( 'Has a note', 'receiptkit-for-woocommerce' ); ?></label>
					<label><input type="checkbox" data-rkwc-samples-filter="extra" /> <?php esc_html_e( 'Has extra fields', 'receiptkit-for-woocommerce' ); ?></label>
					<label><input type="checkbox" data-rkwc-samples-filter="refunded" /> <?php esc_html_e( 'Refunded', 'receiptkit-for-woocommerce' ); ?></label>
					<label class="rkwc-samples-filters__select"><?php esc_html_e( 'Shipping method', 'receiptkit-for-woocommerce' ); ?>
						<select data-rkwc-samples-filter="shipping"><option value=""><?php esc_html_e( 'Any', 'receiptkit-for-woocommerce' ); ?></option></select>
					</label>
				</div>
				<div data-rkwc-samples-browse-body></div>
			</div>

			<div class="rkwc-modal-overlay" data-rkwc-samples-replace>
				<div class="rkwc-modal rkwc-samples-replace" role="dialog" aria-modal="true" aria-labelledby="rkwc-samples-replace-title" aria-describedby="rkwc-samples-replace-desc">
					<div class="rkwc-modal__head"><h2 class="rkwc-modal__title" id="rkwc-samples-replace-title"></h2></div>
					<div class="rkwc-modal__body"><p class="description" id="rkwc-samples-replace-desc"></p><ul class="rkwc-samples-replace__list" data-rkwc-samples-replace-list></ul></div>
					<div class="rkwc-modal__foot"><button type="button" class="button" data-rkwc-samples-replace-cancel><?php esc_html_e( 'Cancel', 'receiptkit-for-woocommerce' ); ?></button></div>
				</div>
			</div>
		</div>
		<?php
	}

	/* ─────────────────────────── AJAX ────────────────────────────────── */

	/**
	 * Capability + nonce gate for every endpoint.
	 */
	private function guard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
	}

	/**
	 * @return RKWC_Api_Client
	 */
	private function client() {
		return new RKWC_Api_Client( isset( $this->options['api_base'] ) ? $this->options['api_base'] : '', isset( $this->options['api_key'] ) ? $this->options['api_key'] : '' );
	}

	/**
	 * Read a boolean POST flag.
	 *
	 * @param string $key POST key.
	 * @return bool|null Null when absent.
	 */
	private static function post_flag( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		$raw = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		return in_array( $raw, array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * AJAX: order lists. mode=start | suggested | browse | number | id.
	 *
	 * "start" is the review screen's first load: the orders already on
	 * ReceiptKit (from the local last-send record, checked against the GET)
	 * when there are any, otherwise the suggestions; plus the status line.
	 */
	public function ajax_orders() {
		$this->guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'suggested';

		if ( 'start' === $mode ) {
			wp_send_json_success( $this->start_view() );
		}

		if ( 'number' === $mode ) {
			$number = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '';
			$order  = $this->find_by_number( $number );
			if ( ! $order ) {
				wp_send_json_error(
					array(
						/* translators: %s: order number the owner typed. */
						'message' => sprintf( __( 'No order #%s found.', 'receiptkit-for-woocommerce' ), ltrim( $number, '#' ) ),
					)
				);
			}
			wp_send_json_success( array( 'orders' => array( $this->summary( $order ) ) ) );
		}

		// "Use as sample" on the Templates tab: one order by id.
		if ( 'id' === $mode ) {
			$order = $this->get_order( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 );
			if ( ! $order || ! in_array( 'wc-' . $order->get_status(), self::statuses(), true ) ) {
				wp_send_json_error( array( 'message' => __( 'Only paid, completed, on-hold or refunded orders can be used as samples.', 'receiptkit-for-woocommerce' ) ) );
			}
			wp_send_json_success( array( 'orders' => array( $this->summary( $order ) ) ) );
		}

		if ( 'browse' === $mode ) {
			$page     = isset( $_POST['page'] ) ? max( 1, absint( $_POST['page'] ) ) : 1;
			$filters  = array(
				'note'     => (bool) self::post_flag( 'note' ),
				'extra'    => (bool) self::post_flag( 'extra' ),
				'refunded' => (bool) self::post_flag( 'refunded' ),
				'shipping' => isset( $_POST['shipping'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping'] ) ) : '',
			);
			wp_send_json_success( $this->browse( $page, $filters ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_send_json_success( array( 'orders' => $this->suggested_rows() ) );
	}

	/**
	 * The suggested orders as list rows.
	 *
	 * @return array[]
	 */
	private function suggested_rows() {
		$orders = array();
		foreach ( $this->suggest() as $order ) {
			$orders[] = $this->summary( $order );
		}
		return $orders;
	}

	/**
	 * The review screen's starting list. When samples were sent before, the
	 * orders from the local last-send record (ReceiptKit's GET has labels but
	 * no order refs), narrowed to the labels ReceiptKit still has, with their
	 * sent labels, skipping orders no longer in WooCommerce. Otherwise (first
	 * time, deleted on ReceiptKit, nothing left) the suggestions.
	 *
	 * @return array { orders, current, intro, missing, status }
	 */
	private function start_view() {
		$remote = $this->client()->get_sample_orders();
		$status = is_wp_error( $remote ) ? null : $this->status_view( $remote );
		$last   = self::get_settings()['last_sent'];
		$stored = isset( $last['orders'] ) && is_array( $last['orders'] ) ? $last['orders'] : array();

		$orders  = array();
		$missing = 0;
		// Nothing on ReceiptKit any more (deleted there): start fresh.
		if ( ! empty( $stored ) && ! ( $status && 0 === $status['count'] ) ) {
			$kept = $stored;
			if ( $status ) {
				$pool    = wp_list_pluck( $status['samples'], 'label' );
				$matched = array();
				foreach ( $stored as $row ) {
					$label = is_array( $row ) && isset( $row['label'] ) ? (string) $row['label'] : '';
					$at    = array_search( $label, $pool, true );
					if ( false !== $at ) {
						$matched[] = $row;
						unset( $pool[ $at ] );
					}
				}
				// No label matches at all means they were renamed in ReceiptKit: keep the record.
				if ( ! empty( $matched ) ) {
					$kept = $matched;
				}
			}
			foreach ( $kept as $row ) {
				$id = is_array( $row ) && isset( $row['id'] ) ? absint( $row['id'] ) : 0;
				if ( ! $id ) {
					continue;
				}
				$order = $this->get_order( $id );
				if ( ! $order ) {
					$missing++;
					continue;
				}
				$summary = $this->summary( $order );
				$label   = isset( $row['label'] ) ? self::clean_label( (string) $row['label'] ) : '';
				if ( '' !== $label ) {
					$summary['label'] = $label;
				}
				$orders[] = $summary;
				if ( count( $orders ) >= self::MAX ) {
					break;
				}
			}
		}

		$current = ! empty( $orders );
		$count   = count( $orders );
		return array(
			'orders'  => $current ? $orders : $this->suggested_rows(),
			'current' => $current,
			'intro'   => $current ? sprintf(
				/* translators: %d: number of sample orders already on ReceiptKit. */
				_n( '%d order is on ReceiptKit now. Untick or remove it if you don’t want it, add others from “Browse your orders”, then click “Send to ReceiptKit”.', 'These %d orders are on ReceiptKit now. Untick or remove any you don’t want, add others from “Browse your orders”, then click “Send to ReceiptKit”.', $count, 'receiptkit-for-woocommerce' ),
				$count
			) : '',
			'missing' => $missing ? sprintf(
				/* translators: %d: number of previously sent orders that were deleted from WooCommerce. */
				_n( '%d order you sent before is no longer in WooCommerce, so it was left out.', '%d orders you sent before are no longer in WooCommerce, so they were left out.', $missing, 'receiptkit-for-woocommerce' ),
				$missing
			) : '',
			'status'  => $status ? $status['replaceText'] : '',
		);
	}

	/**
	 * AJAX: the exact data that would be sent for some orders, with the
	 * chosen hiding applied.
	 */
	public function ajax_preview() {
		$this->guard();
		$ids           = $this->posted_ids();
		$hide_customer = (bool) self::post_flag( 'hideCustomer' );
		$hide_notes    = (bool) self::post_flag( 'hideNotes' );

		$out = array();
		foreach ( $ids as $id ) {
			$order = $this->get_order( $id );
			if ( ! $order ) {
				$out[] = array(
					'id'    => $id,
					'error' => __( 'Order not found.', 'receiptkit-for-woocommerce' ),
				);
				continue;
			}
			$sample = $this->build_sample( $order, $hide_customer, $hide_notes );
			$out[]  = array(
				'id'         => $id,
				'data'       => $sample['data'],
				'hiddenKeys' => $sample['hiddenKeys'],
				'error'      => $sample['tooLarge'] ? __( 'This order is too large to use as a sample (over 64 KB of receipt data).', 'receiptkit-for-woocommerce' ) : '',
			);
		}
		wp_send_json_success( array( 'orders' => $out ) );
	}

	/**
	 * AJAX: "Send to ReceiptKit". Rebuilds each order's data on the server with
	 * the same code the preview used, then replaces the store's samples on
	 * ReceiptKit. The only place order data is sent from.
	 */
	public function ajax_send() {
		$this->guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() verified the nonce; JSON decoded + each field sanitized below.
		$raw     = isset( $_POST['orders'] ) ? wp_unslash( $_POST['orders'] ) : '[]';
		$decoded = json_decode( is_string( $raw ) ? $raw : '', true );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one order to send.', 'receiptkit-for-woocommerce' ) ) );
		}
		if ( count( $decoded ) > self::MAX ) {
			/* translators: %d: maximum number of sample orders (5). */
			wp_send_json_error( array( 'message' => sprintf( __( 'You can send up to %d sample orders.', 'receiptkit-for-woocommerce' ), self::MAX ) ) );
		}
		$hide_customer = (bool) self::post_flag( 'hideCustomer' );
		$hide_notes    = (bool) self::post_flag( 'hideNotes' );

		$payload = array();
		$seen    = array();
		foreach ( $decoded as $row ) {
			$id = is_array( $row ) && isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( ! $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$order       = $this->get_order( $id );
			if ( ! $order ) {
				/* translators: %d: order ID. */
				wp_send_json_error( array( 'message' => sprintf( __( 'Order %d was not found.', 'receiptkit-for-woocommerce' ), $id ) ) );
			}
			$sample = $this->build_sample( $order, $hide_customer, $hide_notes );
			if ( $sample['tooLarge'] ) {
				/* translators: %s: order number. */
				wp_send_json_error( array( 'message' => sprintf( __( 'Order #%s is too large to use as a sample (over 64 KB of receipt data).', 'receiptkit-for-woocommerce' ), $order->get_order_number() ) ) );
			}
			$label     = isset( $row['label'] ) && is_string( $row['label'] ) ? self::clean_label( $row['label'] ) : '';
			$payload[] = array(
				'ref'    => 'order-' . $order->get_id(),
				'label'  => '' !== $label ? $label : $this->suggest_label( $order ),
				'data'   => $sample['data'],
				'hidden' => array(
					'customer' => $hide_customer,
					'notes'    => $hide_notes,
				),
			);
		}
		if ( empty( $payload ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one order to send.', 'receiptkit-for-woocommerce' ) ) );
		}

		// Remember the owner's choices for next time.
		self::update_settings(
			array(
				'enabled'       => true,
				'new_seen'      => true,
				'hide_customer' => $hide_customer,
				'hide_notes'    => $hide_notes,
			)
		);

		$result = $this->client()->put_sample_orders( $payload );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		// What was sent, so the review screen can start from it next time.
		$sent = array();
		foreach ( $payload as $row ) {
			$sent[] = array(
				'id'    => (int) substr( $row['ref'], strlen( 'order-' ) ),
				'label' => $row['label'],
			);
		}
		self::update_settings(
			array(
				'last_sent' => array(
					'count'  => count( $payload ),
					'at'     => time(),
					'orders' => $sent,
				),
			)
		);
		wp_send_json_success( $this->status_view( $result ) );
	}

	/**
	 * AJAX: what ReceiptKit holds for this store (status line).
	 */
	public function ajax_status() {
		$this->guard();
		$result = $this->client()->get_sample_orders();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $this->status_view( $result ) );
	}

	/**
	 * AJAX: "Delete my samples from ReceiptKit".
	 */
	public function ajax_delete() {
		$this->guard();
		$result = $this->client()->delete_sample_orders();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$deleted = isset( $result['deleted'] ) ? (int) $result['deleted'] : 0;
		self::update_settings( array( 'last_sent' => array() ) );
		wp_send_json_success(
			array(
				'deleted' => $deleted,
				'message' => sprintf(
					/* translators: %d: number of sample orders deleted. */
					_n( 'Deleted %d sample order from ReceiptKit.', 'Deleted %d sample orders from ReceiptKit.', $deleted, 'receiptkit-for-woocommerce' ),
					$deleted
				),
				'text'    => __( 'No sample orders on ReceiptKit.', 'receiptkit-for-woocommerce' ),
				'count'   => 0,
			)
		);
	}

	/**
	 * AJAX: the card's switches (enabled, hide_customer) and "New" dismissal.
	 */
	public function ajax_settings() {
		$this->guard();
		$changes = array();
		foreach ( array( 'enabled', 'hide_customer', 'new_seen' ) as $key ) {
			$value = self::post_flag( $key );
			if ( null !== $value ) {
				$changes[ $key ] = $value;
			}
		}
		if ( isset( $changes['enabled'] ) ) {
			$changes['new_seen'] = true;
		}
		$settings = self::update_settings( $changes );
		wp_send_json_success(
			array(
				'enabled'      => $settings['enabled'],
				'hideCustomer' => $settings['hide_customer'],
			)
		);
	}

	/**
	 * Shape a GET/PUT response for the status line.
	 *
	 * @param array $result { samples, limit }.
	 * @return array { count, text, replaceText, samples }
	 */
	private function status_view( $result ) {
		$samples = isset( $result['samples'] ) && is_array( $result['samples'] ) ? $result['samples'] : array();
		$count   = count( $samples );
		$latest  = 0;
		$rows    = array();
		foreach ( $samples as $s ) {
			$ts     = ! empty( $s['createdAt'] ) ? strtotime( (string) $s['createdAt'] ) : false;
			$latest = $ts && $ts > $latest ? $ts : $latest;
			$rows[] = array( 'label' => isset( $s['label'] ) ? sanitize_text_field( (string) $s['label'] ) : '' );
		}
		$replace = '';
		if ( 0 === $count ) {
			$text = __( 'No sample orders on ReceiptKit.', 'receiptkit-for-woocommerce' );
		} elseif ( $latest ) {
			$date = date_i18n( get_option( 'date_format' ), $latest );
			$text = sprintf(
				/* translators: 1: number of sample orders, 2: date they were sent. */
				_n( '%1$d sample order sent %2$s.', '%1$d sample orders sent %2$s.', $count, 'receiptkit-for-woocommerce' ),
				$count,
				$date
			);
			$replace = sprintf(
				/* translators: 1: number of sample orders already on ReceiptKit, 2: date they were sent. */
				_n( 'Replaces %1$d sample order you sent on %2$s.', 'Replaces the %1$d sample orders you sent on %2$s.', $count, 'receiptkit-for-woocommerce' ),
				$count,
				$date
			);
		} else {
			$text = sprintf(
				/* translators: %d: number of sample orders. */
				_n( '%d sample order on ReceiptKit.', '%d sample orders on ReceiptKit.', $count, 'receiptkit-for-woocommerce' ),
				$count
			);
			$replace = sprintf(
				/* translators: %d: number of sample orders already on ReceiptKit. */
				_n( 'Replaces %d sample order already on ReceiptKit.', 'Replaces the %d sample orders already on ReceiptKit.', $count, 'receiptkit-for-woocommerce' ),
				$count
			);
		}
		if ( '' !== $replace ) {
			$replace .= ' ' . __( 'Your templates keep the data they already show.', 'receiptkit-for-woocommerce' );
		}
		return array(
			'count'       => $count,
			'text'        => $text,
			'replaceText' => $replace,
			'samples'     => $rows,
		);
	}

	/**
	 * Order ids from POST ids[] (at most a page's worth).
	 *
	 * @return int[]
	 */
	private function posted_ids() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		$raw = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		$ids = array_values( array_unique( array_filter( $raw ) ) );
		return array_slice( $ids, 0, self::PER_PAGE );
	}

	/* ─────────────────────────── Orders ──────────────────────────────── */

	/**
	 * A real (non-refund) order by id.
	 *
	 * @param int $id Order id.
	 * @return WC_Order|null
	 */
	private function get_order( $id ) {
		$order = wc_get_order( $id );
		return ( $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ) ? $order : null;
	}

	/**
	 * Order statuses worth previewing (paid or at least placed; not drafts,
	 * failed or cancelled checkouts).
	 *
	 * @return string[]
	 */
	private static function statuses() {
		return array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' );
	}

	/**
	 * The store's most recent orders (up to SCAN_LIMIT), once per request.
	 *
	 * @return WC_Order[]
	 */
	private function recent_orders() {
		if ( null === $this->recent ) {
			$orders       = wc_get_orders(
				array(
					'limit'   => self::SCAN_LIMIT,
					'orderby' => 'date',
					'order'   => 'DESC',
					'type'    => 'shop_order',
					'status'  => self::statuses(),
					'return'  => 'objects',
				)
			);
			$this->recent = array_values(
				array_filter(
					(array) $orders,
					static function ( $o ) {
						return $o instanceof WC_Order && ! $o instanceof WC_Order_Refund;
					}
				)
			);
		}
		return $this->recent;
	}

	/**
	 * Find an order by the number the owner sees (which a sequential-numbers
	 * plugin may make differ from the id).
	 *
	 * @param string $number Typed order number ("1042" or "#1042").
	 * @return WC_Order|null
	 */
	private function find_by_number( $number ) {
		$number = trim( ltrim( trim( (string) $number ), '#' ) );
		if ( '' === $number ) {
			return null;
		}
		foreach ( $this->recent_orders() as $order ) {
			if ( (string) $order->get_order_number() === $number ) {
				return $order;
			}
		}
		if ( ctype_digit( $number ) ) {
			$order = $this->get_order( (int) $number );
			if ( $order && in_array( 'wc-' . $order->get_status(), self::statuses(), true ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Extra order fields configured in Settings (lines "meta_key | Label").
	 *
	 * @return string[]
	 */
	private function meta_keys() {
		return ! empty( $this->options['meta_keys'] ) && is_array( $this->options['meta_keys'] ) ? $this->options['meta_keys'] : array();
	}

	/**
	 * Facts about an order for suggestions, filters and the list rows.
	 *
	 * @param WC_Order $order The order.
	 * @return array{note:bool, extra:bool, refunded:bool, shipping:string}
	 */
	private function facts( WC_Order $order ) {
		$extra = false;
		foreach ( $this->meta_keys() as $line ) {
			$parts = explode( '|', (string) $line, 2 );
			$key   = trim( $parts[0] );
			// Customer/address meta is customer details, not an "extra field".
			if ( '' === $key || null !== self::customer_meta_field( $key ) ) {
				continue;
			}
			$value = $order->get_meta( $key );
			if ( is_array( $value ) || is_object( $value ) ? ! empty( $value ) : '' !== trim( (string) $value ) ) {
				$extra = true;
				break;
			}
		}
		return array(
			'note'     => '' !== trim( (string) $order->get_customer_note() ),
			'extra'    => $extra,
			'refunded' => 'refunded' === $order->get_status() || (float) $order->get_total_refunded() > 0,
			'shipping' => (string) $order->get_shipping_method(),
		);
	}

	/**
	 * One row for the lists.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private function summary( WC_Order $order ) {
		$facts   = $this->facts( $order );
		$created = $order->get_date_created();
		return array(
			'id'       => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'date'     => $created ? wc_format_datetime( $created ) : '',
			'total'    => RKWC_Order_Mapper::money_text( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ),
			'status'   => wc_get_order_status_name( $order->get_status() ),
			'shipping' => $facts['shipping'],
			'hasNote'  => $facts['note'],
			'hasExtra' => $facts['extra'],
			'refunded' => $facts['refunded'],
			'label'    => $this->suggest_label( $order, $facts ),
		);
	}

	/**
	 * An auto label such as "Local pickup, with note" (≤ 60 characters).
	 *
	 * @param WC_Order   $order The order.
	 * @param array|null $facts facts() result, if already computed.
	 * @return string
	 */
	private function suggest_label( WC_Order $order, $facts = null ) {
		$facts = is_array( $facts ) ? $facts : $this->facts( $order );
		$base  = '' !== $facts['shipping']
			? $facts['shipping']
			/* translators: %s: order number. */
			: sprintf( __( 'Order #%s', 'receiptkit-for-woocommerce' ), $order->get_order_number() );
		$tags = array();
		if ( $facts['note'] ) {
			$tags[] = __( 'with note', 'receiptkit-for-woocommerce' );
		}
		if ( $facts['extra'] ) {
			$tags[] = __( 'with extra fields', 'receiptkit-for-woocommerce' );
		}
		if ( $facts['refunded'] ) {
			$tags[] = __( 'refunded', 'receiptkit-for-woocommerce' );
		}
		$label = empty( $tags ) ? $base : $base . ', ' . implode( ', ', $tags );
		return self::clean_label( $label );
	}

	/**
	 * Sanitize a label to plain text of at most LABEL_MAX characters.
	 *
	 * @param string $label Raw label.
	 * @return string
	 */
	private static function clean_label( $label ) {
		$label = trim( sanitize_text_field( (string) $label ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::LABEL_MAX ) : substr( $label, 0, self::LABEL_MAX );
	}

	/**
	 * Five suggested orders, preferring variety: one with a customer note,
	 * one with extra fields, one refund, then different shipping methods,
	 * then the most recent. Skips near duplicates (same shipping method and
	 * items as a pick) while other orders remain.
	 *
	 * @return WC_Order[]
	 */
	private function suggest() {
		$pool   = array_slice( $this->recent_orders(), 0, 60 );
		$facts  = array();
		foreach ( $pool as $i => $order ) {
			$facts[ $i ] = $this->facts( $order );
		}
		// Same shipping method + same items = a near duplicate of a pick.
		$shapes = array();
		foreach ( $pool as $i => $order ) {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				$items[] = is_callable( array( $item, 'get_product_id' ) )
					? $item->get_product_id() . ':' . $item->get_variation_id()
					: $item->get_name();
			}
			sort( $items );
			$shapes[ $i ] = $facts[ $i ]['shipping'] . '|' . implode( ',', $items );
		}
		$picked  = array();
		$methods = array();
		$taken   = array();
		$dup     = static function ( $i ) use ( &$taken, $shapes ) {
			return isset( $taken[ $shapes[ $i ] ] );
		};
		$take    = static function ( $i ) use ( &$picked, &$methods, &$taken, $facts, $shapes ) {
			if ( ! isset( $picked[ $i ] ) && count( $picked ) < self::MAX ) {
				$picked[ $i ]                        = true;
				$methods[ $facts[ $i ]['shipping'] ] = true;
				$taken[ $shapes[ $i ] ]              = true;
			}
		};
		foreach ( array( 'note', 'extra', 'refunded' ) as $want ) {
			// The first match, unless it duplicates a pick and a later match doesn't.
			$first = null;
			foreach ( $facts as $i => $f ) {
				if ( ! $f[ $want ] ) {
					continue;
				}
				if ( null === $first ) {
					$first = $i;
					if ( isset( $picked[ $i ] ) || ! $dup( $i ) ) {
						break;
					}
				} elseif ( ! isset( $picked[ $i ] ) && ! $dup( $i ) ) {
					$first = $i;
					break;
				}
			}
			if ( null !== $first ) {
				$take( $first );
			}
		}
		foreach ( $facts as $i => $f ) {
			if ( ! isset( $methods[ $f['shipping'] ] ) ) {
				$take( $i );
			}
		}
		// Newest next, skipping near duplicates while other orders remain.
		foreach ( $facts as $i => $f ) {
			if ( ! $dup( $i ) ) {
				$take( $i );
			}
		}
		foreach ( $facts as $i => $f ) {
			$take( $i );
		}
		$out = array();
		foreach ( array_keys( $picked ) as $i ) {
			$out[] = $pool[ $i ];
		}
		// Newest first, like the order list.
		usort(
			$out,
			static function ( $a, $b ) {
				$da = $a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0;
				$db = $b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0;
				return $db - $da;
			}
		);
		return $out;
	}

	/**
	 * "Browse recent orders": filtered, paged view of the recent orders.
	 *
	 * @param int   $page    1-based page.
	 * @param array $filters { note, extra, refunded, shipping }.
	 * @return array
	 */
	private function browse( $page, array $filters ) {
		$rows    = array();
		$methods = array();
		foreach ( $this->recent_orders() as $order ) {
			$f = $this->facts( $order );
			if ( '' !== $f['shipping'] ) {
				$methods[ $f['shipping'] ] = true;
			}
			if ( ( $filters['note'] && ! $f['note'] ) || ( $filters['extra'] && ! $f['extra'] ) || ( $filters['refunded'] && ! $f['refunded'] ) ) {
				continue;
			}
			if ( '' !== $filters['shipping'] && $filters['shipping'] !== $f['shipping'] ) {
				continue;
			}
			$rows[] = $order;
		}
		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );
		$out   = array();
		foreach ( array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $order ) {
			$out[] = $this->summary( $order );
		}
		$methods = array_keys( $methods );
		sort( $methods );
		return array(
			'orders'          => $out,
			'page'            => $page,
			'pages'           => $pages,
			'total'           => $total,
			'shippingMethods' => $methods,
		);
	}

	/* ─────────────────────── Data + hiding ───────────────────────────── */

	/**
	 * The data sent for one order: exactly what a print of it gets from the
	 * mapper (plus its latest refund's fields when it has one, so refund
	 * templates preview too), after hiding.
	 *
	 * @param WC_Order $order         The order.
	 * @param bool     $hide_customer Replace customer details with placeholders.
	 * @param bool     $hide_notes    Replace notes and extra fields too.
	 * @return array{data:array, hiddenKeys:string[], tooLarge:bool}
	 */
	public function build_sample( WC_Order $order, $hide_customer, $hide_notes ) {
		$data    = RKWC_Order_Mapper::map( $order, $this->meta_keys() );
		$refunds = $order->get_refunds();
		if ( ! empty( $refunds ) && $refunds[0] instanceof WC_Order_Refund ) {
			$refund = RKWC_Order_Mapper::map_refund( $order, $refunds[0] );
			unset( $refund['context'] );
			foreach ( $refund as $key => $value ) {
				if ( ! array_key_exists( $key, $data ) ) {
					$data[ $key ] = $value;
				}
			}
		}

		$hidden = self::apply_hiding( $data, $order, $this->meta_keys(), (bool) $hide_customer, (bool) $hide_notes );
		$json   = wp_json_encode( $hidden['data'] );
		return array(
			'data'       => $hidden['data'],
			'hiddenKeys' => $hidden['keys'],
			'tooLarge'   => ! is_string( $json ) || strlen( $json ) > self::DATA_MAX,
		);
	}

	/**
	 * Placeholder values for customer details.
	 *
	 * @return array<string, string>
	 */
	private static function placeholders() {
		return array(
			/* translators: Placeholder first name that replaces a real customer's name in sample orders. */
			'first_name' => __( 'Jane', 'receiptkit-for-woocommerce' ),
			/* translators: Placeholder last name that replaces a real customer's name in sample orders. */
			'last_name'  => __( 'Sample', 'receiptkit-for-woocommerce' ),
			/* translators: Placeholder company name that replaces a real customer's company in sample orders. */
			'company'    => __( 'Sample Company', 'receiptkit-for-woocommerce' ),
			/* translators: Placeholder street address that replaces a real customer's address in sample orders. */
			'address_1'  => __( '123 Main Street', 'receiptkit-for-woocommerce' ),
			/* translators: Placeholder second address line (apartment, suite) in sample orders. */
			'address_2'  => __( 'Apt 4', 'receiptkit-for-woocommerce' ),
			/* translators: Placeholder city that replaces a real customer's city in sample orders. */
			'city'       => __( 'Springfield', 'receiptkit-for-woocommerce' ),
			'postcode'   => '00000',
			'email'      => 'customer@example.com',
			'phone'      => '(555) 010-0000',
		);
	}

	/**
	 * Replace customer details (and optionally notes / extra fields) in
	 * mapped order data.
	 *
	 * Customer details: the mapper's customer* keys and formatted addresses
	 * are replaced outright; configured extra fields whose meta key is a known
	 * WooCommerce customer/address field are replaced; and any remaining text
	 * that contains one of the customer's actual values (their name in a note
	 * or an item option, say) has that value swapped for the same placeholder.
	 *
	 * @param array    $data          Mapped data.
	 * @param WC_Order $order         The order.
	 * @param array    $meta_keys     Configured extra-field lines.
	 * @param bool     $hide_customer Replace customer details.
	 * @param bool     $hide_notes    Replace notes and extra fields.
	 * @return array{data:array, keys:string[]} Data and the top-level keys that were replaced.
	 */
	public static function apply_hiding( array $data, WC_Order $order, array $meta_keys, $hide_customer, $hide_notes ) {
		$keys = array();
		$ph   = self::placeholders();

		// Configured extra fields: [ meta key, label as sent, flat key ].
		$extras = array();
		foreach ( $meta_keys as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
			if ( '' === $parts[0] ) {
				continue;
			}
			$extras[] = array(
				'key'   => $parts[0],
				'label' => isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : RKWC_Order_Mapper::humanize_meta_key( $parts[0] ),
				'flat'  => RKWC_Order_Mapper::camelize_meta_key( $parts[0] ),
			);
		}

		if ( $hide_customer ) {
			$full = trim( $ph['first_name'] . ' ' . $ph['last_name'] );

			// 1. The mapper's customer keys (kept empty when empty, so "hide
			//    if empty" template elements behave as they would for this order).
			foreach ( array( 'customerName' => $full, 'customerEmail' => $ph['email'], 'customerPhone' => $ph['phone'] ) as $key => $value ) {
				if ( isset( $data[ $key ] ) && '' !== (string) $data[ $key ] ) {
					$data[ $key ] = $value;
					$keys[]       = $key;
				}
			}
			foreach ( array( 'shippingAddress' => 'shipping', 'billingAddress' => 'billing' ) as $key => $type ) {
				if ( isset( $data[ $key ] ) && '' !== (string) $data[ $key ] ) {
					$data[ $key ] = self::placeholder_address( $order, $type );
					$keys[]       = $key;
				}
			}
			// Other customer* keys (from filters or extra fields), except the note.
			foreach ( $data as $key => $value ) {
				if ( is_string( $key ) && 0 === stripos( $key, 'customer' ) && 'customerNote' !== $key && ! in_array( $key, $keys, true ) && is_scalar( $value ) && '' !== (string) $value ) {
					$data[ $key ] = __( '(hidden)', 'receiptkit-for-woocommerce' );
					$keys[]       = $key;
				}
			}

			// 2. Extra fields that are WooCommerce customer/address fields.
			foreach ( $extras as $extra ) {
				$field = self::customer_meta_field( $extra['key'] );
				if ( null === $field ) {
					continue;
				}
				$value = isset( $ph[ $field ] ) ? $ph[ $field ] : __( '(hidden)', 'receiptkit-for-woocommerce' );
				if ( self::replace_extra( $data, $extra, $value ) ) {
					$keys[] = 'metaFields';
					if ( '' !== $extra['flat'] && isset( $data[ $extra['flat'] ] ) ) {
						$keys[] = $extra['flat'];
					}
				}
			}

			// 3. The customer's actual values anywhere else in the text.
			$swap = self::customer_values( $order, $ph );
			if ( ! empty( $swap ) ) {
				$data = self::swap_values( $data, $swap, $keys );
			}
		}

		if ( $hide_notes ) {
			if ( isset( $data['customerNote'] ) && '' !== (string) $data['customerNote'] ) {
				$data['customerNote'] = __( 'Customer note (hidden)', 'receiptkit-for-woocommerce' );
				$keys[]               = 'customerNote';
			}
			if ( isset( $data['refundReason'] ) && '' !== (string) $data['refundReason'] ) {
				$data['refundReason'] = __( 'Refund reason (hidden)', 'receiptkit-for-woocommerce' );
				$keys[]               = 'refundReason';
			}
			foreach ( $extras as $extra ) {
				// Customer fields already carry their customer placeholder.
				if ( $hide_customer && null !== self::customer_meta_field( $extra['key'] ) ) {
					continue;
				}
				if ( self::replace_extra( $data, $extra, __( '(hidden)', 'receiptkit-for-woocommerce' ) ) ) {
					$keys[] = 'metaFields';
					if ( '' !== $extra['flat'] && isset( $data[ $extra['flat'] ] ) && ! in_array( $extra['flat'], self::MAPPER_KEYS, true ) ) {
						$keys[] = $extra['flat'];
					}
				}
			}
		}

		return array(
			'data' => $data,
			'keys' => array_values( array_unique( $keys ) ),
		);
	}

	/**
	 * Replace one configured extra field's value: its metaFields row and its
	 * flat key (only when the flat key is the extra field's own, not a mapper
	 * key it could not overwrite).
	 *
	 * @param array  $data  Mapped data (by reference).
	 * @param array  $extra { key, label, flat }.
	 * @param string $value Replacement.
	 * @return bool Whether anything was replaced.
	 */
	private static function replace_extra( array &$data, array $extra, $value ) {
		$done = false;
		if ( ! empty( $data['metaFields'] ) && is_array( $data['metaFields'] ) ) {
			foreach ( $data['metaFields'] as $i => $row ) {
				if ( is_array( $row ) && isset( $row['label'] ) && $row['label'] === $extra['label'] && isset( $row['value'] ) && '' !== (string) $row['value'] ) {
					$data['metaFields'][ $i ]['value'] = $value;
					$done                              = true;
				}
			}
		}
		$flat = $extra['flat'];
		if ( '' !== $flat && ! in_array( $flat, self::MAPPER_KEYS, true ) && isset( $data[ $flat ] ) && is_scalar( $data[ $flat ] ) && '' !== (string) $data[ $flat ] ) {
			$data[ $flat ] = $value;
			$done          = true;
		}
		return $done;
	}

	/**
	 * Which placeholder a known WooCommerce customer/address meta key maps to
	 * ("_billing_phone" → "phone"), "hidden" for other customer keys (IP
	 * address, user agent), or null when the key is not a customer field.
	 * Deliberately a fixed list: other meta is left to "hide extra fields".
	 *
	 * @param string $key Meta key.
	 * @return string|null
	 */
	private static function customer_meta_field( $key ) {
		if ( preg_match( '/^_?(?:billing|shipping)_(first_name|last_name|company|address_1|address_2|city|postcode|email|phone)$/i', $key, $m ) ) {
			return strtolower( $m[1] );
		}
		if ( preg_match( '/^_?(?:billing|shipping)_(?:state|country|address_index)$/i', $key ) || preg_match( '/^_?customer_(?:ip_address|user_agent|user)$/i', $key ) ) {
			return 'hidden';
		}
		return null;
	}

	/**
	 * A placeholder address in the order's own country format (country and
	 * state kept so it lays out like the real one; everything else replaced).
	 *
	 * @param WC_Order $order The order.
	 * @param string   $type  "billing" or "shipping".
	 * @return string Plain text, one part per line (as the mapper sends it).
	 */
	private static function placeholder_address( WC_Order $order, $type ) {
		$ph     = self::placeholders();
		$get    = static function ( $field ) use ( $order, $type ) {
			$method = 'get_' . $type . '_' . $field;
			return is_callable( array( $order, $method ) ) ? (string) $order->$method() : '';
		};
		$fields = array(
			'first_name' => $ph['first_name'],
			'last_name'  => $ph['last_name'],
			'company'    => '' !== $get( 'company' ) ? $ph['company'] : '',
			'address_1'  => $ph['address_1'],
			'address_2'  => '' !== $get( 'address_2' ) ? $ph['address_2'] : '',
			'city'       => $ph['city'],
			'state'      => $get( 'state' ),
			'postcode'   => '' !== $get( 'postcode' ) ? $ph['postcode'] : '',
			'country'    => $get( 'country' ),
		);
		$html = ( function_exists( 'WC' ) && WC()->countries ) ? WC()->countries->get_formatted_address( $fields ) : implode( '<br/>', array_filter( $fields ) );
		$text = wp_strip_all_tags( str_replace( array( '<br/>', '<br>', '<br />' ), "\n", (string) $html ) );
		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * The customer's actual values → placeholder, longest first. Very short
	 * values and short numbers (a postcode that could be a quantity) are
	 * skipped so ordinary text is never mangled.
	 *
	 * @param WC_Order $order The order.
	 * @param array    $ph    placeholders().
	 * @return array<string, string>
	 */
	private static function customer_values( WC_Order $order, array $ph ) {
		$map = array();
		$add = static function ( $real, $placeholder ) use ( &$map ) {
			$real = trim( (string) $real );
			$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $real ) : strlen( $real );
			if ( $len < 3 || ( ctype_digit( $real ) && $len < 6 ) || isset( $map[ $real ] ) ) {
				return;
			}
			$map[ $real ] = $placeholder;
		};
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$get   = static function ( $field ) use ( $order, $type ) {
				$method = 'get_' . $type . '_' . $field;
				return is_callable( array( $order, $method ) ) ? (string) $order->$method() : '';
			};
			$first = $get( 'first_name' );
			$last  = $get( 'last_name' );
			$add( trim( $first . ' ' . $last ), trim( $ph['first_name'] . ' ' . $ph['last_name'] ) );
			$add( trim( $last . ' ' . $first ), trim( $ph['last_name'] . ' ' . $ph['first_name'] ) );
			$add( $first, $ph['first_name'] );
			$add( $last, $ph['last_name'] );
			foreach ( array( 'company', 'address_1', 'address_2', 'city', 'postcode', 'phone', 'email' ) as $field ) {
				$add( $get( $field ), $ph[ $field ] );
			}
		}
		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $map;
	}

	/**
	 * Swap the customer's values inside every string in the data (except the
	 * order and refund numbers), whole words only, case-insensitively.
	 *
	 * @param array $data Data.
	 * @param array $swap real → placeholder.
	 * @param array $keys Replaced top-level keys (by reference; appended to).
	 * @return array
	 */
	private static function swap_values( array $data, array $swap, array &$keys ) {
		$patterns = array();
		foreach ( $swap as $real => $placeholder ) {
			$patterns[ '/(?<![\p{L}\p{N}])' . preg_quote( $real, '/' ) . '(?![\p{L}\p{N}])/iu' ] = $placeholder;
		}
		$walk = static function ( $value ) use ( &$walk, $patterns ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $k => $v ) {
					$value[ $k ] = $walk( $v );
				}
				return $value;
			}
			if ( ! is_string( $value ) || '' === $value ) {
				return $value;
			}
			foreach ( $patterns as $pattern => $placeholder ) {
				$next = preg_replace( $pattern, str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $placeholder ), $value );
				if ( is_string( $next ) ) {
					$value = $next;
				}
			}
			return $value;
		};
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'orderNumber', 'refundNumber', 'storeName' ), true ) ) {
				continue;
			}
			$next = $walk( $value );
			if ( $next !== $value ) {
				$data[ $key ] = $next;
				$keys[]       = $key;
			}
		}
		return $data;
	}
}
