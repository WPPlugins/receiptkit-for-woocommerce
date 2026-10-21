<?php
/**
 * Per-order print log.
 *
 * A compact history of every print attempt for an order — bridge prints from
 * rules and browser prints from the order screen — stored as order meta so it
 * survives plugin updates and shows in the order's ReceiptKit meta box.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Print_Log {

	/** Order meta key. Preserved on uninstall like _rkwc_printed. */
	const META_KEY = '_rkwc_print_log';

	/** Maximum entries kept per order (oldest are dropped). */
	const MAX_ENTRIES = 50;

	/**
	 * Append an entry to an order's log and save the order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $entry {
	 *     @type string $mode             'bridge' or 'browser'.
	 *     @type string $template_id      Template UUID.
	 *     @type string $template_name    Template display name.
	 *     @type string $rule_id          Optional rule id.
	 *     @type string $rule_name        Optional rule name.
	 *     @type bool   $ok               Whether the print succeeded.
	 *     @type string $error            Optional error message.
	 *     @type string $printer_endpoint Optional printer endpoint (bridge prints).
	 *     @type int    $refund_id        Optional refund id.
	 *     @type string $job_token        Bridge prints (1.10+): ReceiptKit's job token.
	 *     @type string $state            Bridge prints (1.10+): sent | retrying | printed | failed (RKWC_Print_Delivery).
	 *     @type string $reason           Why it didn't print (bridge_offline, queue_expired, not_confirmed, …).
	 *     @type bool   $noted            An order note already says it didn't print.
	 * }
	 */
	public static function append( WC_Order $order, array $entry ) {
		$log = self::entries( $order );

		$clean = array(
			'ts'            => time(),
			'mode'          => ( isset( $entry['mode'] ) && 'browser' === $entry['mode'] ) ? 'browser' : 'bridge',
			'template_id'   => isset( $entry['template_id'] ) ? sanitize_text_field( (string) $entry['template_id'] ) : '',
			'template_name' => isset( $entry['template_name'] ) ? sanitize_text_field( (string) $entry['template_name'] ) : '',
			'user_id'       => get_current_user_id(),
			'ok'            => ! empty( $entry['ok'] ),
		);
		if ( ! empty( $entry['rule_id'] ) ) {
			$clean['rule_id']   = sanitize_text_field( (string) $entry['rule_id'] );
			$clean['rule_name'] = isset( $entry['rule_name'] ) ? sanitize_text_field( (string) $entry['rule_name'] ) : '';
		}
		if ( ! empty( $entry['error'] ) ) {
			$clean['error'] = sanitize_text_field( (string) $entry['error'] );
		}
		if ( ! empty( $entry['printer_endpoint'] ) ) {
			$clean['printer_endpoint'] = sanitize_text_field( (string) $entry['printer_endpoint'] );
		}
		if ( ! empty( $entry['refund_id'] ) ) {
			$clean['refund_id'] = (int) $entry['refund_id'];
		}
		foreach ( array( 'job_token', 'state', 'reason' ) as $key ) {
			if ( ! empty( $entry[ $key ] ) ) {
				$clean[ $key ] = sanitize_text_field( (string) $entry[ $key ] );
			}
		}
		if ( ! empty( $entry['noted'] ) ) {
			$clean['noted'] = true;
		}

		$log[] = $clean;
		self::replace( $order, $log );
	}

	/**
	 * Save the whole log (entries as entries() returns them), capped.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $entries Entries, oldest first.
	 */
	public static function replace( WC_Order $order, array $entries ) {
		$log = array_values( $entries );
		if ( count( $log ) > self::MAX_ENTRIES ) {
			$log = array_slice( $log, -self::MAX_ENTRIES );
		}

		$order->update_meta_data( self::META_KEY, $log );
		$order->save();
	}

	/**
	 * The order's log, oldest first.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function entries( WC_Order $order ) {
		$log = $order->get_meta( self::META_KEY );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	/**
	 * The order's log, newest first, capped.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $limit Max entries.
	 * @return array
	 */
	public static function recent( WC_Order $order, $limit = 10 ) {
		return array_slice( array_reverse( self::entries( $order ) ), 0, max( 1, (int) $limit ) );
	}
}
