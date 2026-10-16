<?php
/**
 * "Send diagnostics" on the Settings tab.
 *
 * Builds a snapshot of how printing is set up on this store (versions,
 * WP-Cron health, the ReceiptKit connection, settings, print rules, and the
 * last print attempts from the per-order print log) for ReceiptKit support.
 * The store owner can look at the exact JSON first, copy or download it, and
 * send it (POST /api/integrations/woocommerce/diagnostics, with the API key);
 * ReceiptKit answers with a short code to quote in a support email.
 *
 * No customer or order details are included: print attempts carry only the
 * order NUMBER, rules go through RKWC_Rules_Sync::payload() (customer-field
 * condition values left out), and the API key itself is never part of it.
 * Sent only when the owner clicks "Send diagnostics". See readme "External
 * services".
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Diagnostics {

	/** Report format version (ReceiptKit's DiagnosticsReport). */
	const VERSION = 1;

	/** Nonce action shared by both AJAX endpoints. */
	const NONCE = 'rkwc_diagnostics';

	/** Print attempts included. */
	const MAX_PRINTS = 50;

	/** Recent orders whose print logs are read. */
	const ORDERS_SCANNED = 40;

	/** Upper bound on the JSON size (ReceiptKit accepts up to 256 KB). */
	const MAX_BYTES = 200000;

	/** Register hooks. */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_rkwc_diagnostics_preview', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_rkwc_send_diagnostics', array( $this, 'ajax_send' ) );
	}

	/** Whether a ReceiptKit key is configured. */
	private static function connected() {
		$options = RKWC_Plugin::get_options();
		$key     = trim( (string) $options['api_key'] );
		return '' !== $key && 0 === strpos( $key, 'rk_' );
	}

	/**
	 * Script and styles, on the plugin's settings page only.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( RKWC_Settings::PAGE_SLUG !== $page || false === strpos( (string) $hook, RKWC_Settings::PAGE_SLUG ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$css = 'assets/css/support.css';
		$js  = 'assets/js/diagnostics.js';
		wp_enqueue_style( 'rkwc-support', RKWC_PLUGIN_URL . $css, array(), RKWC_Feedback::ver( $css ) );
		wp_enqueue_script( 'rkwc-diagnostics', RKWC_PLUGIN_URL . $js, array(), RKWC_Feedback::ver( $js ), true );
		wp_localize_script(
			'rkwc-diagnostics',
			'rkwcDiagnostics',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'show'    => __( 'Show what will be sent', 'receiptkit-for-woocommerce' ),
					'hide'    => __( 'Hide what will be sent', 'receiptkit-for-woocommerce' ),
					'loading' => __( 'Loading…', 'receiptkit-for-woocommerce' ),
					'sending' => __( 'Sending…', 'receiptkit-for-woocommerce' ),
					'copied'  => __( 'Copied', 'receiptkit-for-woocommerce' ),
					/* translators: 1: diagnostics code such as RK-7F3A9C, 2: support email address. */
					'sent'    => __( 'Sent. Your code is %1$s — include it when you email %2$s.', 'receiptkit-for-woocommerce' ),
					'email'   => 'support@receiptkit.io',
					/* translators: %s: error message. */
					'failed'  => __( 'Could not send the diagnostics: %s', 'receiptkit-for-woocommerce' ),
					'network' => __( 'Could not reach the site. Try again.', 'receiptkit-for-woocommerce' ),
				),
			)
		);
	}

	/** The Diagnostics section of the Settings tab (outside the settings form). */
	public static function render_section() {
		$connected = self::connected();
		?>
		<h2 class="rkwc-settings-section"><?php esc_html_e( 'Diagnostics', 'receiptkit-for-woocommerce' ); ?></h2>
		<div class="rkwc-diag" id="rkwc-diagnostics">
			<p class="description"><?php esc_html_e( 'Having trouble? Send ReceiptKit a snapshot of how printing is set up on this store, then quote the code in your support email. No customer or order details are included.', 'receiptkit-for-woocommerce' ); ?></p>
			<?php if ( ! $connected ) : ?>
				<p class="description">
					<?php
					/* translators: %s: support email address. */
					echo esc_html( sprintf( __( 'Connect your ReceiptKit account to send them from here. Until then, copy or download them and email them to %s.', 'receiptkit-for-woocommerce' ), 'support@receiptkit.io' ) );
					?>
				</p>
			<?php endif; ?>
			<p class="rkwc-diag__actions">
				<?php if ( $connected ) : ?>
					<button type="button" class="button" data-rkwc-diag-send><?php esc_html_e( 'Send diagnostics', 'receiptkit-for-woocommerce' ); ?></button>
				<?php endif; ?>
				<button type="button" class="button-link" data-rkwc-diag-toggle aria-expanded="false" aria-controls="rkwc-diag-preview"><?php esc_html_e( 'Show what will be sent', 'receiptkit-for-woocommerce' ); ?></button>
			</p>
			<p class="rkwc-diag__status" role="status" aria-live="polite"></p>
			<div id="rkwc-diag-preview" class="rkwc-diag__preview" hidden>
				<textarea class="large-text code" rows="14" readonly aria-label="<?php esc_attr_e( 'Diagnostics (JSON)', 'receiptkit-for-woocommerce' ); ?>"></textarea>
				<p>
					<button type="button" class="button button-small" data-rkwc-diag-copy><?php esc_html_e( 'Copy', 'receiptkit-for-woocommerce' ); ?></button>
					<button type="button" class="button button-small" data-rkwc-diag-download><?php esc_html_e( 'Download', 'receiptkit-for-woocommerce' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/** Capability + nonce for both endpoints. */
	private static function guard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/** AJAX: the report as pretty JSON, exactly what Send would build. */
	public function ajax_preview() {
		self::guard();
		wp_send_json_success( array( 'json' => self::to_json( self::build(), true ) ) );
	}

	/** AJAX: build and send the report; returns ReceiptKit's code. */
	public function ajax_send() {
		self::guard();
		$options = RKWC_Plugin::get_options();
		$report  = self::build();
		$client  = new RKWC_Api_Client( $options['api_base'], $options['api_key'] );
		$result  = $client->send_diagnostics( $report );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$code = isset( $result['code'] ) ? sanitize_text_field( (string) $result['code'] ) : '';
		if ( '' === $code ) {
			wp_send_json_error( array( 'message' => __( 'ReceiptKit didn’t return a code. Try again.', 'receiptkit-for-woocommerce' ) ) );
		}
		wp_send_json_success(
			array(
				'code' => $code,
				'json' => self::to_json( $report, true ),
			)
		);
	}

	/**
	 * JSON-encode a report.
	 *
	 * @param array $report Report.
	 * @param bool  $pretty Pretty-print.
	 * @return string
	 */
	public static function to_json( array $report, $pretty = false ) {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		if ( $pretty ) {
			$flags |= JSON_PRETTY_PRINT;
		}
		return (string) wp_json_encode( $report, $flags );
	}

	/**
	 * Build the report.
	 *
	 * @return array
	 */
	public static function build() {
		$options = RKWC_Plugin::get_options();
		$report  = array(
			'version'      => self::VERSION,
			'generatedAt'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'environment'  => self::environment(),
			'cron'         => self::cron( function_exists( '_get_cron_array' ) ? _get_cron_array() : array(), time() ),
			'connection'   => self::connection( $options ),
			'settings'     => array(
				'metaKeys'        => array_values( array_map( 'strval', is_array( $options['meta_keys'] ) ? $options['meta_keys'] : array() ) ),
				'hideNameOptions' => ! empty( $options['hide_name_options'] ),
				'itemMetaKeys'    => array_values( array_map( 'strval', isset( $options['item_meta_keys'] ) && is_array( $options['item_meta_keys'] ) ? $options['item_meta_keys'] : array() ) ),
				'variantField'    => ! empty( $options['variant_field'] ),
				'rulesSynced'     => ! RKWC_Rules_Sync::needs_sync( $options ),
			),
			'rules'        => RKWC_Rules_Sync::payload( $options['rules'] ),
			'recentPrints' => self::recent_prints(),
		);
		return self::fit( $report );
	}

	/**
	 * Keep the report under MAX_BYTES by dropping the oldest print attempts,
	 * then trimming the plugin list.
	 *
	 * @param array $report Report.
	 * @return array
	 */
	public static function fit( array $report ) {
		while ( strlen( self::to_json( $report ) ) > self::MAX_BYTES ) {
			if ( ! empty( $report['recentPrints'] ) ) {
				$report['recentPrints'] = array_slice( $report['recentPrints'], 0, (int) floor( count( $report['recentPrints'] ) / 2 ) );
			} elseif ( ! empty( $report['environment']['activePlugins'] ) ) {
				$report['environment']['activePlugins'] = array_slice( $report['environment']['activePlugins'], 0, (int) floor( count( $report['environment']['activePlugins'] ) / 2 ) );
			} else {
				break;
			}
		}
		return $report;
	}

	/** Versions and server setup. */
	private static function environment() {
		$theme = wp_get_theme();
		$hpos  = false;
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			$hpos = (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return array(
			'plugin'        => RKWC_VERSION,
			'woocommerce'   => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'wordpress'     => (string) get_bloginfo( 'version' ),
			'php'           => PHP_VERSION,
			'locale'        => (string) get_locale(),
			'timezone'      => (string) wp_timezone_string(),
			'theme'         => $theme->exists() ? trim( $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) ) : '',
			'hpos'          => $hpos,
			'multisite'     => is_multisite(),
			'memoryLimit'   => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : (string) ini_get( 'memory_limit' ),
			'activePlugins' => self::active_plugins(),
		);
	}

	/**
	 * Active plugins (including network-activated ones): name and version.
	 *
	 * @return array<int, array{name:string, version:string}>
	 */
	private static function active_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( array_unique( $active ) as $file ) {
			if ( ! isset( $all[ $file ] ) ) {
				continue;
			}
			$out[] = array(
				'name'    => (string) $all[ $file ]['Name'],
				'version' => (string) $all[ $file ]['Version'],
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/**
	 * WP-Cron health: the two constants, and how many scheduled events are
	 * more than 10 minutes late (cron isn't running when this is not 0).
	 *
	 * @param mixed $crons _get_cron_array(): { timestamp: { hook: { key: event } } }.
	 * @param int   $now   Current Unix time.
	 * @return array{disabled:bool, alternate:bool, overdue:int}
	 */
	public static function cron( $crons, $now ) {
		$overdue = 0;
		foreach ( is_array( $crons ) ? $crons : array() as $ts => $hooks ) {
			if ( ! is_numeric( $ts ) || (int) $ts >= $now - 10 * MINUTE_IN_SECONDS || ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $events ) {
				$overdue += is_array( $events ) ? count( $events ) : 0;
			}
		}
		return array(
			'disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'overdue'   => $overdue,
		);
	}

	/**
	 * Kind of key, from its prefix. The key itself is never reported.
	 *
	 * @param string $key API key.
	 * @return string public|secret|none
	 */
	public static function key_type( $key ) {
		$key = trim( (string) $key );
		if ( 0 === strpos( $key, 'rk_pub_' ) ) {
			return 'public';
		}
		if ( 0 === strpos( $key, 'rk_sec_' ) ) {
			return 'secret';
		}
		return 'none';
	}

	/**
	 * The ReceiptKit connection, checked with a fresh (uncached) config call.
	 *
	 * @param array $options Plugin options.
	 * @return array
	 */
	private static function connection( array $options ) {
		$out = array(
			'apiBase'   => untrailingslashit( (string) $options['api_base'] ),
			'keyType'   => self::key_type( $options['api_key'] ),
			'orgName'   => '',
			'configOk'  => false,
			'latencyMs' => 0,
			'bridges'   => 0,
			'printers'  => 0,
			'templates' => 0,
		);
		if ( 'none' === $out['keyType'] ) {
			return $out;
		}
		$client = new RKWC_Api_Client( $options['api_base'], $options['api_key'] );
		$start  = microtime( true );
		$config = $client->get_config();
		$out['latencyMs'] = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $config ) ) {
			$out['configError'] = $config->get_error_message();
			return $out;
		}
		$out['configOk'] = true;
		$out['orgName']  = isset( $config['orgName'] ) ? (string) $config['orgName'] : '';
		foreach ( array( 'bridges', 'printers', 'templates' ) as $list ) {
			$out[ $list ] = isset( $config[ $list ] ) && is_array( $config[ $list ] ) ? count( $config[ $list ] ) : 0;
		}
		return $out;
	}

	/**
	 * The last print attempts across the most recent orders, newest first.
	 * Only the order number: no names, addresses, emails or items.
	 *
	 * @return array
	 */
	private static function recent_prints() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => self::ORDERS_SCANNED,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		$logs = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order ) {
				$logs[] = array(
					'order'   => (string) $order->get_order_number(),
					'entries' => RKWC_Print_Log::entries( $order ),
				);
			}
		}
		return self::flatten_prints( $logs, self::MAX_PRINTS );
	}

	/**
	 * Flatten per-order print logs into the report's entries.
	 *
	 * @param array $logs  [ { order: number, entries: RKWC_Print_Log entries } ].
	 * @param int   $limit Max entries.
	 * @return array
	 */
	public static function flatten_prints( array $logs, $limit ) {
		$out = array();
		foreach ( $logs as $log ) {
			foreach ( isset( $log['entries'] ) && is_array( $log['entries'] ) ? $log['entries'] : array() as $e ) {
				if ( ! is_array( $e ) ) {
					continue;
				}
				$item = array(
					'ts'       => isset( $e['ts'] ) ? (int) $e['ts'] : 0,
					'order'    => isset( $log['order'] ) ? (string) $log['order'] : '',
					'mode'     => ( isset( $e['mode'] ) && 'browser' === $e['mode'] ) ? 'browser' : 'bridge',
					'template' => isset( $e['template_name'] ) ? (string) $e['template_name'] : '',
					'rule'     => isset( $e['rule_name'] ) ? (string) $e['rule_name'] : '',
					'ok'       => ! empty( $e['ok'] ),
				);
				if ( ! empty( $e['error'] ) ) {
					$item['error'] = (string) $e['error'];
				}
				if ( ! empty( $e['printer_endpoint'] ) ) {
					$item['printer'] = (string) $e['printer_endpoint'];
				}
				$out[] = $item;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['ts'] - $a['ts'];
			}
		);
		return array_slice( $out, 0, max( 0, (int) $limit ) );
	}
}
