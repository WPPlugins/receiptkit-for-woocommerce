<?php
/**
 * Keeps a copy of the store's print rules on its ReceiptKit account.
 *
 * Rules live in this store's options (RKWC_Rules) and that stays the source
 * of truth. Whenever they change, a copy goes to ReceiptKit
 * (PUT /api/integrations/woocommerce/rules) so the account's dashboard can
 * show them and ReceiptKit support can see how printing is set up. Nothing
 * comes back the other way.
 *
 * No customer data is sent: condition values on customer fields (billing
 * email, customer note, refund reason, custom order meta, ...) are left out
 * and only marked as hidden. See readme "External services".
 *
 * When: a change to the rules schedules a sync 30 seconds later (so a burst
 * of autosaves sends once). If WP-Cron doesn't run, the next admin page
 * load sends it instead. Already-sent rules aren't sent again; switching to
 * another ReceiptKit account sends them to that one.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rules_Sync {

	/** Cron hook for the delayed sync. */
	const HOOK = 'rkwc_sync_rules';

	/** Option holding the signature of the last rules ReceiptKit accepted. */
	const SYNCED_OPTION = 'rkwc_rules_synced';

	/** Transient that pauses admin-page fallback syncs (after one, or a failure). */
	const WAIT_TRANSIENT = 'rkwc_rules_sync_wait';

	/**
	 * Condition fields whose values are store settings, not customer data
	 * (RKWC_Rule_Catalog). Any other field's value is left out. Kept in step
	 * with SAFE_VALUE_FIELDS in ReceiptKit's src/lib/woo-print-rules.ts.
	 */
	const SAFE_VALUE_FIELDS = array(
		'event',
		'status',
		'previous_status',
		'total',
		'subtotal',
		'tax',
		'shipping_total',
		'discount_total',
		'item_count',
		'currency',
		'payment_method',
		'payment_title',
		'coupon_codes',
		'created_via',
		'billing_country',
		'shipping_country',
		'is_returning_customer',
		'item_skus',
		'item_names',
		'item_categories',
		'has_shipping',
		'refund_amount',
		'is_partial_refund',
	);

	/** Register hooks. */
	public function register() {
		// Every writer of the options (rule builder autosave, toggles, the
		// connect flow's first rule, the settings form) ends in one of these.
		add_action( 'add_option_' . RKWC_Plugin::OPTION_KEY, array( $this, 'on_change' ), 10, 0 );
		add_action( 'update_option_' . RKWC_Plugin::OPTION_KEY, array( $this, 'on_change' ), 10, 0 );
		add_action( self::HOOK, array( __CLASS__, 'sync' ) );
		// Catch-up: stores updating from an older version, a failed send, or
		// hosts where WP-Cron doesn't run.
		add_action( 'admin_init', array( $this, 'catch_up' ) );
	}

	/** The options changed: schedule a sync if the rules differ from the last one sent. */
	public function on_change() {
		if ( self::needs_sync( RKWC_Plugin::get_options() ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/**
	 * On an admin page, when the rules haven't reached ReceiptKit: hand the
	 * send to WP-Cron (spawned in the background, so no admin page or AJAX
	 * call waits on it). Only when a scheduled sync is long overdue — WP-Cron
	 * isn't running on this host — send after the page is built instead.
	 */
	public function catch_up() {
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_woocommerce' ) || get_transient( self::WAIT_TRANSIENT ) ) {
			return;
		}
		if ( ! self::needs_sync( RKWC_Plugin::get_options() ) ) {
			return;
		}
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next > time() - 5 * MINUTE_IN_SECONDS ) {
			return; // Cron will do it.
		}
		set_transient( self::WAIT_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );
		if ( $next ) {
			add_action( 'shutdown', array( __CLASS__, 'sync' ) );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK );
		spawn_cron();
	}

	/** Send the rules if ReceiptKit doesn't have this version yet. */
	public static function sync() {
		$options = RKWC_Plugin::get_options();
		if ( ! self::needs_sync( $options ) ) {
			return;
		}
		$rules  = self::payload( $options['rules'] );
		$client = new RKWC_Api_Client( $options['api_base'], $options['api_key'] );
		$result = $client->sync_rules( $rules, self::extra_fields( $options ), self::item_fields( $options ) );
		if ( is_wp_error( $result ) ) {
			// Try again from an admin page in an hour.
			set_transient( self::WAIT_TRANSIENT, 1, HOUR_IN_SECONDS );
			return;
		}
		// Autoloaded: catch_up() reads it on every admin page.
		update_option( self::SYNCED_OPTION, self::signature( $options ), true );
	}

	/**
	 * Whether these options' rules still need sending (connected, and not
	 * already sent to this account).
	 *
	 * @param array $options Plugin options (RKWC_Plugin::get_options()).
	 * @return bool
	 */
	public static function needs_sync( array $options ) {
		$key = isset( $options['api_key'] ) ? trim( (string) $options['api_key'] ) : '';
		if ( '' === $key || 0 !== strpos( $key, 'rk_' ) ) {
			return false;
		}
		return self::signature( $options ) !== get_option( self::SYNCED_OPTION, '' );
	}

	/**
	 * Fingerprint of what would be sent and where.
	 *
	 * @param array $options Plugin options.
	 * @return string
	 */
	public static function signature( array $options ) {
		$rules = isset( $options['rules'] ) && is_array( $options['rules'] ) ? $options['rules'] : array();
		return md5(
			( isset( $options['api_base'] ) ? (string) $options['api_base'] : '' ) . '|' .
			( isset( $options['api_key'] ) ? (string) $options['api_key'] : '' ) . '|' .
			wp_json_encode( self::payload( $rules ) ) . '|' .
			wp_json_encode( self::extra_fields( $options ) ) . '|' .
			wp_json_encode( self::item_fields( $options ) )
		);
	}

	/**
	 * The fields every item gets from the Line items settings (the Variant
	 * field, the Custom item fields) as names and labels, never values, so
	 * ReceiptKit's designer offers them under the item.
	 *
	 * @param array $options Plugin options.
	 * @return array List of { key, label }.
	 */
	public static function item_fields( array $options ) {
		return RKWC_Order_Mapper::item_fields(
			array(
				'fields'  => RKWC_Order_Mapper::item_field_specs( isset( $options['item_meta_keys'] ) && is_array( $options['item_meta_keys'] ) ? $options['item_meta_keys'] : array() ),
				'variant' => ! empty( $options['variant_field'] ),
			)
		);
	}

	/**
	 * The Extra order fields as template field names and labels (never
	 * values), so ReceiptKit's designer knows this store sends them and
	 * doesn't warn that it doesn't.
	 *
	 * @param array $options Plugin options.
	 * @return array List of { key, label }.
	 */
	public static function extra_fields( array $options ) {
		$keys = isset( $options['meta_keys'] ) && is_array( $options['meta_keys'] ) ? $options['meta_keys'] : array();
		return RKWC_Order_Mapper::extra_fields( $keys );
	}

	/**
	 * The rules as sent: canonical rules (RKWC_Rules), camelCase keys, and
	 * customer-field condition values left out.
	 *
	 * @param array $rules Canonical rules.
	 * @return array
	 */
	public static function payload( array $rules ) {
		$out = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$conditions = array();
			foreach ( isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ? $rule['conditions'] : array() as $c ) {
				$field = isset( $c['field'] ) ? (string) $c['field'] : '';
				$cond  = array(
					'field'    => $field,
					'operator' => isset( $c['operator'] ) ? (string) $c['operator'] : 'eq',
					'value'    => '',
				);
				if ( in_array( $field, self::SAFE_VALUE_FIELDS, true ) ) {
					$cond['value'] = isset( $c['value'] ) ? (string) $c['value'] : '';
				} else {
					$cond['redacted'] = true;
				}
				$conditions[] = $cond;
			}
			$out[] = array(
				'id'              => isset( $rule['id'] ) ? (string) $rule['id'] : '',
				'name'            => isset( $rule['name'] ) ? (string) $rule['name'] : '',
				'enabled'         => ! empty( $rule['enabled'] ),
				'event'           => isset( $rule['event'] ) ? (string) $rule['event'] : '',
				'status'          => isset( $rule['status'] ) ? (string) $rule['status'] : '',
				'match'           => isset( $rule['match'] ) ? (string) $rule['match'] : 'all',
				'conditions'      => $conditions,
				'bridgeId'        => isset( $rule['bridge_id'] ) ? (string) $rule['bridge_id'] : '',
				'printerEndpoint' => isset( $rule['printer_endpoint'] ) ? (string) $rule['printer_endpoint'] : '',
				'templateId'      => isset( $rule['template_id'] ) ? (string) $rule['template_id'] : '',
				'drawer'          => isset( $rule['drawer'] ) ? (string) $rule['drawer'] : 'NONE',
				'copies'          => isset( $rule['copies'] ) ? (int) $rule['copies'] : 1,
				'runOnce'         => ! isset( $rule['run_once'] ) || ! empty( $rule['run_once'] ),
				'allowManual'     => ! empty( $rule['allow_manual'] ),
			);
		}
		return $out;
	}
}
