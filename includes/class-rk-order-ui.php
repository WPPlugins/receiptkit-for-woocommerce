<?php
/**
 * Manual printing on the order screens.
 *
 * A merchant printing by hand decides two things — which receipt and which
 * printer — so that is the whole UI:
 *
 *   Receipt  [ Customer Receipt        ▾ ]
 *   Printer  [ This computer / Kitchen ▾ ]     [ Print ]
 *
 * "This computer" opens the browser print page (OS print dialog, any printer
 * installed here). A named printer sends the order through the Receipt Bridge
 * in place — no page reload, result shown under the button. The last choice is
 * remembered as the store's default so the orders-list button is one click.
 *
 * Surfaces:
 *  - "ReceiptKit" meta box on the order edit screen (legacy + HPOS), with the
 *    order's print history.
 *  - "Receipt" column in the orders list: a Print button (default receipt +
 *    printer) and a caret that opens the same chooser for the exception case.
 *
 * Automatic printing (rules) is unchanged, and the per-rule entries in the
 * Order actions menu remain as they were.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Order_UI {

	const COLUMN_KEY      = 'rkwc_print';
	const AJAX_PRINT      = 'rkwc_print_now';
	const AJAX_DEFAULTS   = 'rkwc_print_defaults';
	const AJAX_STATUS     = 'rkwc_print_status';
	const NONCE           = 'rkwc_print_now';
	const DEFAULTS_OPTION = 'rkwc_manual_print_defaults';
	const BROWSER_PRINTER = 'browser';

	/** @var array */
	private $options;

	/** @var RKWC_Browser_Print */
	private $browser_print;

	/**
	 * @param array              $options       Plugin options.
	 * @param RKWC_Browser_Print $browser_print Browser print module (URL + template helpers).
	 */
	public function __construct( array $options, RKWC_Browser_Print $browser_print ) {
		$this->options       = $options;
		$this->browser_print = $browser_print;
	}

	/**
	 * Wire up hooks. Everything is admin-only and no-ops without a key.
	 */
	public function register() {
		if ( ! is_admin() || ! $this->has_key() ) {
			return;
		}
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_PRINT, array( $this, 'ajax_print_now' ) );
		add_action( 'wp_ajax_' . self::AJAX_DEFAULTS, array( $this, 'ajax_save_defaults' ) );
		add_action( 'wp_ajax_' . self::AJAX_STATUS, array( $this, 'ajax_print_status' ) );

		// Orders list column — legacy posts table and the HPOS table.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 10, 2 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_column_hpos' ), 10, 2 );
	}

	/* ───────────────────────────── Data helpers ──────────────────────────── */

	/**
	 * Printers on the org, from the briefly cached config: [ { endpoint, label, bridgeId } ].
	 *
	 * @return array
	 */
	private function printers() {
		return $this->browser_print->printers();
	}

	/**
	 * Printer label for an endpoint (for status text + the log).
	 *
	 * @param string $endpoint Printer endpoint.
	 * @return string
	 */
	private function printer_label( $endpoint ) {
		return $this->browser_print->printer_label( $endpoint );
	}

	/**
	 * The store's manual-printing default: last used, else the first enabled
	 * rule's template + printer, else the first template on "This computer".
	 *
	 * @return array { template_id, printer }
	 */
	private function defaults() {
		$templates    = $this->browser_print->templates();
		$template_ids = wp_list_pluck( $templates, 'id' );
		$printer_ids  = wp_list_pluck( $this->printers(), 'endpoint' );

		$saved = get_option( self::DEFAULTS_OPTION, array() );
		$tid   = is_array( $saved ) && ! empty( $saved['template_id'] ) ? (string) $saved['template_id'] : '';
		$prn   = is_array( $saved ) && ! empty( $saved['printer'] ) ? (string) $saved['printer'] : '';

		if ( '' === $tid || ( ! empty( $template_ids ) && ! in_array( $tid, $template_ids, true ) ) ) {
			$tid = '';
			$rules = isset( $this->options['rules'] ) && is_array( $this->options['rules'] ) ? $this->options['rules'] : array();
			foreach ( $rules as $rule ) {
				if ( ! empty( $rule['enabled'] ) && ! empty( $rule['template_id'] ) && ( empty( $template_ids ) || in_array( $rule['template_id'], $template_ids, true ) ) ) {
					$tid = (string) $rule['template_id'];
					if ( '' === $prn && ! empty( $rule['printer_endpoint'] ) ) {
						$prn = (string) $rule['printer_endpoint'];
					}
					break;
				}
			}
			if ( '' === $tid ) {
				$tid = $this->browser_print->default_template_id( false );
			}
		}
		if ( '' === $prn || ( self::BROWSER_PRINTER !== $prn && ! in_array( $prn, $printer_ids, true ) ) ) {
			$prn = self::BROWSER_PRINTER;
		}
		return array(
			'template_id' => $tid,
			'printer'     => $prn,
		);
	}

	/**
	 * Persist the last-used receipt + printer.
	 *
	 * @param string $template_id Template id.
	 * @param string $printer     Printer endpoint or 'browser'.
	 */
	private function save_defaults( $template_id, $printer ) {
		update_option(
			self::DEFAULTS_OPTION,
			array(
				'template_id' => sanitize_text_field( (string) $template_id ),
				'printer'     => sanitize_text_field( (string) $printer ),
			),
			false
		);
	}

	/* ─────────────────────────────── Chooser ─────────────────────────────── */

	/**
	 * The receipt + printer chooser with its Print button.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $context 'box' or 'row'.
	 */
	private function render_chooser( WC_Order $order, $context ) {
		$templates = $this->browser_print->templates();
		$printers  = $this->printers();
		$defaults  = $this->defaults();
		$refunds   = 'box' === $context ? $order->get_refunds() : array();
		$uid       = 'rkwc-' . $context . '-' . $order->get_id();
		// Browser print URL without template/refund/printer — JS appends the selection.
		$browser_url = RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'autoprint' => 1 ) );
		$preview_url = RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'template' => $defaults['template_id'], 'printer' => $defaults['printer'] ) );

		if ( empty( $templates ) ) {
			echo '<p class="description">' . esc_html__( 'No templates found on your ReceiptKit account. Create one in the ReceiptKit dashboard, then click Refresh on the settings screen.', 'receiptkit-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<div class="rkwc-chooser rkwc-chooser--<?php echo esc_attr( $context ); ?>" data-rkwc-chooser data-order="<?php echo (int) $order->get_id(); ?>" data-browser-url="<?php echo esc_url( $browser_url ); ?>" data-preview-url="<?php echo esc_url( $preview_url ); ?>">
			<div class="rkwc-chooser__row">
				<label for="<?php echo esc_attr( $uid ); ?>-t"><?php esc_html_e( 'Receipt', 'receiptkit-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $uid ); ?>-t" data-rkwc-template>
					<?php foreach ( $templates as $t ) : ?>
						<option value="<?php echo esc_attr( $t['id'] ); ?>" <?php selected( $t['id'], $defaults['template_id'] ); ?>><?php echo esc_html( $t['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php if ( ! empty( $refunds ) ) : ?>
				<div class="rkwc-chooser__row">
					<label for="<?php echo esc_attr( $uid ); ?>-r"><?php esc_html_e( 'For', 'receiptkit-for-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $uid ); ?>-r" data-rkwc-refund>
						<option value="0"><?php esc_html_e( 'The order', 'receiptkit-for-woocommerce' ); ?></option>
						<?php foreach ( $refunds as $refund ) : ?>
							<option value="<?php echo esc_attr( $refund->get_id() ); ?>">
								<?php
								printf(
									/* translators: 1: refund id, 2: formatted amount. */
									esc_html__( 'Refund #%1$s (%2$s)', 'receiptkit-for-woocommerce' ),
									esc_html( $refund->get_id() ),
									esc_html( wp_strip_all_tags( wc_price( $refund->get_amount(), array( 'currency' => $order->get_currency() ) ) ) )
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>
			<div class="rkwc-chooser__row">
				<label for="<?php echo esc_attr( $uid ); ?>-p"><?php esc_html_e( 'Printer', 'receiptkit-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $uid ); ?>-p" data-rkwc-printer>
					<option value="<?php echo esc_attr( self::BROWSER_PRINTER ); ?>" <?php selected( self::BROWSER_PRINTER, $defaults['printer'] ); ?>><?php esc_html_e( 'This computer (print dialog)', 'receiptkit-for-woocommerce' ); ?></option>
					<?php foreach ( $printers as $p ) : ?>
						<option value="<?php echo esc_attr( $p['endpoint'] ); ?>" data-bridge="<?php echo esc_attr( $p['bridgeId'] ); ?>" <?php selected( $p['endpoint'], $defaults['printer'] ); ?>><?php echo esc_html( $p['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="rkwc-chooser__actions">
				<button type="button" class="button button-primary" data-rkwc-print>
					<span class="dashicons dashicons-printer" aria-hidden="true"></span> <?php esc_html_e( 'Print', 'receiptkit-for-woocommerce' ); ?>
				</button>
				<?php if ( 'box' === $context ) : ?>
					<?php // Order screen: a quick live preview in a dialog (order-preview.js, loaded on first click). ?>
					<button type="button" class="button" data-rkwc-quickpreview aria-haspopup="dialog"><?php esc_html_e( 'Preview', 'receiptkit-for-woocommerce' ); ?></button>
				<?php else : ?>
					<a class="button" href="<?php echo esc_url( $preview_url ); ?>" target="_blank" rel="noopener" data-rkwc-preview><?php esc_html_e( 'Preview', 'receiptkit-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</div>
			<p class="rkwc-chooser__status" role="status" aria-live="polite"></p>
			<p class="rkwc-chooser__hint description" data-rkwc-hint-browser><?php esc_html_e( '“This computer” opens your browser’s print dialog — any printer installed here, no bridge needed. Named printers print through your Receipt Bridge with no dialog.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php
			if ( 'box' === $context && $this->has_key() ) {
				// Same briefly cached config the template and printer lists just used.
				$config = RKWC_Api_Client::get_config_cached( $this->api_base(), $this->options['api_key'] );
				RKWC_Print_Health::record_from_config( $config );
				if ( RKWC_Print_Health::show_order_nudge( $printers, $config ) ) {
					RKWC_Print_Health::render_order_nudge();
				}
			}
			?>
		</div>
		<?php
	}

	/* ─────────────────────────────── Meta box ────────────────────────────── */

	/**
	 * Register the meta box on both order edit screens, at the top of the sidebar.
	 */
	public function add_meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box(
				'rkwc-receipt',
				__( 'ReceiptKit', 'receiptkit-for-woocommerce' ),
				array( $this, 'render_meta_box' ),
				$screen,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the meta box: the chooser + the order's print history.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (legacy) or order (HPOS).
	 */
	public function render_meta_box( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( is_object( $post_or_order ) && isset( $post_or_order->ID ) ? $post_or_order->ID : 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		?>
		<div class="rkwc-mb">
			<?php $this->render_chooser( $order, 'box' ); ?>

			<h4 class="rkwc-mb-logtitle"><?php esc_html_e( 'Print history', 'receiptkit-for-woocommerce' ); ?></h4>
			<div class="rkwc-mb-logwrap" data-rkwc-log data-order="<?php echo (int) $order->get_id(); ?>" data-pending="<?php echo RKWC_Print_Delivery::has_pending( $order ) ? '1' : '0'; ?>">
				<?php $this->render_log( $order ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The order's print history. Bridge prints from 1.10 show printed (✓),
	 * waiting (⏳) or not printed (✕, with the reason and a Reprint button);
	 * older entries keep their sent ✓ / failed ✕.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_log( WC_Order $order ) {
		$log = RKWC_Print_Log::recent( $order, 10 );
		if ( empty( $log ) ) {
			echo '<p class="description">' . esc_html__( 'No prints yet.', 'receiptkit-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<ul class="rkwc-mb-log">
			<?php foreach ( $log as $entry ) : ?>
				<?php
				$ok      = ! empty( $entry['ok'] );
				$state   = isset( $entry['state'] ) ? (string) $entry['state'] : '';
				$waiting = in_array( $state, array( 'sent', 'retrying' ), true );
				$user    = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : false;
				$who     = $user ? $user->display_name : '';
				$browser = isset( $entry['mode'] ) && 'browser' === $entry['mode'];
				$mode    = $browser ? __( 'This computer', 'receiptkit-for-woocommerce' ) : '';
				if ( '' === $mode ) {
					$mode = ! empty( $entry['printer_endpoint'] ) ? $this->printer_label( $entry['printer_endpoint'] ) : __( 'Bridge', 'receiptkit-for-woocommerce' );
				}
				$when  = ! empty( $entry['ts'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['ts'] ) : '';
				$tname = ! empty( $entry['template_name'] ) ? $entry['template_name'] : ( ! empty( $entry['template_id'] ) ? $entry['template_id'] : '' );

				if ( $waiting ) {
					$class = 'is-waiting';
					$icon  = '⏳';
					$label = 'retrying' === $state
						? __( 'printer unreachable, the bridge is retrying', 'receiptkit-for-woocommerce' )
						: __( 'sent, waiting for the printer', 'receiptkit-for-woocommerce' );
				} elseif ( $ok ) {
					$class = 'is-ok';
					$icon  = '✓';
					$label = 'printed' === $state ? __( 'printed', 'receiptkit-for-woocommerce' ) : '';
				} else {
					$class = 'is-failed';
					$icon  = '✕';
					$label = '' !== $state ? __( 'not printed', 'receiptkit-for-woocommerce' ) : __( 'failed', 'receiptkit-for-woocommerce' );
				}
				$can_reprint = ! $ok && ! $waiting && ! $browser && ! empty( $entry['template_id'] ) && ! empty( $entry['printer_endpoint'] );
				?>
				<li class="<?php echo esc_attr( $class ); ?>">
					<span class="rkwc-mb-log__status" aria-hidden="true"><?php echo esc_html( $icon ); ?></span>
					<span class="rkwc-mb-log__body">
						<strong><?php echo esc_html( $tname ); ?></strong>
						<span class="rkwc-mb-log__meta">
							<?php echo esc_html( $mode ); ?>
							<?php if ( ! empty( $entry['rule_name'] ) ) : ?>
								· <?php echo esc_html( sprintf( /* translators: %s: rule name. */ __( 'rule “%s”', 'receiptkit-for-woocommerce' ), $entry['rule_name'] ) ); ?>
							<?php endif; ?>
							<?php if ( ! empty( $entry['refund_id'] ) ) : ?>
								· <?php echo esc_html( sprintf( /* translators: %d: refund id. */ __( 'refund #%d', 'receiptkit-for-woocommerce' ), (int) $entry['refund_id'] ) ); ?>
							<?php endif; ?>
							<?php if ( '' !== $who ) : ?>
								· <?php echo esc_html( $who ); ?>
							<?php endif; ?>
						</span>
						<span class="rkwc-mb-log__time"><?php echo esc_html( $when ); ?><?php echo '' !== $label ? ' · ' . esc_html( $label ) : ''; ?></span>
						<?php if ( ! $ok && ! empty( $entry['error'] ) ) : ?>
							<span class="rkwc-mb-log__error"><?php echo esc_html( $entry['error'] ); ?></span>
						<?php endif; ?>
						<?php if ( $can_reprint ) : ?>
							<button type="button" class="button button-small rkwc-mb-log__reprint" data-rkwc-reprint data-template="<?php echo esc_attr( $entry['template_id'] ); ?>" data-printer="<?php echo esc_attr( $entry['printer_endpoint'] ); ?>" data-refund="<?php echo esc_attr( ! empty( $entry['refund_id'] ) ? (int) $entry['refund_id'] : 0 ); ?>"><?php esc_html_e( 'Reprint', 'receiptkit-for-woocommerce' ); ?></button>
						<?php endif; ?>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The print history as HTML, for AJAX responses.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function log_html( WC_Order $order ) {
		ob_start();
		$this->render_log( $order );
		return (string) ob_get_clean();
	}

	/* ─────────────────────────── Orders list column ──────────────────────── */

	/**
	 * Insert the "Receipt" column right after the order column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$out   = array();
		$added = false;
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_number' === $key ) {
				$out[ self::COLUMN_KEY ] = __( 'Receipt', 'receiptkit-for-woocommerce' );
				$added                   = true;
			}
		}
		if ( ! $added ) {
			$out[ self::COLUMN_KEY ] = __( 'Receipt', 'receiptkit-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Legacy (posts) orders table cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post id.
	 */
	public function render_column_legacy( $column, $post_id ) {
		if ( self::COLUMN_KEY !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order instanceof WC_Order ) {
			$this->render_row( $order );
		}
	}

	/**
	 * HPOS orders table cell.
	 *
	 * @param string   $column Column key.
	 * @param WC_Order $order  Order.
	 */
	public function render_column_hpos( $column, $order ) {
		if ( self::COLUMN_KEY !== $column || ! $order instanceof WC_Order ) {
			return;
		}
		$this->render_row( $order );
	}

	/**
	 * Row control: a Print button that uses the store default in one click, and
	 * a caret that opens the chooser for the exception case.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_row( WC_Order $order ) {
		$defaults = $this->defaults();
		$tname    = '';
		foreach ( $this->browser_print->templates() as $t ) {
			if ( $t['id'] === $defaults['template_id'] ) {
				$tname = $t['name'];
				break;
			}
		}
		$title = sprintf(
			/* translators: 1: receipt (template) name, 2: printer name. */
			__( 'Print %1$s to %2$s', 'receiptkit-for-woocommerce' ),
			'' !== $tname ? $tname : __( 'receipt', 'receiptkit-for-woocommerce' ),
			$this->printer_label( $defaults['printer'] )
		);
		$browser_url = RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'autoprint' => 1 ) );
		?>
		<div class="rkwc-row" data-rkwc-row data-order="<?php echo (int) $order->get_id(); ?>" data-template="<?php echo esc_attr( $defaults['template_id'] ); ?>" data-printer="<?php echo esc_attr( $defaults['printer'] ); ?>" data-browser-url="<?php echo esc_url( $browser_url ); ?>">
			<span class="rkwc-row__group">
				<button type="button" class="button rkwc-row__print" title="<?php echo esc_attr( $title ); ?>" data-rkwc-row-print>
					<span class="dashicons dashicons-printer" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php echo esc_html( $title ); ?></span>
				</button>
				<button type="button" class="button rkwc-row__more" aria-haspopup="true" aria-expanded="false" title="<?php esc_attr_e( 'Choose receipt and printer', 'receiptkit-for-woocommerce' ); ?>" data-rkwc-row-toggle>
					<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php esc_html_e( 'Choose receipt and printer', 'receiptkit-for-woocommerce' ); ?></span>
				</button>
			</span>
			<button type="button" class="rkwc-row__status" role="status" aria-live="polite" hidden></button>
			<div class="rkwc-row__menu" hidden>
				<?php $this->render_chooser( $order, 'row' ); ?>
			</div>
		</div>
		<?php
	}

	/* ─────────────────────────────── AJAX ────────────────────────────────── */

	/**
	 * AJAX: print one order (or one of its refunds) with a template to a bridge
	 * printer, right now. Records the order note, the print log, and the default.
	 */
	public function ajax_print_now() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );

		$order_id    = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$refund_id   = isset( $_POST['refund_id'] ) ? absint( $_POST['refund_id'] ) : 0;
		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		$printer     = isset( $_POST['printer'] ) ? sanitize_text_field( wp_unslash( $_POST['printer'] ) ) : '';
		// Sample: no order — the settings page's "Preview / Print" and the sample
		// print page send test data. No order note, no history, no default saved.
		$sample = ! $order_id && ! empty( $_POST['sample'] );

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $sample && ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'receiptkit-for-woocommerce' ) ), 404 );
		}
		if ( '' === $template_id || '' === $printer || self::BROWSER_PRINTER === $printer ) {
			wp_send_json_error( array( 'message' => __( 'Choose a receipt and a printer.', 'receiptkit-for-woocommerce' ) ), 400 );
		}

		$bridge_id = '';
		$known     = false;
		foreach ( $this->printers() as $p ) {
			if ( $p['endpoint'] === $printer ) {
				$bridge_id = $p['bridgeId'];
				$known     = true;
				break;
			}
		}
		if ( ! $known ) {
			wp_send_json_error( array( 'message' => __( 'That printer is no longer on your account. Click Refresh on the settings screen.', 'receiptkit-for-woocommerce' ) ), 400 );
		}

		$template_name = $template_id;
		foreach ( $this->browser_print->templates() as $t ) {
			if ( $t['id'] === $template_id ) {
				$template_name = $t['name'];
				break;
			}
		}

		$refund = null;
		if ( $refund_id && $order instanceof WC_Order ) {
			$refund = RKWC_Browser_Print::find_refund( $order, $refund_id );
			if ( ! $refund ) {
				wp_send_json_error( array( 'message' => __( 'Refund not found on this order.', 'receiptkit-for-woocommerce' ) ), 404 );
			}
		}

		$label  = $this->printer_label( $printer );
		$client = new RKWC_Api_Client( $this->api_base(), $this->options['api_key'] );

		if ( $sample ) {
			$data = $refund_id ? RKWC_Settings::sample_refund_data() : RKWC_Settings::sample_data();
			// Fill fields the WooCommerce sample lacks from the template's own
			// defaults, as the sample page's preview does. Never for real orders.
			$cache = new RKWC_Template_Cache( $client );
			$data  = RKWC_Browser_Print::fill_from_defaults( $data, $cache->get( $template_id ) );
			$result = $client->print_receipt( $printer, $template_id, $data, 'NONE', $bridge_id, array( 'kind' => 'test' ) );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
			wp_send_json_success(
				array(
					/* translators: %s: printer name. */
					'message' => sprintf( __( 'Sample sent to %s.', 'receiptkit-for-woocommerce' ), $label ),
				)
			);
		}

		$meta_keys = ! empty( $this->options['meta_keys'] ) && is_array( $this->options['meta_keys'] ) ? $this->options['meta_keys'] : array();
		$data      = $refund ? RKWC_Order_Mapper::map_refund( $order, $refund ) : RKWC_Order_Mapper::map( $order, $meta_keys );
		$result    = $client->print_receipt( $printer, $template_id, $data, 'NONE', $bridge_id, array( 'kind' => 'order_screen' ) );
		$failed    = is_wp_error( $result );
		$delivery  = $failed ? null : RKWC_Print_Delivery::from_result( $result );
		$offline   = $delivery && '' !== $delivery['warning'];

		if ( $failed ) {
			$order->add_order_note( sprintf(
				/* translators: 1: template name, 2: printer name, 3: error message. */
				__( 'ReceiptKit: “%1$s” to %2$s failed — %3$s', 'receiptkit-for-woocommerce' ),
				$template_name,
				$label,
				$result->get_error_message()
			) );
		} elseif ( $offline ) {
			$order->add_order_note( RKWC_Print_Delivery::failure_note( $template_name, $delivery['warning'] ) );
		} else {
			$order->add_order_note( sprintf(
				/* translators: 1: template name, 2: printer name. */
				__( 'ReceiptKit: “%1$s” sent to %2$s.', 'receiptkit-for-woocommerce' ),
				$template_name,
				$label
			) );
		}
		RKWC_Print_Log::append(
			$order,
			array_merge(
				array(
					'mode'             => 'bridge',
					'template_id'      => $template_id,
					'template_name'    => $template_name,
					'ok'               => ! $failed,
					'error'            => $failed ? $result->get_error_message() : '',
					'printer_endpoint' => $printer,
					'refund_id'        => $refund_id,
				),
				$delivery ? RKWC_Print_Delivery::log_fields( $delivery ) : array()
			)
		);
		$this->save_defaults( $template_id, $printer );

		if ( $failed ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		if ( $offline ) {
			wp_send_json_error(
				array(
					'message' => RKWC_Print_Delivery::reason_text( $delivery['warning'] ),
					'log'     => $this->log_html( $order ),
				)
			);
		}
		wp_send_json_success(
			array(
				/* translators: %s: printer name. */
				'message' => sprintf( __( 'Sent to %s.', 'receiptkit-for-woocommerce' ), $label ),
				'log'     => $this->log_html( $order ),
				'pending' => '' !== $delivery['job_token'],
			)
		);
	}

	/**
	 * AJAX: ask ReceiptKit how the order's waiting bridge prints ended, and
	 * return the updated print history. Runs when the order screen opens and
	 * a few times after a print, never in the background.
	 */
	public function ajax_print_status() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'receiptkit-for-woocommerce' ) ), 404 );
		}
		$changed = RKWC_Print_Delivery::refresh( $order, new RKWC_Api_Client( $this->api_base(), $this->options['api_key'] ) );
		wp_send_json_success(
			array(
				'changed' => $changed,
				'pending' => RKWC_Print_Delivery::has_pending( $order ),
				'log'     => $changed ? $this->log_html( $order ) : '',
			)
		);
	}

	/**
	 * AJAX: remember the receipt + printer chosen for a browser print (the
	 * browser path itself runs on the print page, no server call needed).
	 */
	public function ajax_save_defaults() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		$printer     = isset( $_POST['printer'] ) ? sanitize_text_field( wp_unslash( $_POST['printer'] ) ) : self::BROWSER_PRINTER;
		if ( '' !== $template_id ) {
			$this->save_defaults( $template_id, $printer );
		}
		wp_send_json_success();
	}

	/* ─────────────────────────────── Assets ──────────────────────────────── */

	/**
	 * Enqueue the order-screen stylesheet + script on order screens only.
	 */
	public function enqueue_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		$order_screens = array( 'shop_order', 'edit-shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$order_screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		if ( ! in_array( $screen->id, $order_screens, true ) ) {
			return;
		}

		$css_path = RKWC_PLUGIN_DIR . 'assets/css/order-ui.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : RKWC_VERSION;
		wp_enqueue_style( 'rkwc-order-ui', RKWC_PLUGIN_URL . 'assets/css/order-ui.css', array( 'dashicons' ), $css_ver );

		$js_path = RKWC_PLUGIN_DIR . 'assets/js/order-ui.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-order-ui', RKWC_PLUGIN_URL . 'assets/js/order-ui.js', array(), $js_ver, true );
		// The order screen's Preview dialog: its scripts load on the first click
		// (not with the page), so only their URLs and config ride along here.
		$quick_preview = array();
		// Edit screens only: legacy post.php (shop_order) or HPOS ?page=wc-orders&action=edit.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$hpos_edit = isset( $_GET['action'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['action'] ) );
		$is_edit   = 'shop_order' === $screen->id || ( 'edit-shop_order' !== $screen->id && $hpos_edit );
		if ( $is_edit && $this->has_key() ) {
			$templates = $this->browser_print->templates();
			// A refund preview starts on the enabled refund rule's template, if any.
			$known           = wp_list_pluck( $templates, 'id' );
			$refund_template = '';
			foreach ( ( isset( $this->options['rules'] ) && is_array( $this->options['rules'] ) ? $this->options['rules'] : array() ) as $rule ) {
				if ( ! empty( $rule['enabled'] ) && isset( $rule['event'] ) && 'refunded' === $rule['event'] && ! empty( $rule['template_id'] ) && in_array( (string) $rule['template_id'], $known, true ) ) {
					$refund_template = (string) $rule['template_id'];
					break;
				}
			}
			$op_path   = RKWC_PLUGIN_DIR . 'assets/js/order-preview.js';
			$op_ver    = file_exists( $op_path ) ? (string) filemtime( $op_path ) : RKWC_VERSION;
			$quick_preview = array(
				'scripts'         => array(
					RKWC_Browser_Print::preview_script_url(),
					add_query_arg( 'ver', $op_ver, RKWC_PLUGIN_URL . 'assets/js/order-preview.js' ),
				),
				'config'          => $this->browser_print->preview_config( array( 'injectRenderer' => true ) ),
				'templates'       => $templates,
				'defaultTemplate' => RKWC_Settings::default_template_id( $this->options, $templates ),
				'defaultRefundTemplate' => $refund_template,
				'i18n'            => array(
					/* translators: %s: order number. */
					'title'       => __( 'Receipt preview: order #%s', 'receiptkit-for-woocommerce' ),
					/* translators: 1: order number, 2: refund id. */
					'titleRefund' => __( 'Refund #%2$s for order #%1$s', 'receiptkit-for-woocommerce' ),
					'template'    => __( 'Template', 'receiptkit-for-woocommerce' ),
					'print'       => __( 'Print…', 'receiptkit-for-woocommerce' ),
					'close'       => __( 'Close', 'receiptkit-for-woocommerce' ),
					'rendering'   => __( 'Rendering…', 'receiptkit-for-woocommerce' ),
					'renderError' => __( 'The preview could not be drawn. You can still open the print page.', 'receiptkit-for-woocommerce' ),
					'privacy'     => __( 'Previews are drawn in your browser; the order isn’t sent to ReceiptKit.', 'receiptkit-for-woocommerce' ),
					/* translators: 1: template name, 2: order number. */
					'alt'         => __( '%1$s with order #%2$s', 'receiptkit-for-woocommerce' ),
				),
			);
		}

		wp_localize_script(
			'rkwc-order-ui',
			'rkwcOrderUi',
			array(
				'quickPreview'   => $quick_preview,
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'printAction'    => self::AJAX_PRINT,
				'defaultsAction' => self::AJAX_DEFAULTS,
				'statusAction'   => self::AJAX_STATUS,
				'nonce'          => wp_create_nonce( self::NONCE ),
				'browserPrinter' => self::BROWSER_PRINTER,
				'i18n'           => array(
					'sending' => __( 'Sending…', 'receiptkit-for-woocommerce' ),
					'opened'  => __( 'Opened in a new tab.', 'receiptkit-for-woocommerce' ),
					'failed'  => __( 'Print failed:', 'receiptkit-for-woocommerce' ),
					'network' => __( 'Could not reach the site. Try again.', 'receiptkit-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * @return string
	 */
	private function api_base() {
		return ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
	}

	/**
	 * @return bool
	 */
	private function has_key() {
		return ! empty( $this->options['api_key'] ) && 0 === strpos( $this->options['api_key'], 'rk_' );
	}
}
