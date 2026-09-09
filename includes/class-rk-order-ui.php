<?php
/**
 * Order-screen UI for browser printing and the print log.
 *
 *  - A "ReceiptKit" meta box on the order edit screen (legacy + HPOS): pick a
 *    template, preview or print the receipt in the browser, choose a refund,
 *    and see the order's print history.
 *  - A print icon in the orders list row actions.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Order_UI {

	const ACTION_KEY = 'rkwc_print';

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
		add_filter( 'woocommerce_admin_order_actions', array( $this, 'add_list_action' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/* ───────────────────────────── Meta box ──────────────────────────── */

	/**
	 * Register the meta box on both order edit screens.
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
				'default'
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (legacy) or order (HPOS).
	 */
	public function render_meta_box( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( is_object( $post_or_order ) && isset( $post_or_order->ID ) ? $post_or_order->ID : 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$templates   = $this->browser_print->templates();
		$default_tid = $this->browser_print->default_template_id( false );
		$refunds     = $order->get_refunds();
		$log         = RKWC_Print_Log::recent( $order, 10 );

		$preview_url = RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'template' => $default_tid ) );
		$print_url   = RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'template' => $default_tid, 'autoprint' => 1 ) );
		?>
		<div class="rkwc-mb" data-rkwc-preview="<?php echo esc_url( $preview_url ); ?>" data-rkwc-print="<?php echo esc_url( $print_url ); ?>">
			<?php if ( empty( $templates ) ) : ?>
				<p class="description"><?php esc_html_e( 'No templates found on your ReceiptKit account. Create one in the ReceiptKit dashboard, then click Refresh on the settings screen.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p>
					<label for="rkwc-mb-template" class="screen-reader-text"><?php esc_html_e( 'Template', 'receiptkit-for-woocommerce' ); ?></label>
					<select id="rkwc-mb-template" class="widefat" data-rkwc-mb-template>
						<?php foreach ( $templates as $t ) : ?>
							<option value="<?php echo esc_attr( $t['id'] ); ?>" <?php selected( $t['id'], $default_tid ); ?>><?php echo esc_html( $t['name'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php if ( ! empty( $refunds ) ) : ?>
					<p>
						<label for="rkwc-mb-refund" class="screen-reader-text"><?php esc_html_e( 'Receipt for', 'receiptkit-for-woocommerce' ); ?></label>
						<select id="rkwc-mb-refund" class="widefat" data-rkwc-mb-refund>
							<option value="0"><?php esc_html_e( 'Order receipt', 'receiptkit-for-woocommerce' ); ?></option>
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
					</p>
				<?php endif; ?>
				<p class="rkwc-mb-actions">
					<a class="button button-primary" href="<?php echo esc_url( $print_url ); ?>" target="_blank" rel="noopener" data-rkwc-mb-print><?php esc_html_e( 'Print', 'receiptkit-for-woocommerce' ); ?></a>
					<a class="button" href="<?php echo esc_url( $preview_url ); ?>" target="_blank" rel="noopener" data-rkwc-mb-preview><?php esc_html_e( 'Preview', 'receiptkit-for-woocommerce' ); ?></a>
				</p>
				<p class="description rkwc-mb-hint"><?php esc_html_e( 'Prints from this browser using your printer’s driver. For automatic printing, add a print rule under WooCommerce → ReceiptKit.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php endif; ?>

			<h4 class="rkwc-mb-logtitle"><?php esc_html_e( 'Print history', 'receiptkit-for-woocommerce' ); ?></h4>
			<?php if ( empty( $log ) ) : ?>
				<p class="description"><?php esc_html_e( 'No prints yet.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php else : ?>
				<ul class="rkwc-mb-log">
					<?php foreach ( $log as $entry ) : ?>
						<?php
						$ok    = ! empty( $entry['ok'] );
						$user  = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : false;
						$who   = $user ? $user->display_name : '';
						$mode  = ( isset( $entry['mode'] ) && 'browser' === $entry['mode'] ) ? __( 'Browser', 'receiptkit-for-woocommerce' ) : __( 'Bridge', 'receiptkit-for-woocommerce' );
						$when  = ! empty( $entry['ts'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['ts'] ) : '';
						$tname = ! empty( $entry['template_name'] ) ? $entry['template_name'] : ( ! empty( $entry['template_id'] ) ? $entry['template_id'] : '' );
						?>
						<li class="<?php echo $ok ? 'is-ok' : 'is-failed'; ?>">
							<span class="rkwc-mb-log__status" aria-hidden="true"><?php echo $ok ? '✓' : '✕'; ?></span>
							<span class="rkwc-mb-log__body">
								<strong><?php echo esc_html( $tname ); ?></strong>
								<span class="rkwc-mb-log__meta">
									<?php echo esc_html( $mode ); ?>
									<?php if ( ! empty( $entry['rule_name'] ) ) : ?>
										· <?php echo esc_html( $entry['rule_name'] ); ?>
									<?php endif; ?>
									<?php if ( ! empty( $entry['refund_id'] ) ) : ?>
										· <?php echo esc_html( sprintf( /* translators: %d: refund id. */ __( 'refund #%d', 'receiptkit-for-woocommerce' ), (int) $entry['refund_id'] ) ); ?>
									<?php endif; ?>
									<?php if ( '' !== $who ) : ?>
										· <?php echo esc_html( $who ); ?>
									<?php endif; ?>
								</span>
								<span class="rkwc-mb-log__time"><?php echo esc_html( $when ); ?><?php echo $ok ? '' : ' · ' . esc_html__( 'failed', 'receiptkit-for-woocommerce' ); ?></span>
								<?php if ( ! $ok && ! empty( $entry['error'] ) ) : ?>
									<span class="rkwc-mb-log__error"><?php echo esc_html( $entry['error'] ); ?></span>
								<?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ─────────────────────────── Orders list ─────────────────────────── */

	/**
	 * Add a "Print receipt" icon button to each row of the orders list.
	 *
	 * @param array    $actions Existing actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function add_list_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}
		$actions[ self::ACTION_KEY ] = array(
			'url'    => RKWC_Browser_Print::url( array( 'order' => $order->get_id(), 'autoprint' => 1 ) ),
			'name'   => __( 'Print receipt (ReceiptKit)', 'receiptkit-for-woocommerce' ),
			'action' => self::ACTION_KEY,
		);
		return $actions;
	}

	/* ─────────────────────────────── Assets ──────────────────────────── */

	/**
	 * Enqueue the small order-screen stylesheet + script on order screens only.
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
	}

	/**
	 * @return bool
	 */
	private function has_key() {
		return ! empty( $this->options['api_key'] ) && 0 === strpos( $this->options['api_key'], 'rk_' );
	}
}
