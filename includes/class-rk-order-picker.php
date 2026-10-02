<?php
/**
 * Order lookups for the Templates tab's "Show with: An order" picker: find an
 * order by the number the owner sees, or list the most recent orders.
 *
 * Read-only and local: nothing here talks to ReceiptKit. Orders are read only
 * through WooCommerce's order API (wc_get_orders / wc_get_order + WC_Order
 * getters), so both post storage and HPOS work.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Order_Picker {

	/** AJAX action (and nonce action) for the picker's lookups. */
	const ACTION = 'rkwc_order_picker';

	/** How many recent orders a number lookup looks through before trying the id. */
	const SCAN_LIMIT = 200;

	/** Rows in the "recent orders" list. */
	const RECENT_LIMIT = 20;

	/**
	 * Wire up hooks.
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax_orders' ) );
	}

	/**
	 * Nonce for the picker's AJAX calls (passed to receipt-preview.js).
	 *
	 * @return string
	 */
	public static function nonce() {
		return wp_create_nonce( self::ACTION );
	}

	/**
	 * AJAX: mode=number (one order by its number) | recent (latest orders).
	 * Capability + nonce checked first.
	 */
	public function ajax_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_ajax_referer() above.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'recent';

		if ( 'number' === $mode ) {
			$number = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '';
			$order  = $this->find_by_number( $number );
			if ( ! $order ) {
				wp_send_json_error(
					array(
						/* translators: %s: order number the owner typed. */
						'message' => sprintf( __( 'No order #%s found.', 'receiptkit-for-woocommerce' ), ltrim( $number, '#' ) ),
					)
				);
			}
			wp_send_json_success( array( 'orders' => array( self::summary( $order ) ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$rows = array();
		foreach ( $this->recent_orders( self::RECENT_LIMIT ) as $order ) {
			$rows[] = self::summary( $order );
		}
		wp_send_json_success( array( 'orders' => $rows ) );
	}

	/**
	 * A real (non-refund) order by id.
	 *
	 * @param int $id Order id.
	 * @return WC_Order|null
	 */
	private static function get_order( $id ) {
		$order = wc_get_order( $id );
		return ( $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ) ? $order : null;
	}

	/**
	 * Order statuses worth previewing (paid or at least placed; not drafts,
	 * failed or cancelled checkouts).
	 *
	 * @return string[]
	 */
	private static function statuses() {
		return array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' );
	}

	/**
	 * The store's most recent orders, newest first.
	 *
	 * @param int $limit How many.
	 * @return WC_Order[]
	 */
	private function recent_orders( $limit ) {
		$orders = wc_get_orders(
			array(
				'limit'   => $limit,
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
				'status'  => self::statuses(),
				'return'  => 'objects',
			)
		);
		return array_values(
			array_filter(
				(array) $orders,
				static function ( $o ) {
					return $o instanceof WC_Order && ! $o instanceof WC_Order_Refund;
				}
			)
		);
	}

	/**
	 * Find an order by the number the owner sees (which a sequential-numbers
	 * plugin may make differ from the id).
	 *
	 * @param string $number Typed order number ("1042" or "#1042").
	 * @return WC_Order|null
	 */
	private function find_by_number( $number ) {
		$number = trim( ltrim( trim( (string) $number ), '#' ) );
		if ( '' === $number ) {
			return null;
		}
		foreach ( $this->recent_orders( self::SCAN_LIMIT ) as $order ) {
			if ( (string) $order->get_order_number() === $number ) {
				return $order;
			}
		}
		if ( ctype_digit( $number ) ) {
			$order = self::get_order( (int) $number );
			if ( $order && in_array( 'wc-' . $order->get_status(), self::statuses(), true ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * One row for the picker.
	 *
	 * @param WC_Order $order The order.
	 * @return array{id:int, number:string, date:string, total:string, status:string}
	 */
	private static function summary( WC_Order $order ) {
		$created = $order->get_date_created();
		return array(
			'id'     => $order->get_id(),
			'number' => (string) $order->get_order_number(),
			'date'   => $created ? wc_format_datetime( $created ) : '',
			'total'  => RKWC_Order_Mapper::money_text( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ),
			'status' => wc_get_order_status_name( $order->get_status() ),
		);
	}
}
