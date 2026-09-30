<?php
/**
 * "Connect with ReceiptKit" — one-click account linking.
 *
 * Replaces "create an account, copy a key, paste it here" with:
 *
 *   1. Merchant clicks Connect → we POST to admin-post (rkwc_connect_start),
 *      mint a state nonce, and send the browser to
 *      {api_base}/connect/woocommerce?site&site_name&return&state.
 *   2. ReceiptKit signs them in (or up), creates/picks the org, mints a
 *      one-time code and redirects back to our callback with ?code&state.
 *   3. The callback (rkwc_connect_callback) verifies the state, exchanges the
 *      code server-to-server for a PUBLIC key, stores it, and seeds the first
 *      print rule so the settings page is ready to send a sample.
 *
 * The plugin never sees a secret key, and the key never travels through the
 * browser. The manual "paste a key" path stays available under Settings for
 * staging sites, plain-http dev stores, and anyone who prefers it. Merchants
 * can re-link to another account or disconnect from the same Settings modal.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Connect {

	/** Transient holding the outstanding state nonce (keyed per user). */
	const STATE_TRANSIENT = 'rkwc_connect_state_';

	/** How long a started connect stays valid before the state expires. */
	const STATE_TTL = 15 * MINUTE_IN_SECONDS;

	/** Option flag: set once the first rule has been auto-created. */
	const FIRST_RULE_OPTION = 'rkwc_connect_first_rule_seeded';

	/** @var array */
	private $options;

	/**
	 * @param array $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Wire up admin-post handlers.
	 */
	public function register() {
		add_action( 'admin_post_rkwc_connect_start', array( $this, 'handle_start' ) );
		add_action( 'admin_post_rkwc_connect_callback', array( $this, 'handle_callback' ) );
		add_action( 'admin_post_rkwc_disconnect', array( $this, 'handle_disconnect' ) );
	}

	/**
	 * Whether one-click connect can work for this site. ReceiptKit refuses
	 * plain-http callbacks except on local dev hosts, so mirror that here and
	 * fall back to the manual key field elsewhere.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$home = home_url( '/' );
		if ( 0 === strpos( $home, 'https://' ) ) {
			return true;
		}
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		if ( in_array( $host, array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true ) ) {
			return true;
		}
		foreach ( array( '.local', '.test', '.localhost' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The store URL ReceiptKit binds the code to. WordPress "home" is the
	 * public front-end URL; the callback lives under the admin URL, which
	 * ReceiptKit requires to share the same host.
	 *
	 * @return string
	 */
	private static function site_url() {
		return untrailingslashit( home_url( '/' ) );
	}

	/**
	 * Our callback URL (no state — that goes in the query on the way back).
	 *
	 * @return string
	 */
	private static function callback_url() {
		return add_query_arg( 'action', 'rkwc_connect_callback', admin_url( 'admin-post.php' ) );
	}

	/**
	 * Base URL of the ReceiptKit web app the plugin is pointed at.
	 *
	 * @return string
	 */
	private function api_base() {
		$base = ! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE;
		return untrailingslashit( $base );
	}

	/**
	 * Step 1: start the connect. POST from the settings page.
	 */
	public function handle_start() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_connect_start' );

		if ( ! self::is_available() ) {
			$this->redirect_settings( array( 'rkwc_connect' => 'error', 'rkwc_message' => rawurlencode( __( 'One-click connect needs an https:// store. Paste a public key instead.', 'receiptkit-for-woocommerce' ) ) ) );
		}

		$state = wp_generate_password( 32, false, false );
		set_transient( self::STATE_TRANSIENT . get_current_user_id(), $state, self::STATE_TTL );

		// Sample-orders opt-in (unchecked by default). Nothing is sent now: if
		// ticked, the callback lands on the Sample orders tab.
		if ( ! empty( $_POST['rkwc_samples_optin'] ) ) {
			set_transient( RKWC_Sample_Orders::CONNECT_OPTIN . get_current_user_id(), 1, self::STATE_TTL );
		} else {
			delete_transient( RKWC_Sample_Orders::CONNECT_OPTIN . get_current_user_id() );
		}

		$args = array(
			'site'      => rawurlencode( self::site_url() ),
			'site_name' => rawurlencode( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'return'    => rawurlencode( self::callback_url() ),
			'state'     => $state,
		);
		// Detected integrations: ReceiptKit seeds their starter templates too
		// (Orderable → kitchen ticket, driver ticket, packing slip, confirmation).
		$integrations = array();
		if ( class_exists( 'RKWC_Integration_Orderable' ) && RKWC_Integration_Orderable::is_active() ) {
			$integrations[] = 'orderable';
		}
		if ( ! empty( $integrations ) ) {
			$args['integrations'] = implode( ',', $integrations );
		}
		$url = add_query_arg( $args, $this->api_base() . '/connect/woocommerce' );

		// Off-site by design: the connect page lives on receiptkit.io (or the
		// configured API base), so wp_safe_redirect() would refuse it.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Step 3: ReceiptKit sent the merchant back with ?code&state.
	 */
	public function handle_callback() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}

		// The state is our CSRF token for this round trip (a nonce can't be
		// used: WordPress nonces are tied to the action + user, and the
		// value must survive an off-site redirect).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$key      = self::STATE_TRANSIENT . get_current_user_id();
		$expected = get_transient( $key );
		delete_transient( $key );

		if ( '' === $state || ! is_string( $expected ) || ! hash_equals( $expected, $state ) ) {
			$this->fail( __( 'The connection request expired or did not match. Please click Connect ReceiptKit again.', 'receiptkit-for-woocommerce' ) );
		}
		if ( '' === $code ) {
			$this->fail( __( 'ReceiptKit did not return a connection code.', 'receiptkit-for-woocommerce' ) );
		}

		$result = $this->exchange( $code );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result->get_error_message() );
		}

		$api_key  = isset( $result['apiKey'] ) ? trim( (string) $result['apiKey'] ) : '';
		$org_name = isset( $result['orgName'] ) ? sanitize_text_field( (string) $result['orgName'] ) : '';
		if ( '' === $api_key || 0 !== strpos( $api_key, 'rk_pub_' ) ) {
			$this->fail( __( 'ReceiptKit returned an unexpected key.', 'receiptkit-for-woocommerce' ) );
		}

		$this->store_key( $api_key );
		$seeded = $this->maybe_seed_first_rule( $api_key );

		$args = array(
			'rkwc_connect' => 'ok',
			'rkwc_org'     => rawurlencode( $org_name ),
			'rkwc_seeded'  => $seeded ? '1' : '0',
		);

		// Opted in to sample orders on the connect step: switch the feature on
		// and open the Sample orders tab (the owner picks and sends from there).
		$optin_key = RKWC_Sample_Orders::CONNECT_OPTIN . get_current_user_id();
		if ( get_transient( $optin_key ) ) {
			delete_transient( $optin_key );
			RKWC_Sample_Orders::update_settings(
				array(
					'enabled'  => true,
					'new_seen' => true,
				)
			);
			wp_safe_redirect( RKWC_Sample_Orders::tab_url( $args ) );
			exit;
		}

		$this->redirect_settings( $args );
	}

	/**
	 * Disconnect: forget the key (ReceiptKit keeps the org; the key can be
	 * revoked from the dashboard). Rules are kept so a re-link to the same
	 * account picks up where it left off.
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_disconnect' );

		$this->store_key( '' );
		delete_option( self::FIRST_RULE_OPTION );

		$this->redirect_settings( array( 'rkwc_connect' => 'disconnected' ) );
	}

	/**
	 * Trade the one-time code for the public key, server-to-server.
	 *
	 * @param string $code One-time connect code.
	 * @return array|WP_Error Decoded JSON { apiKey, orgId, orgName } or error.
	 */
	private function exchange( $code ) {
		$response = wp_remote_post(
			$this->api_base() . '/api/connect/woocommerce/exchange',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				) + RKWC_Api_Client::plugin_header(),
				'body'    => wp_json_encode(
					array(
						'code' => $code,
						'site' => self::site_url(),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $json ) && ! empty( $json['error'] )
				? (string) $json['error']
				: sprintf(
					/* translators: %d: HTTP status code. */
					__( 'ReceiptKit returned HTTP %d.', 'receiptkit-for-woocommerce' ),
					$status
				);
			return new WP_Error( 'rkwc_connect_exchange', $message );
		}
		return is_array( $json ) ? $json : array();
	}

	/**
	 * Persist the key through the normal settings sanitizer so the same cache
	 * invalidation runs as for a manual paste (templates, last-used template).
	 *
	 * @param string $api_key Public key, or '' to disconnect.
	 */
	private function store_key( $api_key ) {
		$stored = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$stored['api_key']  = $api_key;
		$stored['api_base'] = $this->api_base();
		update_option( RKWC_Plugin::OPTION_KEY, $stored );

		// The per-key config transient is keyed on base|key, so a new key
		// naturally misses; clear the old one anyway so a disconnect shows
		// disconnected immediately.
		delete_transient( 'rkwc_cfg_' . md5( $this->api_base() . '|' . ( isset( $this->options['api_key'] ) ? trim( (string) $this->options['api_key'] ) : '' ) ) );
	}

	/**
	 * After a first connect, give the merchant a ready "Order receipt" rule
	 * pointed at the seeded Customer Receipt template, switched off (new
	 * rules always start off — they send a sample print, then switch it on).
	 * Bridge/printer are filled in only when the org has exactly one of each.
	 *
	 * Only runs when the store has no rules yet, and only once.
	 *
	 * @param string $api_key The freshly stored key.
	 * @return bool Whether a rule was created.
	 */
	private function maybe_seed_first_rule( $api_key ) {
		$stored = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$rules  = RKWC_Rules::from_options( $stored );
		if ( ! empty( $rules ) || get_option( self::FIRST_RULE_OPTION ) ) {
			return false;
		}

		$client = new RKWC_Api_Client( $this->api_base(), $api_key );
		$config = $client->get_config();
		if ( is_wp_error( $config ) || ! is_array( $config ) ) {
			return false;
		}

		$template_id = '';
		$templates   = isset( $config['templates'] ) && is_array( $config['templates'] ) ? $config['templates'] : array();
		foreach ( $templates as $t ) {
			$name = isset( $t['name'] ) ? (string) $t['name'] : '';
			if ( false !== stripos( $name, 'Customer Receipt' ) && ! empty( $t['id'] ) ) {
				$template_id = (string) $t['id'];
				break;
			}
		}
		if ( '' === $template_id && ! empty( $templates[0]['id'] ) ) {
			$template_id = (string) $templates[0]['id'];
		}

		$bridge_id = '';
		$printer   = '';
		$bridges   = isset( $config['bridges'] ) && is_array( $config['bridges'] ) ? $config['bridges'] : array();
		$printers  = isset( $config['printers'] ) && is_array( $config['printers'] ) ? $config['printers'] : array();
		if ( 1 === count( $bridges ) && 1 === count( $printers ) ) {
			$bridge_id = isset( $bridges[0]['bridgeId'] ) ? (string) $bridges[0]['bridgeId'] : '';
			$printer   = isset( $printers[0]['printerEndpoint'] ) ? (string) $printers[0]['printerEndpoint'] : '';
		}

		$rule = RKWC_Rules::default_rule();
		$rule['name']             = __( 'Order receipt', 'receiptkit-for-woocommerce' );
		$rule['enabled']          = false;
		$rule['event']            = 'status_changed';
		$rule['status']           = 'processing';
		$rule['template_id']      = $template_id;
		$rule['bridge_id']        = $bridge_id;
		$rule['printer_endpoint'] = $printer;

		$stored['rules'] = array( $rule );
		update_option( RKWC_Plugin::OPTION_KEY, $stored );
		update_option( self::FIRST_RULE_OPTION, time(), false );
		return true;
	}

	/**
	 * Bounce back to the settings page with an error notice.
	 *
	 * @param string $message User-facing message.
	 */
	private function fail( $message ) {
		$this->redirect_settings(
			array(
				'rkwc_connect' => 'error',
				'rkwc_message' => rawurlencode( $message ),
			)
		);
	}

	/**
	 * Redirect to the settings page with extra query args.
	 *
	 * @param array $args Query args.
	 */
	private function redirect_settings( array $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => RKWC_Settings::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render the connect / disconnect notices on the settings page.
	 */
	public static function render_notices() {
		// Read-only status display after our own redirect — no state change.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['rkwc_connect'] ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['rkwc_connect'] ) );
		if ( 'ok' === $status ) {
			$org    = isset( $_GET['rkwc_org'] ) ? sanitize_text_field( wp_unslash( $_GET['rkwc_org'] ) ) : '';
			$seeded = ! empty( $_GET['rkwc_seeded'] ) && '1' === $_GET['rkwc_seeded'];
			$lead   = '' !== $org
				/* translators: %s: organization name. */
				? sprintf( __( 'Connected to ReceiptKit as %s.', 'receiptkit-for-woocommerce' ), $org )
				: __( 'Connected to ReceiptKit.', 'receiptkit-for-woocommerce' );
			$tail = $seeded
				? __( 'We added an “Order receipt” rule using your new Customer Receipt template. Use its Test print (or the browser sample) to see it, then switch it on.', 'receiptkit-for-woocommerce' )
				: __( 'Your bridges, printers and templates are loaded below.', 'receiptkit-for-woocommerce' );
			echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html( $lead ) . '</strong> ' . esc_html( $tail ) . '</p></div>';
		} elseif ( 'disconnected' === $status ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Disconnected from ReceiptKit. Your print rules were kept; connect again to resume printing.', 'receiptkit-for-woocommerce' ) . '</p></div>';
		} elseif ( 'error' === $status ) {
			$msg = isset( $_GET['rkwc_message'] ) ? sanitize_text_field( wp_unslash( $_GET['rkwc_message'] ) ) : '';
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf(
				/* translators: %s: error message. */
				__( 'Could not connect to ReceiptKit: %s', 'receiptkit-for-woocommerce' ),
				$msg
			) ) . '</p></div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The "Connect with ReceiptKit" button (a tiny POST form).
	 *
	 * @param string $label         Button label.
	 * @param string $classes       Button classes.
	 * @param bool   $samples_optin Show the sample-orders opt-in (first connect only).
	 */
	public static function render_connect_button( $label, $classes = 'button button-primary', $samples_optin = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rkwc-connect-form' . ( $samples_optin ? ' rkwc-connect-form--optin' : '' ) . '">';
		echo '<input type="hidden" name="action" value="rkwc_connect_start" />';
		wp_nonce_field( 'rkwc_connect_start' );
		if ( $samples_optin ) {
			// Above the button, as an option card, so it is read before connecting.
			// Unchecked by default: explicit opt-in before any order data is sent.
			echo '<label class="rkwc-connect-optin">';
			echo '<input type="checkbox" name="rkwc_samples_optin" value="1" />';
			echo '<span class="rkwc-connect-optin__body">';
			echo '<span class="rkwc-connect-optin__title">' . esc_html__( 'Design with my real orders', 'receiptkit-for-woocommerce' );
			echo ' <span class="rkwc-connect-optin__tag">' . esc_html__( 'Recommended', 'receiptkit-for-woocommerce' ) . '</span></span>';
			echo '<span class="rkwc-connect-optin__text">' . esc_html__( 'See your receipts with a few of your real orders instead of made-up sample data. You choose and review them next; nothing is sent until you confirm, and customer details are hidden.', 'receiptkit-for-woocommerce' ) . '</span>';
			echo '</span>';
			echo '</label>';
		}
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * The "Disconnect" button.
	 */
	public static function render_disconnect_button() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rkwc-connect-form" onsubmit="return window.confirm(' . esc_js( wp_json_encode( __( 'Disconnect this store from ReceiptKit? Printing stops until you connect again. Your print rules are kept.', 'receiptkit-for-woocommerce' ) ) ) . ');">';
		echo '<input type="hidden" name="action" value="rkwc_disconnect" />';
		wp_nonce_field( 'rkwc_disconnect' );
		echo '<button type="submit" class="button rkwc-btn-danger">' . esc_html__( 'Disconnect', 'receiptkit-for-woocommerce' ) . '</button>';
		echo '</form>';
	}
}
