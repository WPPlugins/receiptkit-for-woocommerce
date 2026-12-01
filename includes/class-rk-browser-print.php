<?php
/**
 * Browser printing: render a designed receipt in the merchant's browser and
 * print it through the operating system's print dialog — no bridge needed.
 *
 * The hidden admin page (admin.php?page=receiptkit-print) maps the order with
 * the same mapper the rule engine uses, inlines the template JSON (from the
 * local cache) and the receipt data, and loads ReceiptKit's hosted renderer
 * script, which converts the template + data to SVG in the browser and hands
 * it to window.print(). Fonts are fetched by hash from ReceiptKit's public
 * font endpoint. No order data leaves the browser for a browser print.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Browser_Print {

	const PAGE_SLUG     = 'receiptkit-print';
	const NONCE_ACTION  = 'rkwc_browser_print';
	const LOG_NONCE     = 'rkwc_log_browser_print';
	const SCRIPT_HANDLE = 'rkwc-renderer';
	const LAST_TEMPLATE = 'rkwc_last_browser_template';
	const PREVIEW_NONCE = 'rkwc_preview_order';
	const PREVIEW_JS    = 'rkwc-receipt-preview';

	/** @var array */
	private $options;

	/** @var string Admin page hook suffix. */
	private $hook_suffix = '';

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
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_rkwc_log_browser_print', array( $this, 'ajax_log_print' ) );
		add_action( 'wp_ajax_rkwc_preview_order', array( $this, 'ajax_preview_order' ) );
	}

	/* ────────────────────────── Live previews ────────────────────────── */

	/**
	 * Register assets/js/receipt-preview.js (window.RKWCPreview) with its
	 * config: the shared in-browser preview used by the Templates tab and the
	 * order screen's Preview dialog. It fetches
	 * the template (local cache) and, for an order, the receipt data from this
	 * site's admin-ajax, then draws it with ReceiptKit's hosted renderer in the
	 * browser. Order data is never sent to ReceiptKit to draw a preview.
	 *
	 * @param array $extra Extra config keys (e.g. pickerNonce, injectRenderer).
	 * @return string The script handle.
	 */
	public function register_preview_script( array $extra = array() ) {
		wp_register_script( self::PREVIEW_JS, self::preview_script_url(), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- versioned in the URL.
		wp_localize_script( self::PREVIEW_JS, 'rkwcPreview', $this->preview_config( $extra ) );
		return self::PREVIEW_JS;
	}

	/**
	 * URL of assets/js/receipt-preview.js, versioned by its mtime.
	 *
	 * @return string
	 */
	public static function preview_script_url() {
		$js_path = RKWC_PLUGIN_DIR . 'assets/js/receipt-preview.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : RKWC_VERSION;
		return add_query_arg( 'ver', $js_ver, RKWC_PLUGIN_URL . 'assets/js/receipt-preview.js' );
	}

	/**
	 * Config for receipt-preview.js (window.rkwcPreview).
	 *
	 * @param array $extra Extra keys.
	 * @return array
	 */
	public function preview_config( array $extra = array() ) {
		return array_merge(
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'templateAction' => 'rkwc_get_template',
				'templateNonce'  => wp_create_nonce( 'rkwc_get_template' ),
				'orderAction'    => 'rkwc_preview_order',
				'orderNonce'     => wp_create_nonce( self::PREVIEW_NONCE ),
				'fontBaseUrl'    => untrailingslashit( $this->api_base() ),
				'scriptUrl'      => self::script_url( $this->api_base() ),
				'printBase'      => self::url( array() ),
				'sample'         => RKWC_Settings::sample_data(),
				'sampleRefund'   => RKWC_Settings::sample_refund_data(),
				'i18n'           => array(
					'unknown'     => __( 'Unknown error.', 'receiptkit-for-woocommerce' ),
					'scriptError' => sprintf(
						/* translators: %s: ReceiptKit host URL. */
						__( 'Could not load the ReceiptKit renderer from %s. Check the ReceiptKit URL in Settings → Advanced and your internet connection, then reload.', 'receiptkit-for-woocommerce' ),
						$this->api_base()
					),
				),
			),
			$extra
		);
	}

	/**
	 * AJAX: an order's receipt data for a live preview, mapped exactly as a
	 * print of it (the print page's mapper and extra order fields). Returned
	 * to the admin's own browser only; nothing is sent to ReceiptKit.
	 */
	public function ajax_preview_order() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::PREVIEW_NONCE );
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'receiptkit-for-woocommerce' ) ), 404 );
		}
		// A refund on this order (the box's "For:" choice): its own receipt data.
		$refund_id = isset( $_POST['refund_id'] ) ? absint( $_POST['refund_id'] ) : 0;
		if ( $refund_id ) {
			$refund = self::find_refund( $order, $refund_id );
			if ( ! $refund ) {
				wp_send_json_error( array( 'message' => __( 'Refund not found on this order.', 'receiptkit-for-woocommerce' ) ), 404 );
			}
			wp_send_json_success(
				array(
					'id'     => $order->get_id(),
					'number' => (string) $order->get_order_number(),
					'refund' => $refund_id,
					'data'   => RKWC_Order_Mapper::map_refund( $order, $refund ),
				)
			);
		}
		$meta_keys = ! empty( $this->options['meta_keys'] ) && is_array( $this->options['meta_keys'] ) ? $this->options['meta_keys'] : array();
		wp_send_json_success(
			array(
				'id'     => $order->get_id(),
				'number' => (string) $order->get_order_number(),
				'data'   => RKWC_Order_Mapper::map( $order, $meta_keys ),
			)
		);
	}

	/* ─────────────────────────────── URLs ────────────────────────────── */

	/**
	 * Nonce-protected URL to the print page.
	 *
	 * @param array $args { order, template, refund, autoprint, sample }.
	 * @return string Unescaped URL.
	 */
	public static function url( array $args = array() ) {
		$query = array( 'page' => self::PAGE_SLUG );
		if ( ! empty( $args['order'] ) ) {
			$query['order'] = (int) $args['order'];
		}
		if ( ! empty( $args['template'] ) ) {
			$query['template'] = sanitize_text_field( (string) $args['template'] );
		}
		if ( ! empty( $args['refund'] ) ) {
			$query['refund'] = (int) $args['refund'];
		}
		if ( ! empty( $args['autoprint'] ) ) {
			$query['autoprint'] = '1';
		}
		if ( ! empty( $args['sample'] ) ) {
			$query['sample'] = '1';
		}
		if ( ! empty( $args['printer'] ) ) {
			$query['printer'] = sanitize_text_field( (string) $args['printer'] );
		}
		// Not wp_nonce_url(): that HTML-escapes the result, and callers put this
		// through esc_url()/wp_localize_script() themselves.
		$query['_wpnonce'] = wp_create_nonce( self::NONCE_ACTION );
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * URL of the hosted renderer script for the configured ReceiptKit host.
	 *
	 * @param string $api_base Configured API base.
	 * @return string
	 */
	public static function script_url( $api_base ) {
		$base = untrailingslashit( $api_base ? $api_base : RKWC_DEFAULT_API_BASE );
		return $base . '/renderer/v' . RKWC_BROWSER_PRINT_VERSION . '/receiptkit-browser-print.js';
	}

	/* ──────────────────────────── Admin page ─────────────────────────── */

	/**
	 * Register the page without a menu entry. An empty parent slug is the
	 * documented way to hide a page while keeping it reachable by URL; removing
	 * a registered submenu instead makes WordPress recompute the page's parent
	 * and deny access ("Sorry, you are not allowed to access this page").
	 * Both legacy and HPOS order screens link to it.
	 */
	public function add_page() {
		$this->hook_suffix = add_submenu_page(
			'',
			__( 'Print receipt', 'receiptkit-for-woocommerce' ),
			__( 'Print receipt', 'receiptkit-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue the hosted renderer + our glue script on the print page only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		if ( '' === $this->hook_suffix || $hook !== $this->hook_suffix ) {
			return;
		}

		$css_path = RKWC_PLUGIN_DIR . 'assets/css/browser-print.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : RKWC_VERSION;
		wp_enqueue_style( 'rkwc-browser-print', RKWC_PLUGIN_URL . 'assets/css/browser-print.css', array(), $css_ver );

		// ReceiptKit's hosted renderer (service script, versioned path, loaded
		// over HTTPS from the configured ReceiptKit host — see readme "External services").
		wp_enqueue_script( self::SCRIPT_HANDLE, self::script_url( $this->api_base() ), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- path is versioned.

		$js_path = RKWC_PLUGIN_DIR . 'assets/js/browser-print.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-browser-print', RKWC_PLUGIN_URL . 'assets/js/browser-print.js', array( self::SCRIPT_HANDLE ), $js_ver, true );

		wp_localize_script( 'rkwc-browser-print', 'rkwcBrowserPrint', $this->page_data() );
	}

	/**
	 * Everything the print page's JS needs. Computed once per request and shared
	 * with render_page() so the PHP and JS see the same order/template resolution.
	 *
	 * @return array
	 */
	private function page_data() {
		static $data = null;
		if ( null !== $data ) {
			return $data;
		}

		$data = array(
			'ok'          => false,
			'error'       => '',
			'template'    => null,
			'data'        => null,
			'fontBaseUrl' => $this->api_base(),
			'scriptUrl'   => self::script_url( $this->api_base() ),
			'autoprint'   => false,
			'title'       => '',
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'logNonce'    => wp_create_nonce( self::LOG_NONCE ),
			'orderId'     => 0,
			'refundId'    => 0,
			'templateId'  => '',
			'templateName' => '',
			'printer'     => 'browser',
			'printers'    => array(),
			// True when the link that opened the page named a printer; the page
			// script then leaves it alone instead of applying this browser's memory.
			'printerExplicit' => false,
			'sample'      => false,
			'printAction' => 'rkwc_print_now',
			'printNonce'  => wp_create_nonce( 'rkwc_print_now' ),
			// Same nonce: RKWC_Order_UI::NONCE is 'rkwc_print_now'.
			'defaultsAction' => RKWC_Order_UI::AJAX_DEFAULTS,
			'i18n'        => array(
				/* translators: %s: printer name. */
				'destBridge'  => __( 'Sends the receipt to %s through your Receipt Bridge, with no print dialog. The cash drawer stays closed. To open it automatically, set Cash drawer on a print rule.', 'receiptkit-for-woocommerce' ),
				'destBrowser' => __( 'Opens this browser’s print dialog. Pick the printer there; any printer installed on this computer works.', 'receiptkit-for-woocommerce' ),
				'loading'     => __( 'Rendering receipt…', 'receiptkit-for-woocommerce' ),
				'ready'       => __( 'Ready to print.', 'receiptkit-for-woocommerce' ),
				'printing'    => __( 'Opening the print dialog…', 'receiptkit-for-woocommerce' ),
				'printed'     => __( 'Sent to the print dialog.', 'receiptkit-for-woocommerce' ),
				'sending'     => __( 'Sending to the printer…', 'receiptkit-for-woocommerce' ),
				'sendFailed'  => __( 'Print failed:', 'receiptkit-for-woocommerce' ),
				'network'     => __( 'Could not reach the site. Try again.', 'receiptkit-for-woocommerce' ),
				'renderError' => __( 'Could not render the receipt:', 'receiptkit-for-woocommerce' ),
				'preparing'   => __( 'Preparing fonts…', 'receiptkit-for-woocommerce' ),
				/* translators: %s: percentage downloaded, a number from 0 to 99. */
				'preparingPct' => __( 'Preparing fonts… %s%%', 'receiptkit-for-woocommerce' ),
				'fontFailed'  => __( 'Couldn’t download a font this receipt needs. Check your connection and try again.', 'receiptkit-for-woocommerce' ),
				'retry'       => __( 'Retry', 'receiptkit-for-woocommerce' ),
				'scriptError' => sprintf(
					/* translators: %s: ReceiptKit host URL. */
					__( 'Could not load the ReceiptKit renderer from %s. Check the ReceiptKit URL in Settings → Advanced and your internet connection, then reload.', 'receiptkit-for-woocommerce' ),
					$this->api_base()
				),
			),
		);

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			$data['error'] = __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' );
			return $data;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE_ACTION ) ) {
			$data['error'] = __( 'This link has expired. Go back to the order and open the receipt again.', 'receiptkit-for-woocommerce' );
			return $data;
		}
		if ( ! $this->has_key() ) {
			$data['error'] = __( 'Connect your ReceiptKit account (WooCommerce → ReceiptKit) before printing.', 'receiptkit-for-woocommerce' );
			return $data;
		}

		$order_id    = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$refund_id   = isset( $_GET['refund'] ) ? absint( $_GET['refund'] ) : 0;
		$sample      = ! empty( $_GET['sample'] );
		$template_id = isset( $_GET['template'] ) ? sanitize_text_field( wp_unslash( $_GET['template'] ) ) : '';
		$autoprint   = ! empty( $_GET['autoprint'] );

		// ── Receipt data ──
		$order = null;
		if ( $sample ) {
			$payload = $refund_id ? RKWC_Settings::sample_refund_data() : RKWC_Settings::sample_data();
			$title   = __( 'Sample receipt', 'receiptkit-for-woocommerce' );
		} else {
			$order = $order_id ? wc_get_order( $order_id ) : false;
			if ( ! $order instanceof WC_Order ) {
				$data['error'] = __( 'Order not found.', 'receiptkit-for-woocommerce' );
				return $data;
			}
			if ( $refund_id ) {
				$refund = self::find_refund( $order, $refund_id );
				if ( ! $refund ) {
					$data['error'] = __( 'Refund not found on this order.', 'receiptkit-for-woocommerce' );
					return $data;
				}
				$payload = RKWC_Order_Mapper::map_refund( $order, $refund );
				/* translators: 1: order number, 2: refund id. */
				$title = sprintf( __( 'Refund #%2$s for order #%1$s', 'receiptkit-for-woocommerce' ), $order->get_order_number(), $refund_id );
			} else {
				$meta_keys = ! empty( $this->options['meta_keys'] ) && is_array( $this->options['meta_keys'] ) ? $this->options['meta_keys'] : array();
				$payload   = RKWC_Order_Mapper::map( $order, $meta_keys );
				/* translators: %s: order number. */
				$title = sprintf( __( 'Order #%s', 'receiptkit-for-woocommerce' ), $order->get_order_number() );
			}
		}

		// ── Template ──
		if ( '' === $template_id ) {
			$template_id = $this->default_template_id( (bool) $refund_id );
		}
		if ( '' === $template_id ) {
			$data['error'] = __( 'No templates found on your ReceiptKit account yet. Create one in the ReceiptKit dashboard, then click Refresh on the settings screen.', 'receiptkit-for-woocommerce' );
			return $data;
		}

		$cache    = new RKWC_Template_Cache( $this->client() );
		$template = $cache->get( $template_id );
		if ( is_wp_error( $template ) ) {
			$data['error'] = sprintf(
				/* translators: %s: error message. */
				__( 'Could not load the template from ReceiptKit: %s', 'receiptkit-for-woocommerce' ),
				$template->get_error_message()
			);
			$data['templateId'] = $template_id;
			return $data;
		}

		$data['ok']           = true;
		$data['template']     = $template;
		$data['data']         = $payload;
		$data['autoprint']    = $autoprint;
		$data['title']        = $title;
		$data['orderId']      = $order ? $order->get_id() : 0;
		$data['refundId']     = $refund_id;
		$data['templateId']   = $template_id;
		$data['templateName'] = isset( $template['name'] ) ? (string) $template['name'] : '';

		// Printer: from the link that opened this page, else the store's last
		// choice, else "This computer". Only known printers are accepted.
		$printers  = $this->printers();
		$endpoints = wp_list_pluck( $printers, 'endpoint' );
		$printer   = isset( $_GET['printer'] ) ? sanitize_text_field( wp_unslash( $_GET['printer'] ) ) : '';
		$data['printerExplicit'] = '' !== $printer;
		if ( '' === $printer ) {
			$saved   = get_option( 'rkwc_manual_print_defaults', array() );
			$printer = is_array( $saved ) && ! empty( $saved['printer'] ) ? (string) $saved['printer'] : 'browser';
		}
		if ( 'browser' !== $printer && ! in_array( $printer, $endpoints, true ) ) {
			$printer = 'browser';
		}
		$data['printer']  = $printer;
		$data['printers'] = $printers;
		$data['sample']   = (bool) $sample;

		return $data;
	}

	/**
	 * Render the print page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}

		$d           = $this->page_data();
		$order_id    = (int) $d['orderId'];
		$refund_id   = (int) $d['refundId'];
		$sample      = ! empty( $_GET['sample'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in page_data(); read-only here.
		$order_url   = $order_id ? $this->order_edit_url( $order_id ) : admin_url( 'admin.php?page=' . RKWC_Settings::PAGE_SLUG );
		$templates   = $this->templates();
		$current_tid = (string) $d['templateId'];
		?>
		<div class="wrap rkwc-print-wrap">
			<div class="rkwc-print-head">
				<div>
					<h1 class="rkwc-print-title">
						<?php echo esc_html( '' !== $d['title'] ? $d['title'] : __( 'Print receipt', 'receiptkit-for-woocommerce' ) ); ?>
					</h1>
					<p class="rkwc-print-sub">
						<a href="<?php echo esc_url( $order_url ); ?>">
							<?php echo $order_id ? esc_html__( '← Back to order', 'receiptkit-for-woocommerce' ) : esc_html__( '← Back to ReceiptKit settings', 'receiptkit-for-woocommerce' ); ?>
						</a>
					</p>
				</div>
				<?php if ( ! empty( $templates ) ) : ?>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="rkwc-print-tplform" id="rkwc-print-tplform">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
						<?php if ( $order_id ) : ?>
							<input type="hidden" name="order" value="<?php echo esc_attr( $order_id ); ?>" />
						<?php endif; ?>
						<?php if ( $refund_id ) : ?>
							<input type="hidden" name="refund" value="<?php echo esc_attr( $refund_id ); ?>" />
						<?php endif; ?>
						<?php if ( $sample ) : ?>
							<input type="hidden" name="sample" value="1" />
						<?php endif; ?>
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>" />
						<span class="rkwc-print-field">
							<label for="rkwc-print-template"><?php esc_html_e( 'Receipt', 'receiptkit-for-woocommerce' ); ?></label>
							<select name="template" id="rkwc-print-template" onchange="this.form.submit()">
								<?php foreach ( $templates as $t ) : ?>
									<option value="<?php echo esc_attr( $t['id'] ); ?>" <?php selected( $t['id'], $current_tid ); ?>><?php echo esc_html( $t['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</span>
						<noscript><button type="submit" class="button"><?php esc_html_e( 'Change', 'receiptkit-for-woocommerce' ); ?></button></noscript>
					</form>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end" />

			<?php if ( ! $d['ok'] ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $d['error'] ); ?></p></div>
			<?php else : ?>
				<?php
				// The destination sits right beside the Print button, so nobody has
				// to discover the dropdown by trial and error. The select still
				// belongs to the header form (form=) so switching receipts keeps it.
				?>
				<div class="rkwc-print-toolbar">
					<button type="button" class="button button-primary button-hero" id="rkwc-print-btn" disabled><span class="dashicons dashicons-printer" aria-hidden="true"></span> <?php esc_html_e( 'Print', 'receiptkit-for-woocommerce' ); ?></button>
					<span class="rkwc-print-field rkwc-print-dest-field">
						<label for="rkwc-print-printer"><?php esc_html_e( 'Send to', 'receiptkit-for-woocommerce' ); ?></label>
						<select name="printer" id="rkwc-print-printer" form="rkwc-print-tplform">
							<option value="browser" <?php selected( 'browser', $d['printer'] ); ?>><?php esc_html_e( 'This computer (print dialog)', 'receiptkit-for-woocommerce' ); ?></option>
							<?php foreach ( (array) $d['printers'] as $p ) : ?>
								<option value="<?php echo esc_attr( $p['endpoint'] ); ?>" <?php selected( $p['endpoint'], $d['printer'] ); ?>><?php echo esc_html( $p['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( empty( $d['printers'] ) ) : ?>
							<a class="rkwc-print-addbridge" href="<?php echo esc_url( admin_url( 'admin.php?page=' . RKWC_Settings::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Add a bridge printer for dialog-free printing', 'receiptkit-for-woocommerce' ); ?></a>
						<?php endif; ?>
					</span>
					<button type="button" class="button" id="rkwc-download-btn" disabled><?php esc_html_e( 'Download SVG', 'receiptkit-for-woocommerce' ); ?></button>
					<span class="rkwc-print-status" id="rkwc-print-status" role="status" aria-live="polite"><?php esc_html_e( 'Rendering receipt…', 'receiptkit-for-woocommerce' ); ?></span>
				</div>
				<p class="rkwc-print-dest" id="rkwc-print-dest"></p>
				<div class="rkwc-print-body">
					<div class="rkwc-print-preview" id="rkwc-print-preview" aria-label="<?php esc_attr_e( 'Receipt preview', 'receiptkit-for-woocommerce' ); ?>"></div>
					<div class="rkwc-print-tips" data-rkwc-tips="browser" <?php echo 'browser' === $d['printer'] ? '' : 'hidden'; ?>>
						<h2><?php esc_html_e( 'Printing tips', 'receiptkit-for-woocommerce' ); ?></h2>
						<ul>
							<li><?php esc_html_e( 'Choose your receipt printer as the destination. It must be installed with its manufacturer driver.', 'receiptkit-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Set paper size to your roll width (80 mm or 58 mm, "receipt" or "continuous"), margins to none, and turn off headers and footers.', 'receiptkit-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Cutting and the cash drawer are controlled by the printer driver’s settings, not by this page.', 'receiptkit-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Want receipts to print by themselves, with no dialog? Install the free Receipt Bridge and add a print rule.', 'receiptkit-for-woocommerce' ); ?></li>
						</ul>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Sample data with the template's own property defaults filled in for any
	 * top-level key the WooCommerce payload lacks. Sample prints only: a template
	 * built for other data (a POS receipt, a label) then previews and test-prints
	 * with its example values instead of literal {{placeholders}}. Keys already
	 * in $data always win. Mirrors withPropertyDefaults() in the browser bundle.
	 *
	 * @param array $data     Sample payload.
	 * @param mixed $template Template array with 'properties', or anything else (no-op).
	 * @return array
	 */
	public static function fill_from_defaults( array $data, $template ) {
		if ( ! is_array( $template ) || empty( $template['properties'] ) || ! is_array( $template['properties'] ) ) {
			return $data;
		}
		foreach ( $template['properties'] as $prop ) {
			if ( ! is_array( $prop ) || empty( $prop['key'] ) || ! array_key_exists( 'defaultValue', $prop ) ) {
				continue;
			}
			$key = (string) $prop['key'];
			if ( array_key_exists( $key, $data ) ) {
				continue;
			}
			$data[ $key ] = $prop['defaultValue'];
		}
		return $data;
	}

	/* ─────────────────────────────── AJAX ────────────────────────────── */

	/**
	 * AJAX: record a browser print (after the print dialog closed) on the order's
	 * log, remember the template, and notify ReceiptKit (non-blocking).
	 */
	public function ajax_log_print() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::LOG_NONCE );

		$order_id      = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$refund_id     = isset( $_POST['refund_id'] ) ? absint( $_POST['refund_id'] ) : 0;
		$template_id   = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		$template_name = isset( $_POST['template_name'] ) ? sanitize_text_field( wp_unslash( $_POST['template_name'] ) ) : '';
		$ok            = ! empty( $_POST['ok'] ) && '0' !== $_POST['ok'];
		$error         = isset( $_POST['error'] ) ? sanitize_text_field( wp_unslash( $_POST['error'] ) ) : '';

		if ( '' !== $template_id ) {
			update_option( self::LAST_TEMPLATE, $template_id, false );
		}

		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				RKWC_Print_Log::append(
					$order,
					array(
						'mode'          => 'browser',
						'template_id'   => $template_id,
						'template_name' => $template_name,
						'ok'            => $ok,
						'error'         => $error,
						'refund_id'     => $refund_id,
					)
				);
			}
		}

		if ( $ok ) {
			RKWC_Print_Health::count_browser_print();
			$this->client()->send_event(
				array(
					'type'       => 'browser_print',
					'templateId' => $template_id,
					'source'     => 'woocommerce',
					'meta'       => array(
						'orderId'  => $order_id,
						'refundId' => $refund_id,
					),
				)
			);
		}

		wp_send_json_success();
	}

	/* ───────────────────────────── Helpers ───────────────────────────── */

	/**
	 * The template to use when none is specified: last used, else the first
	 * enabled rule's template (refund rules for refunds), else the first on the org.
	 *
	 * @param bool $for_refund Whether a refund receipt is being printed.
	 * @return string Template id or ''.
	 */
	public function default_template_id( $for_refund = false ) {
		$known = wp_list_pluck( $this->templates(), 'id' );

		$last = (string) get_option( self::LAST_TEMPLATE, '' );
		if ( '' !== $last && ( empty( $known ) || in_array( $last, $known, true ) ) ) {
			return $last;
		}

		$rules = isset( $this->options['rules'] ) && is_array( $this->options['rules'] ) ? $this->options['rules'] : array();
		foreach ( array( true, false ) as $match_event ) {
			foreach ( $rules as $rule ) {
				if ( empty( $rule['enabled'] ) || empty( $rule['template_id'] ) ) {
					continue;
				}
				if ( $match_event && ( ( 'refunded' === $rule['event'] ) !== $for_refund ) ) {
					continue;
				}
				if ( empty( $known ) || in_array( $rule['template_id'], $known, true ) ) {
					return (string) $rule['template_id'];
				}
			}
		}

		return ! empty( $known ) ? (string) $known[0] : '';
	}

	/**
	 * Templates on the org: [ { id, name } ], from the briefly cached config.
	 *
	 * @return array
	 */
	public function templates() {
		if ( ! $this->has_key() ) {
			return array();
		}
		$config = RKWC_Api_Client::get_config_cached( $this->api_base(), $this->options['api_key'] );
		if ( ! is_array( $config ) || empty( $config['templates'] ) || ! is_array( $config['templates'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $config['templates'] as $t ) {
			if ( empty( $t['id'] ) ) {
				continue;
			}
			$out[] = array(
				'id'   => (string) $t['id'],
				'name' => ! empty( $t['name'] ) ? (string) $t['name'] : (string) $t['id'],
			);
		}
		return $out;
	}

	/** @var array|null Memoized printers list. */
	private $printers_cache = null;

	/**
	 * Printers on the org, from the briefly cached config, labelled for humans:
	 * "Kitchen (Star mC-Print3) · McGregor Pi" — name, model when it adds
	 * information, and the bridge so identical models stay tellable apart.
	 *
	 * @return array [ { endpoint, label, bridgeId } ]
	 */
	public function printers() {
		if ( null !== $this->printers_cache ) {
			return $this->printers_cache;
		}
		$this->printers_cache = array();
		if ( ! $this->has_key() ) {
			return $this->printers_cache;
		}
		$config = RKWC_Api_Client::get_config_cached( $this->api_base(), $this->options['api_key'] );
		if ( is_array( $config ) && ! empty( $config['printers'] ) && is_array( $config['printers'] ) ) {
			foreach ( $config['printers'] as $p ) {
				if ( empty( $p['printerEndpoint'] ) ) {
					continue;
				}
				$name   = ! empty( $p['name'] ) ? (string) $p['name'] : '';
				$model  = ! empty( $p['model'] ) ? (string) $p['model'] : '';
				$bridge = ! empty( $p['bridgeName'] ) ? (string) $p['bridgeName'] : '';
				$label  = '' !== $name ? $name : ( '' !== $model ? $model : __( 'Unnamed printer', 'receiptkit-for-woocommerce' ) );
				if ( '' !== $name && '' !== $model && $name !== $model ) {
					$label .= ' (' . $model . ')';
				}
				if ( '' !== $bridge ) {
					$label .= ' · ' . $bridge;
				}
				$this->printers_cache[] = array(
					'endpoint' => (string) $p['printerEndpoint'],
					'label'    => $label,
					'bridgeId' => ! empty( $p['bridgeId'] ) ? (string) $p['bridgeId'] : '',
				);
			}
		}
		return $this->printers_cache;
	}

	/**
	 * Label for a printer endpoint, or "This computer" for the browser.
	 *
	 * @param string $endpoint Printer endpoint or 'browser'.
	 * @return string
	 */
	public function printer_label( $endpoint ) {
		if ( 'browser' === $endpoint ) {
			return __( 'This computer', 'receiptkit-for-woocommerce' );
		}
		foreach ( $this->printers() as $p ) {
			if ( $p['endpoint'] === $endpoint ) {
				return $p['label'];
			}
		}
		return (string) $endpoint;
	}

	/**
	 * Find a refund on an order by id.
	 *
	 * @param WC_Order $order     Order.
	 * @param int      $refund_id Refund id.
	 * @return WC_Order_Refund|null
	 */
	public static function find_refund( WC_Order $order, $refund_id ) {
		foreach ( $order->get_refunds() as $refund ) {
			if ( (int) $refund->get_id() === (int) $refund_id ) {
				return $refund;
			}
		}
		return null;
	}

	/**
	 * Edit URL for an order (HPOS + legacy).
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private function order_edit_url( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			return $order->get_edit_order_url();
		}
		return admin_url( 'edit.php?post_type=shop_order' );
	}

	/**
	 * @return string Configured API base.
	 */
	private function api_base() {
		return ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
	}

	/**
	 * @return RKWC_Api_Client
	 */
	private function client() {
		return new RKWC_Api_Client( $this->api_base(), ! empty( $this->options['api_key'] ) ? $this->options['api_key'] : '' );
	}

	/**
	 * @return bool
	 */
	private function has_key() {
		return ! empty( $this->options['api_key'] ) && 0 === strpos( $this->options['api_key'], 'rk_' );
	}
}
