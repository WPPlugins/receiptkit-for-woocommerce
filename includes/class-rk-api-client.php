<?php
/**
 * ReceiptKit cloud API client.
 *
 * Thin wrapper over the ReceiptKit API endpoints the plugin needs (org config,
 * bridge print, template JSON for browser printing, usage events).
 * All calls authenticate with the org's public API key (rk_pub_) as a Bearer
 * token — the plugin is a public-key-only client and never handles a secret key.
 * The heavy lifting (render → MQTT → bridge → printer) happens in the ReceiptKit
 * cloud; this plugin only forwards mapped order data.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Api_Client {

	/** @var string Base URL, no trailing slash. */
	private $base_url;

	/** @var string Public API key (rk_pub_...). */
	private $api_key;

	/**
	 * @param string $base_url ReceiptKit base URL.
	 * @param string $api_key  Public API key (rk_pub_...).
	 */
	public function __construct( $base_url, $api_key ) {
		$this->base_url = untrailingslashit( $base_url ? $base_url : RKWC_DEFAULT_API_BASE );
		$this->api_key  = trim( (string) $api_key );
	}

	/**
	 * Header naming this plugin's version and the WooCommerce version on every
	 * server-to-server call, so ReceiptKit knows what stores run (support,
	 * compatibility). The User-Agent stays WordPress's default
	 * ("WordPress/<version>; <store URL>"), which already carries the WordPress
	 * version and which ReceiptKit uses to recognise the store.
	 *
	 * @return array<string, string>
	 */
	public static function plugin_header() {
		$value = 'receiptkit-for-woocommerce/' . RKWC_VERSION;
		if ( defined( 'WC_VERSION' ) ) {
			$value .= ' WooCommerce/' . WC_VERSION;
		}
		return array( 'X-ReceiptKit-Plugin' => $value );
	}

	/**
	 * Header describing the store's language and money format, sent on
	 * authenticated calls only, so ReceiptKit can default receipts to the
	 * store's language and format prices the way the store does:
	 *
	 *   X-ReceiptKit-Store: locale=fa_IR; currency=IRR; symbol=%EF%B7%BC; pos=right_space; dec=0; dsep=.; tsep=%2C
	 *
	 * Each value is rawurlencode()d, so the header stays ASCII and a separator
	 * such as "," or ";" can't break the parse. Keys the server doesn't know
	 * are ignored, and servers that predate this header ignore it entirely.
	 *
	 * The locale is the SITE locale (get_locale()), not determine_locale():
	 * the latter follows the logged-in admin's profile language, but receipts
	 * are read by the store's customers.
	 *
	 * @return array<string, string> Empty when there is nothing to send.
	 */
	public static function store_header() {
		$fields = array();

		$locale = get_locale();
		if ( is_string( $locale ) && '' !== $locale ) {
			$fields['locale'] = $locale;
		}

		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$currency = (string) get_woocommerce_currency();
			if ( '' !== $currency ) {
				$fields['currency'] = $currency;
				if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
					// WooCommerce stores symbols as HTML entities ("&#65020;").
					$fields['symbol'] = html_entity_decode( (string) get_woocommerce_currency_symbol( $currency ), ENT_QUOTES, 'UTF-8' );
				}
			}
			$fields['pos'] = (string) get_option( 'woocommerce_currency_pos', 'left' );
			if ( function_exists( 'wc_get_price_decimals' ) ) {
				$fields['dec'] = (string) (int) wc_get_price_decimals();
			}
			if ( function_exists( 'wc_get_price_decimal_separator' ) ) {
				$fields['dsep'] = (string) wc_get_price_decimal_separator();
			}
			if ( function_exists( 'wc_get_price_thousand_separator' ) ) {
				$fields['tsep'] = (string) wc_get_price_thousand_separator();
			}
		}

		if ( empty( $fields ) ) {
			return array();
		}

		$parts = array();
		foreach ( $fields as $key => $value ) {
			$parts[] = $key . '=' . rawurlencode( $value );
		}
		return array( 'X-ReceiptKit-Store' => implode( '; ', $parts ) );
	}

	/**
	 * Whether a key is configured. Does not validate it remotely.
	 *
	 * @return bool
	 */
	public function has_key() {
		return '' !== $this->api_key && 0 === strpos( $this->api_key, 'rk_' );
	}

	/**
	 * Fetch the org's config in one call: org id/name, bridges, printers
	 * (each tagged with bridgeId), and templates. Works with a public key —
	 * this is what lets the plugin be a public-key-only client.
	 *
	 * @return array|WP_Error { orgId, orgName, bridges, printers, templates } or error.
	 */
	public function get_config() {
		$res = $this->request( 'GET', '/api/org/config' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return is_array( $res ) ? $res : array();
	}

	/**
	 * Cached wrapper around get_config(). The config (bridges/printers/templates)
	 * is stable for a page load, so a short transient avoids re-fetching it for
	 * both the settings render and the bridge-status enqueue. The Connect/Refresh
	 * flow calls get_config() directly for a fresh, uncached result.
	 *
	 * @param string $base_url ReceiptKit base URL.
	 * @param string $api_key  API key (public or secret).
	 * @param int    $ttl      Cache lifetime in seconds.
	 * @return array|WP_Error
	 */
	public static function get_config_cached( $base_url, $api_key, $ttl = 60 ) {
		$base = untrailingslashit( $base_url ? $base_url : RKWC_DEFAULT_API_BASE );
		$key  = trim( (string) $api_key );
		if ( '' === $key ) {
			return new WP_Error( 'rkwc_no_key', __( 'No ReceiptKit API key is configured.', 'receiptkit-for-woocommerce' ) );
		}

		$cache_key = 'rkwc_cfg_' . md5( $base . '|' . $key );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$client = new self( $base, $key );
		$config = $client->get_config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		set_transient( $cache_key, $config, $ttl );
		return $config;
	}

	/**
	 * Send a print job.
	 *
	 * @param string $printer_endpoint Canonical printer endpoint (e.g. "tcp:00:11:62:...").
	 * @param string $template_id      Template UUID.
	 * @param array  $data             Template data (mapped order fields).
	 * @param string $drawer           Drawer mode: START|END|BOTH|NONE.
	 * @param string $bridge_id        Owning bridge ID. When supplied, lets the cloud skip
	 *                                 the per-print DB lookup that resolves the printer's bridge.
	 * @param array  $trigger          What sent it, for ReceiptKit's print history:
	 *                                 { kind: rule|order_screen|test, ruleId?, event? }.
	 * @return array|WP_Error Decoded response, or WP_Error.
	 */
	public function print_receipt( $printer_endpoint, $template_id, array $data, $drawer = 'NONE', $bridge_id = '', array $trigger = array() ) {
		$body = array(
			'printerEndpoint' => $printer_endpoint,
			'templateId'      => $template_id,
			'data'            => $data,
			'drawer'          => in_array( $drawer, array( 'START', 'END', 'BOTH', 'NONE' ), true ) ? $drawer : 'NONE',
			'source'          => 'woocommerce',
		);

		// Passing bridgeId lets /api/bridge/print skip the Supabase lookup that would
		// otherwise resolve the printer's bridge on every print. A stale value just
		// means the job routes nowhere, so we re-resolve it whenever settings are saved.
		$bridge_id = trim( (string) $bridge_id );
		if ( '' !== $bridge_id ) {
			$body['bridgeId'] = $bridge_id;
		}

		if ( ! empty( $trigger['kind'] ) ) {
			$body['trigger'] = $trigger;
		}

		return $this->request( 'POST', '/api/bridge/print', $body );
	}

	/**
	 * How bridge prints ended: printed, retrying, failed, sent, not_confirmed
	 * or unknown per job token. Short timeout: it runs while someone looks at
	 * an order, and a miss just leaves the prints waiting.
	 *
	 * @param string[] $job_tokens Up to 50 job tokens from print_receipt().
	 * @return array|WP_Error { jobs: [ { jobToken, status, reason?, at? } ] } or error.
	 */
	public function print_status( array $job_tokens ) {
		return $this->request( 'POST', '/api/bridge/print/status', array( 'jobTokens' => array_values( $job_tokens ) ), 3 );
	}

	/**
	 * Send the store's print rules (RKWC_Rules_Sync::payload()) so the
	 * ReceiptKit dashboard can show them. Read-only copy on ReceiptKit's side.
	 *
	 * @param array $rules        Rules as RKWC_Rules_Sync::payload() builds them.
	 * @param array $extra_fields The Extra order fields as { key, label } (names only).
	 * @param array $item_fields  The fields every item gets (Variant, Custom item fields) as { key, label } (names only).
	 * @return array|WP_Error { ok, rules, changed } or error.
	 */
	public function sync_rules( array $rules, array $extra_fields = array(), array $item_fields = array() ) {
		return $this->request(
			'PUT',
			'/api/integrations/woocommerce/rules',
			array(
				'version'     => 1,
				'rules'       => $rules,
				'extraFields' => $extra_fields,
				'itemFields'  => $item_fields,
			),
			10
		);
	}

	/**
	 * Send a diagnostics snapshot (RKWC_Diagnostics::build()) for support.
	 *
	 * @param array $report Diagnostics report.
	 * @return array|WP_Error { ok, code } or error.
	 */
	public function send_diagnostics( array $report ) {
		return $this->request( 'POST', '/api/integrations/woocommerce/diagnostics', array( 'report' => $report ), 15 );
	}

	/**
	 * Send the deactivation feedback (RKWC_Feedback). The key is optional:
	 * most stores that deactivate never connected, so it is sent only when
	 * one is configured. Short timeout: deactivating must never wait long.
	 *
	 * @param string $base_url ReceiptKit base URL.
	 * @param string $api_key  API key, or '' when not connected.
	 * @param array  $body     { reason, note?, email? }.
	 * @return true|WP_Error
	 */
	public static function send_feedback( $base_url, $api_key, array $body ) {
		$client  = new self( $base_url, $api_key );
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		) + self::plugin_header();
		if ( $client->has_key() ) {
			$headers['Authorization'] = 'Bearer ' . $client->api_key;
		}
		$response = wp_remote_post(
			$client->base_url . '/api/integrations/woocommerce/feedback',
			array(
				'timeout' => 3,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'rkwc_feedback_http_' . $code, sprintf( __( 'ReceiptKit API returned HTTP %d.', 'receiptkit-for-woocommerce' ), $code ) );
		}
		return true;
	}

	/**
	 * Fetch a template's definition (settings, elements, properties) for
	 * browser printing. Public-key readable; org-scoped server-side.
	 *
	 * @param string $template_id Template UUID.
	 * @return array|WP_Error { id, name, updated_at, archived_at, settings, elements, properties } or error.
	 */
	public function get_template( $template_id ) {
		$template_id = trim( (string) $template_id );
		if ( '' === $template_id || ! preg_match( '/^[A-Za-z0-9_-]+$/', $template_id ) ) {
			return new WP_Error( 'rkwc_bad_template_id', __( 'Invalid template id.', 'receiptkit-for-woocommerce' ) );
		}
		$res = $this->request( 'GET', '/api/org/templates/' . rawurlencode( $template_id ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return is_array( $res ) ? $res : array();
	}

	/**
	 * Send the store sample (RKWC_Store_Sample::build()) so ReceiptKit fills
	 * the store's templates' sample values with it.
	 *
	 * @param array  $sample Store sample.
	 * @param string $apply  "connect" (the starter copies just created) or "all".
	 * @return array|WP_Error { updated, relocalized } or error.
	 */
	public function send_store_sample( array $sample, $apply, $template_ids = null, $integrations = null ) {
		$body = array(
			'sample' => $sample,
			'apply'  => in_array( $apply, array( 'connect', 'starters' ), true ) ? $apply : 'all',
		);
		// "starters": also add the starters of these detected integrations.
		if ( is_array( $integrations ) ) {
			$body['integrations'] = array_values( $integrations );
		}
		// "all" from the picker: only these templates (none given = every one).
		if ( is_array( $template_ids ) ) {
			$body['templateIds'] = array_values( $template_ids );
		}
		return $this->request( 'POST', '/api/integrations/woocommerce/store-sample', $body, 30 );
	}

	/**
	 * The account's WooCommerce templates for the "Update previews" picker.
	 *
	 * @return array|WP_Error { templates: [ { id, name, suggested } ] }.
	 */
	public function get_store_sample_templates() {
		return $this->request( 'GET', '/api/integrations/woocommerce/store-sample' );
	}

	/**
	 * Send a fire-and-forget usage event (e.g. a browser print) so ReceiptKit
	 * can show activity in the dashboard. Non-blocking: never delays or fails
	 * the caller. Nothing about the order beyond its id is sent.
	 *
	 * @param array $event { type, templateId, source, meta }.
	 */
	public function send_event( array $event ) {
		if ( ! $this->has_key() ) {
			return;
		}
		$event = wp_parse_args(
			$event,
			array(
				'type'   => 'browser_print',
				'source' => 'woocommerce',
			)
		);
		wp_remote_post(
			$this->base_url . '/api/org/events',
			array(
				'blocking' => false,
				'timeout'  => 2,
				'headers'  => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				) + self::plugin_header() + self::store_header(),
				'body'     => wp_json_encode( $event ),
			)
		);
	}

	/**
	 * Submit a printer-support request via ReceiptKit's public contact endpoint.
	 *
	 * Deliberately unauthenticated: a merchant asking for an unsupported printer
	 * typically has no API key yet. Reuses /api/contact so it emails the owner
	 * through existing infrastructure — no new endpoint or table.
	 *
	 * @param string $base_url ReceiptKit base URL.
	 * @param array  $payload  { name, email, subject, message }.
	 * @return array|WP_Error
	 */
	public static function submit_contact( $base_url, array $payload ) {
		$base = untrailingslashit( $base_url ? $base_url : RKWC_DEFAULT_API_BASE );

		$response = wp_remote_post(
			$base . '/api/contact',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				) + self::plugin_header(),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $json ) && ! empty( $json['error'] )
				? $json['error']
				: sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Request failed (HTTP %d).', 'receiptkit-for-woocommerce' ),
					$code
				);
			return new WP_Error( 'rkwc_contact_http_' . $code, $message );
		}

		return is_array( $json ) ? $json : array();
	}

	/**
	 * Perform an authenticated request against the ReceiptKit API.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   API path beginning with "/".
	 * @param array|null $body    Optional JSON body.
	 * @param int        $timeout Seconds.
	 * @return array|WP_Error Decoded JSON on success, WP_Error on failure.
	 */
	private function request( $method, $path, $body = null, $timeout = 15 ) {
		if ( ! $this->has_key() ) {
			return new WP_Error(
				'rkwc_no_key',
				__( 'No ReceiptKit API key is configured. Add your public key (rk_pub_…) in the settings.', 'receiptkit-for-woocommerce' )
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => (int) $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			) + self::plugin_header() + self::store_header(),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . $path, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $json ) && ! empty( $json['error'] )
				? $json['error']
				: sprintf(
					/* translators: %d: HTTP status code. */
					__( 'ReceiptKit API returned HTTP %d.', 'receiptkit-for-woocommerce' ),
					$code
				);
			return new WP_Error( 'rkwc_http_' . $code, $message, array( 'status' => $code, 'body' => $json ) );
		}

		return is_array( $json ) ? $json : array();
	}
}
