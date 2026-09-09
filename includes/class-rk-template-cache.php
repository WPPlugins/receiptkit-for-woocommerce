<?php
/**
 * Local cache of template JSON for browser printing.
 *
 * Browser printing renders the receipt in the merchant's browser, which needs
 * the template definition (elements, settings, properties). Rather than call
 * ReceiptKit on every print, the published template JSON is cached in a single
 * option keyed by template id and revalidated hourly. If ReceiptKit cannot be
 * reached, the stale copy is served so receipts keep printing.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Template_Cache {

	/** Option holding the cache: template id => { template, fetched_at }. */
	const OPTION_KEY = 'rkwc_template_cache';

	/** Seconds before a cached template is refetched. */
	const TTL = HOUR_IN_SECONDS;

	/** Upper bound on cached templates, to keep the option small. */
	const MAX_ENTRIES = 50;

	/** @var RKWC_Api_Client */
	private $client;

	/**
	 * @param RKWC_Api_Client $client Authenticated API client.
	 */
	public function __construct( RKWC_Api_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Get a template's JSON, from cache when fresh, otherwise from ReceiptKit.
	 * Falls back to the stale cached copy when the fetch fails.
	 *
	 * @param string $template_id Template UUID.
	 * @return array|WP_Error Template array (id, name, settings, elements, properties) or error.
	 */
	public function get( $template_id ) {
		$template_id = sanitize_text_field( (string) $template_id );
		if ( '' === $template_id ) {
			return new WP_Error( 'rkwc_no_template', __( 'No template selected.', 'receiptkit-for-woocommerce' ) );
		}

		$all   = self::all();
		$entry = isset( $all[ $template_id ] ) && is_array( $all[ $template_id ] ) ? $all[ $template_id ] : null;
		$fresh = $entry && isset( $entry['fetched_at'] ) && ( time() - (int) $entry['fetched_at'] ) < self::TTL;

		if ( $fresh && ! empty( $entry['template'] ) && is_array( $entry['template'] ) ) {
			return $entry['template'];
		}

		$template = $this->client->get_template( $template_id );

		if ( is_wp_error( $template ) ) {
			if ( $entry && ! empty( $entry['template'] ) && is_array( $entry['template'] ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'ReceiptKit: serving stale template ' . $template_id . ' — ' . $template->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				return $entry['template'];
			}
			return $template;
		}

		if ( empty( $template['elements'] ) || ! is_array( $template['elements'] ) ) {
			return new WP_Error( 'rkwc_bad_template', __( 'ReceiptKit returned an unexpected template payload.', 'receiptkit-for-woocommerce' ) );
		}

		$this->put( $template_id, $template );
		return $template;
	}

	/**
	 * Store a fetched template.
	 *
	 * @param string $template_id Template UUID.
	 * @param array  $template    Template payload.
	 */
	private function put( $template_id, array $template ) {
		$all = self::all();

		// Keep only what rendering needs — never persist unexpected extras.
		$all[ $template_id ] = array(
			'template'   => array(
				'id'         => isset( $template['id'] ) ? (string) $template['id'] : $template_id,
				'name'       => isset( $template['name'] ) ? (string) $template['name'] : '',
				'updated_at' => isset( $template['updated_at'] ) ? (string) $template['updated_at'] : '',
				'settings'   => isset( $template['settings'] ) && is_array( $template['settings'] ) ? $template['settings'] : array(),
				'elements'   => $template['elements'],
				'properties' => isset( $template['properties'] ) && is_array( $template['properties'] ) ? $template['properties'] : array(),
			),
			'fetched_at' => time(),
		);

		// Evict the oldest entries beyond the cap.
		if ( count( $all ) > self::MAX_ENTRIES ) {
			uasort(
				$all,
				static function ( $a, $b ) {
					return (int) $b['fetched_at'] - (int) $a['fetched_at'];
				}
			);
			$all = array_slice( $all, 0, self::MAX_ENTRIES, true );
		}

		update_option( self::OPTION_KEY, $all, false );
	}

	/**
	 * The whole cache map.
	 *
	 * @return array
	 */
	private static function all() {
		$all = get_option( self::OPTION_KEY, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Drop every cached template (on Connect/Refresh and on key change).
	 */
	public static function clear() {
		delete_option( self::OPTION_KEY );
	}
}
