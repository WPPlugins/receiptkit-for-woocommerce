<?php
/**
 * Live device status (browser MQTT).
 *
 * Enqueues mqtt.js + assets/js/bridge-status.js on the settings page and hands
 * the browser everything it needs to open ONE MQTT-over-WSS connection to AWS
 * IoT Core with the org's PUBLIC key: the endpoint/authorizer, the org id (from
 * /api/org/config), and the bridge/printer lists (for labels + ordering).
 *
 * The script builds a shared window.RKWCLive store that powers the per-rule live
 * health in the rules table and the live bridge/printer status in the rule editor.
 * (If a #rkwc-devices element is present it also renders a devices panel into it,
 * but the settings page no longer prints one — status now lives in the editor.)
 *
 * ── Fully self-contained. To remove the whole feature, delete:
 *      - this file (includes/class-rk-bridge-status.php)
 *      - assets/js/bridge-status.js
 *      - assets/js/vendor/mqtt.min.js
 *      - the require + `new RKWC_Bridge_Status(...)` block in the bootstrap
 *    and drop the health chip / live-status bits in assets/js/admin.js.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Bridge_Status {

	const PAGE_HOOK       = 'woocommerce_page_receiptkit-woocommerce';

	/**
	 * Hostname for the live-status WebSocket (MQTT over WSS) DATA connection —
	 * disclosed in readme.txt "External services". No scripts, styles, or
	 * images are ever loaded from this or any remote host: the MQTT client
	 * library ships inside this plugin (assets/js/vendor/mqtt.min.js).
	 */
	const MQTT_ENDPOINT   = 'a3cdv9umpaq1po-ats.iot.us-east-1.amazonaws.com';
	const MQTT_AUTHORIZER = 'CpAuthorizer';

	/** @var array Main plugin options (api_base, api_key, rules). */
	private $options;

	/**
	 * @param array $options Main plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Wire up hooks.
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Org config (bridges/printers + orgId), fetched once and briefly cached.
	 *
	 * @return array|WP_Error
	 */
	private function get_config() {
		return RKWC_Api_Client::get_config_cached(
			! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE,
			! empty( $this->options['api_key'] ) ? $this->options['api_key'] : ''
		);
	}

	/**
	 * Shape config bridges for the browser: [ { value, label } ].
	 *
	 * @param array $config Config.
	 * @return array
	 */
	private function bridges_for_js( array $config ) {
		$out = array();
		$bridges = isset( $config['bridges'] ) && is_array( $config['bridges'] ) ? $config['bridges'] : array();
		foreach ( $bridges as $b ) {
			$bid = isset( $b['bridgeId'] ) ? $b['bridgeId'] : '';
			if ( '' === $bid ) {
				continue;
			}
			$out[] = array( 'value' => $bid, 'label' => ! empty( $b['name'] ) ? $b['name'] : $bid );
		}
		return $out;
	}

	/**
	 * Shape config printers for the browser: [ { value, label, bridgeId } ].
	 *
	 * @param array $config Config.
	 * @return array
	 */
	private function printers_for_js( array $config ) {
		$out = array();
		$printers = isset( $config['printers'] ) && is_array( $config['printers'] ) ? $config['printers'] : array();
		foreach ( $printers as $p ) {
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
	 * Enqueue mqtt.js + the live-status script on the settings page, once a key
	 * and org id are available.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		$is_our_page = ( self::PAGE_HOOK === $hook )
			|| ( isset( $_GET['page'] ) && 'receiptkit-woocommerce' === sanitize_key( wp_unslash( $_GET['page'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		if ( ! $is_our_page ) {
			return;
		}

		if ( empty( $this->options['api_key'] ) ) {
			return;
		}
		$config = $this->get_config();
		if ( is_wp_error( $config ) || empty( $config['orgId'] ) ) {
			return;
		}

		wp_enqueue_script( 'rkwc-mqtt', RKWC_PLUGIN_URL . 'assets/js/vendor/mqtt.min.js', array(), '5.14.1', true );

		$js_path = RKWC_PLUGIN_DIR . 'assets/js/bridge-status.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : RKWC_VERSION;
		wp_enqueue_script( 'rkwc-bridge-status', RKWC_PLUGIN_URL . 'assets/js/bridge-status.js', array( 'rkwc-mqtt' ), $js_ver, true );

		wp_localize_script(
			'rkwc-bridge-status',
			'rkwcLive',
			array(
				'endpoint'   => self::MQTT_ENDPOINT,
				'authorizer' => self::MQTT_AUTHORIZER,
				'orgId'      => sanitize_text_field( $config['orgId'] ),
				'key'        => $this->options['api_key'],
				'bridges'    => $this->bridges_for_js( $config ),
				'printers'   => $this->printers_for_js( $config ),
				'i18n'       => array(
					'connecting'    => __( 'Connecting to your devices…', 'receiptkit-for-woocommerce' ),
					'checking'      => __( 'Checking…', 'receiptkit-for-woocommerce' ),
					'bridgeOnline'  => __( 'Online', 'receiptkit-for-woocommerce' ),
					'bridgeOffline' => __( 'Offline', 'receiptkit-for-woocommerce' ),
					'noBridges'     => __( 'No bridges found on this account yet. Install the Receipt Bridge next to your printer.', 'receiptkit-for-woocommerce' ),
					'noPrinters'    => __( 'No printers registered on this bridge.', 'receiptkit-for-woocommerce' ),
					'noPrinter'     => __( 'Printer not found on this bridge', 'receiptkit-for-woocommerce' ),
					'printerOffline' => __( 'Not responding', 'receiptkit-for-woocommerce' ),
					'ready'         => __( 'Ready', 'receiptkit-for-woocommerce' ),
					'paperEmpty'    => __( 'Out of paper', 'receiptkit-for-woocommerce' ),
					'coverOpen'     => __( 'Cover open', 'receiptkit-for-woocommerce' ),
					'paperLow'      => __( 'Paper low', 'receiptkit-for-woocommerce' ),
				),
			)
		);
	}
}
