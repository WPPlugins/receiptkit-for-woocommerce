<?php
/**
 * Print-rule schema, defaults and sanitization.
 *
 * A "rule" is a When / If / Then automation that prints to ONE destination:
 *   - when:  the WooCommerce event that wakes it (event + optional status)
 *   - if:    zero or more conditions ({ field, operator, value }) combined AND/OR
 *   - then:  a single print destination (bridge → printer → template, drawer, copies)
 *
 * One rule = one printer. To print the same order to a second printer (e.g. a
 * kitchen ticket alongside the counter receipt), add a second rule on the same
 * event. This class is the single source of truth for a rule's shape: the engine,
 * the settings UI and the AJAX save endpoint all round-trip rules through
 * sanitize_rules() so a malformed payload can never reach the print path.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rules {

	/** Wake events a rule can listen on. */
	const EVENTS = array( 'status_changed', 'refunded', 'created', 'manual' );

	/** Valid cash-drawer modes (mirrors the API client). */
	const DRAWERS = array( 'NONE', 'START', 'END', 'BOTH' );

	/** Bounds on a hostile payload. */
	const MAX_RULES      = 50;
	const MAX_CONDITIONS = 25;
	const MAX_COPIES     = 20;

	/**
	 * Return the sanitized rules array from a stored options blob.
	 *
	 * @param array $stored Raw stored option array.
	 * @return array List of canonical rules.
	 */
	public static function from_options( array $stored ) {
		if ( isset( $stored['rules'] ) && is_array( $stored['rules'] ) ) {
			return self::sanitize_rules( $stored['rules'] );
		}
		return array();
	}

	/**
	 * A blank canonical rule with sensible defaults.
	 *
	 * @return array
	 */
	public static function default_rule() {
		return array(
			'id'               => self::generate_id(),
			'name'             => __( 'Untitled rule', 'receiptkit-for-woocommerce' ),
			'enabled'          => false,
			'event'            => 'status_changed',
			'status'           => 'processing',
			'match'            => 'all',
			'conditions'       => array(),
			'bridge_id'        => '',
			'printer_endpoint' => '',
			'template_id'      => '',
			'drawer'           => 'NONE',
			'copies'           => 1,
			'run_once'         => true,
			// On by default: merchants expect a manual reprint entry in the
			// order screen's Print actions without discovering a toggle first.
			'allow_manual'     => true,
		);
	}

	/**
	 * Generate a stable, collision-resistant rule/condition id.
	 *
	 * @param string $prefix Short prefix.
	 * @return string
	 */
	public static function generate_id( $prefix = 'rule' ) {
		return $prefix . '_' . substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 10 );
	}

	/**
	 * Sanitize a list of rules from any (possibly hostile) source into canonical
	 * shape. Unknown keys are dropped; out-of-range values are clamped.
	 *
	 * @param mixed $raw Raw rules (array of arrays, or JSON-decoded input).
	 * @return array
	 */
	public static function sanitize_rules( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_RULES ) as $raw_rule ) {
			if ( ! is_array( $raw_rule ) ) {
				continue;
			}
			$out[] = self::sanitize_rule( $raw_rule );
		}
		return $out;
	}

	/**
	 * Sanitize a single rule, including its flat print destination.
	 *
	 * @param array $r Raw rule.
	 * @return array
	 */
	public static function sanitize_rule( array $r ) {
		$id = isset( $r['id'] ) ? preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $r['id'] ) : '';
		if ( '' === $id ) {
			$id = self::generate_id();
		}

		$event = isset( $r['event'] ) ? sanitize_key( $r['event'] ) : 'status_changed';
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			$event = 'status_changed';
		}

		// Status is stored without the "wc-" prefix (e.g. "processing").
		$status = isset( $r['status'] ) ? sanitize_key( $r['status'] ) : 'processing';

		$match = ( isset( $r['match'] ) && 'any' === $r['match'] ) ? 'any' : 'all';

		$conditions = array();
		if ( isset( $r['conditions'] ) && is_array( $r['conditions'] ) ) {
			foreach ( array_slice( $r['conditions'], 0, self::MAX_CONDITIONS ) as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$field = isset( $c['field'] ) ? sanitize_text_field( (string) $c['field'] ) : '';
				if ( '' === $field ) {
					continue; // A condition with no field is meaningless — drop it.
				}
				$conditions[] = array(
					'field'    => $field,
					'operator' => isset( $c['operator'] ) ? sanitize_key( $c['operator'] ) : 'eq',
					// Value is compared, never rendered as HTML; keep it as a plain string.
					'value'    => isset( $c['value'] ) ? sanitize_text_field( (string) $c['value'] ) : '',
				);
			}
		}

		$drawer = isset( $r['drawer'] ) ? strtoupper( sanitize_key( $r['drawer'] ) ) : 'NONE';
		if ( ! in_array( $drawer, self::DRAWERS, true ) ) {
			$drawer = 'NONE';
		}

		$copies = isset( $r['copies'] ) ? (int) $r['copies'] : 1;
		if ( $copies < 1 ) {
			$copies = 1;
		} elseif ( $copies > self::MAX_COPIES ) {
			$copies = self::MAX_COPIES;
		}

		$name = isset( $r['name'] ) ? sanitize_text_field( (string) $r['name'] ) : '';
		if ( '' === $name ) {
			$name = __( 'Untitled rule', 'receiptkit-for-woocommerce' );
		}

		return array(
			'id'               => $id,
			'name'             => $name,
			'enabled'          => ! empty( $r['enabled'] ),
			'event'            => $event,
			'status'           => '' !== $status ? $status : 'processing',
			'match'            => $match,
			'conditions'       => $conditions,
			'bridge_id'        => isset( $r['bridge_id'] ) ? sanitize_text_field( (string) $r['bridge_id'] ) : '',
			'printer_endpoint' => isset( $r['printer_endpoint'] ) ? sanitize_text_field( (string) $r['printer_endpoint'] ) : '',
			'template_id'      => isset( $r['template_id'] ) ? sanitize_text_field( (string) $r['template_id'] ) : '',
			'drawer'           => $drawer,
			'copies'           => $copies,
			'run_once'         => ! isset( $r['run_once'] ) || ! empty( $r['run_once'] ),
			'allow_manual'     => ! empty( $r['allow_manual'] ),
		);
	}

	/**
	 * Whether a rule is complete enough to actually print (has a printer + template).
	 *
	 * @param array $rule Rule.
	 * @return bool
	 */
	public static function rule_is_printable( array $rule ) {
		return ! empty( $rule['template_id'] ) && ! empty( $rule['printer_endpoint'] );
	}
}
