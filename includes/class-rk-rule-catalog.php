<?php
/**
 * The condition field catalog + operator metadata + recipe presets.
 *
 * This is the human-facing vocabulary of the rule builder: which order-data
 * fields a merchant can test, which operators each field type allows, the hints
 * shown under a field, and one-click "recipe" presets that seed a whole rule.
 *
 * It is a static catalog (no order data), shipped to the browser via
 * wp_localize_script so the builder renders instantly. Field ids match the keys
 * produced by RKWC_Rule_Context so a saved condition evaluates against the same
 * name it was built with.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rule_Catalog {

	/**
	 * Operator metadata: key => { label, types }. `types` lists which field types
	 * offer the operator.
	 *
	 * @return array
	 */
	public static function operators() {
		return array(
			'eq'           => array( 'label' => __( 'is', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number', 'text', 'status', 'event', 'boolean' ) ),
			'neq'          => array( 'label' => __( 'is not', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number', 'text', 'status', 'event', 'boolean' ) ),
			'gt'           => array( 'label' => __( 'is greater than', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number' ) ),
			'gte'          => array( 'label' => __( 'is greater than or equal to', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number' ) ),
			'lt'           => array( 'label' => __( 'is less than', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number' ) ),
			'lte'          => array( 'label' => __( 'is less than or equal to', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number' ) ),
			'contains'     => array( 'label' => __( 'contains', 'receiptkit-for-woocommerce' ), 'types' => array( 'text', 'list' ) ),
			'not_contains' => array( 'label' => __( 'does not contain', 'receiptkit-for-woocommerce' ), 'types' => array( 'text', 'list' ) ),
			'starts_with'  => array( 'label' => __( 'starts with', 'receiptkit-for-woocommerce' ), 'types' => array( 'text' ) ),
			'ends_with'    => array( 'label' => __( 'ends with', 'receiptkit-for-woocommerce' ), 'types' => array( 'text' ) ),
			'is_empty'     => array( 'label' => __( 'is empty', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number', 'text', 'list' ) ),
			'is_not_empty' => array( 'label' => __( 'is not empty', 'receiptkit-for-woocommerce' ), 'types' => array( 'money', 'number', 'text', 'list' ) ),
		);
	}

	/**
	 * The field catalog, grouped for the picker.
	 *
	 * @return array List of groups: { group, fields: [ { id, label, type, hint, example, options? } ] }.
	 */
	public static function fields() {
		$yes_no = array(
			array( 'value' => 'yes', 'label' => __( 'Yes', 'receiptkit-for-woocommerce' ) ),
			array( 'value' => 'no', 'label' => __( 'No', 'receiptkit-for-woocommerce' ) ),
		);

		$groups = array(
			array(
				'group'  => __( 'Event', 'receiptkit-for-woocommerce' ),
				'fields' => array(
					array( 'id' => 'event', 'label' => __( 'Event', 'receiptkit-for-woocommerce' ), 'type' => 'event', 'hint' => __( 'Which lifecycle event fired. Use “is refund” for a refund receipt.', 'receiptkit-for-woocommerce' ), 'options' => self::event_options() ),
					array( 'id' => 'status', 'label' => __( 'Order status', 'receiptkit-for-woocommerce' ), 'type' => 'status', 'hint' => __( 'The order’s current status.', 'receiptkit-for-woocommerce' ), 'options' => self::status_options() ),
					array( 'id' => 'previous_status', 'label' => __( 'Previous status', 'receiptkit-for-woocommerce' ), 'type' => 'status', 'hint' => __( 'The status the order moved from.', 'receiptkit-for-woocommerce' ), 'options' => self::status_options() ),
				),
			),
			array(
				'group'  => __( 'Order', 'receiptkit-for-woocommerce' ),
				'fields' => array(
					array( 'id' => 'total', 'label' => __( 'Order total', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'The grand total, incl. tax & shipping.', 'receiptkit-for-woocommerce' ), 'example' => '100' ),
					array( 'id' => 'subtotal', 'label' => __( 'Subtotal', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'Line-item total before tax/shipping.', 'receiptkit-for-woocommerce' ), 'example' => '50' ),
					array( 'id' => 'tax', 'label' => __( 'Tax', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'Total tax on the order.', 'receiptkit-for-woocommerce' ), 'example' => '0' ),
					array( 'id' => 'shipping_total', 'label' => __( 'Shipping cost', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'Total shipping charged.', 'receiptkit-for-woocommerce' ), 'example' => '0' ),
					array( 'id' => 'discount_total', 'label' => __( 'Discount', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'Total discount applied.', 'receiptkit-for-woocommerce' ), 'example' => '0' ),
					array( 'id' => 'item_count', 'label' => __( 'Item count', 'receiptkit-for-woocommerce' ), 'type' => 'number', 'hint' => __( 'Number of items in the order.', 'receiptkit-for-woocommerce' ), 'example' => '3' ),
					array( 'id' => 'currency', 'label' => __( 'Currency', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'ISO currency code, e.g. USD.', 'receiptkit-for-woocommerce' ), 'example' => 'USD' ),
					array( 'id' => 'payment_method', 'label' => __( 'Payment method (id)', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'Gateway id, e.g. bacs, cod, stripe.', 'receiptkit-for-woocommerce' ), 'example' => 'cod' ),
					array( 'id' => 'payment_title', 'label' => __( 'Payment method (name)', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'The customer-facing gateway title.', 'receiptkit-for-woocommerce' ), 'example' => 'Cash on delivery' ),
					array( 'id' => 'coupon_codes', 'label' => __( 'Coupon codes', 'receiptkit-for-woocommerce' ), 'type' => 'list', 'hint' => __( 'Coupons used on the order.', 'receiptkit-for-woocommerce' ), 'example' => 'WHOLESALE' ),
					array( 'id' => 'created_via', 'label' => __( 'Created via', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'How the order was created, e.g. checkout, admin, rest-api.', 'receiptkit-for-woocommerce' ), 'example' => 'checkout' ),
				),
			),
			array(
				'group'  => __( 'Customer', 'receiptkit-for-woocommerce' ),
				'fields' => array(
					array( 'id' => 'billing_email', 'label' => __( 'Billing email', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'The customer’s billing email.', 'receiptkit-for-woocommerce' ), 'example' => '@example.com' ),
					array( 'id' => 'billing_country', 'label' => __( 'Billing country', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'Two-letter country code, e.g. US.', 'receiptkit-for-woocommerce' ), 'example' => 'US' ),
					array( 'id' => 'shipping_country', 'label' => __( 'Shipping country', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'Two-letter country code, e.g. US.', 'receiptkit-for-woocommerce' ), 'example' => 'US' ),
					array( 'id' => 'is_returning_customer', 'label' => __( 'Returning customer', 'receiptkit-for-woocommerce' ), 'type' => 'boolean', 'hint' => __( 'Has the customer ordered before?', 'receiptkit-for-woocommerce' ), 'options' => $yes_no ),
					array( 'id' => 'customer_note', 'label' => __( 'Customer note', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'The note left at checkout.', 'receiptkit-for-woocommerce' ), 'example' => 'gift' ),
				),
			),
			array(
				'group'  => __( 'Items', 'receiptkit-for-woocommerce' ),
				'fields' => array(
					array( 'id' => 'item_skus', 'label' => __( 'Item SKUs', 'receiptkit-for-woocommerce' ), 'type' => 'list', 'hint' => __( 'SKUs of products in the order.', 'receiptkit-for-woocommerce' ), 'example' => 'SKU-001' ),
					array( 'id' => 'item_names', 'label' => __( 'Item names', 'receiptkit-for-woocommerce' ), 'type' => 'list', 'hint' => __( 'Product names in the order.', 'receiptkit-for-woocommerce' ), 'example' => 'Gift Card' ),
					array( 'id' => 'item_categories', 'label' => __( 'Item categories', 'receiptkit-for-woocommerce' ), 'type' => 'list', 'hint' => __( 'Product categories in the order.', 'receiptkit-for-woocommerce' ), 'example' => 'Food' ),
					array( 'id' => 'has_shipping', 'label' => __( 'Needs shipping', 'receiptkit-for-woocommerce' ), 'type' => 'boolean', 'hint' => __( 'Does the order have a shipping method/cost?', 'receiptkit-for-woocommerce' ), 'options' => $yes_no ),
				),
			),
			array(
				'group'  => __( 'Refund', 'receiptkit-for-woocommerce' ),
				'fields' => array(
					array( 'id' => 'refund_amount', 'label' => __( 'Refund amount', 'receiptkit-for-woocommerce' ), 'type' => 'money', 'hint' => __( 'Amount refunded. Only set on refund events — try “is greater than 0”.', 'receiptkit-for-woocommerce' ), 'example' => '0' ),
					array( 'id' => 'refund_reason', 'label' => __( 'Refund reason', 'receiptkit-for-woocommerce' ), 'type' => 'text', 'hint' => __( 'The reason entered for the refund.', 'receiptkit-for-woocommerce' ), 'example' => 'damaged' ),
					array( 'id' => 'is_partial_refund', 'label' => __( 'Partial refund', 'receiptkit-for-woocommerce' ), 'type' => 'boolean', 'hint' => __( 'Is this a partial (not full) refund?', 'receiptkit-for-woocommerce' ), 'options' => $yes_no ),
				),
			),
		);

		// Integration groups appear only when the third-party plugin is active.
		$orderable = RKWC_Integration_Orderable::catalog_group();
		if ( $orderable ) {
			$groups[] = $orderable;
		}

		return $groups;
	}

	/**
	 * One-click recipe presets. Each seeds a rule (JS assigns ids and fills in the
	 * print action's template/printer). Actions are left empty on purpose.
	 *
	 * @return array
	 */
	public static function recipes() {
		$recipes = array(
			array(
				'id'          => 'refund_receipt',
				'label'       => __( 'Refund receipt', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a refund slip whenever an order is refunded (full or partial).', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Refund receipt', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'refunded',
					'match'      => 'all',
					'conditions' => array(),
				),
			),
			array(
				'id'          => 'order_receipt',
				'label'       => __( 'Order receipt', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a receipt when an order reaches Processing.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Order receipt', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(),
				),
			),
			array(
				'id'          => 'packing_slip',
				'label'       => __( 'Packing slip', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a warehouse packing slip when a shippable order is ready to fulfil (reaches Processing and needs shipping). Skips virtual/pickup orders. Pair it with the "WooCommerce Order – Packing Slip" template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Packing slip', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'has_shipping', 'operator' => 'eq', 'value' => 'yes' ),
					),
				),
			),
			array(
				'id'          => 'high_value',
				'label'       => __( 'High-value order copy', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print an extra copy for orders over a threshold.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'High-value order', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'total', 'operator' => 'gte', 'value' => '500' ),
					),
				),
			),
			array(
				'id'          => 'wholesale',
				'label'       => __( 'Wholesale / B2B copy', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print when paid by bank transfer or a wholesale coupon is used.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Wholesale copy', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'any',
					'conditions' => array(
						array( 'field' => 'payment_method', 'operator' => 'eq', 'value' => 'bacs' ),
						array( 'field' => 'coupon_codes', 'operator' => 'contains', 'value' => 'WHOLESALE' ),
					),
				),
			),
			array(
				'id'          => 'pickup_ticket',
				'label'       => __( 'In-store pickup ticket', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a ticket for orders with no shipping (local pickup).', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Pickup ticket', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'has_shipping', 'operator' => 'eq', 'value' => 'no' ),
					),
				),
			),
			array(
				'id'          => 'cancellation',
				'label'       => __( 'Cancellation slip', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a slip when an order is cancelled.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Cancellation slip', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'cancelled',
					'match'      => 'all',
					'conditions' => array(),
				),
			),
		);

		// Integration recipes appear only when the third-party plugin is active.
		return array_merge( $recipes, RKWC_Integration_Orderable::recipes() );
	}

	/**
	 * Order-status options (bare keys, no "wc-"), for status-typed value pickers
	 * and the When → status selector.
	 *
	 * @return array List of { value, label }.
	 */
	public static function status_options() {
		$out = array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$out[] = array(
					'value' => preg_replace( '/^wc-/', '', $key ),
					'label' => $label,
				);
			}
		}
		return $out;
	}

	/**
	 * Wake-event options for the When selector and the `event` field.
	 *
	 * @return array
	 */
	public static function event_options() {
		return array(
			array( 'value' => 'status_changed', 'label' => __( 'Order status changes', 'receiptkit-for-woocommerce' ) ),
			array( 'value' => 'refunded', 'label' => __( 'Order is refunded', 'receiptkit-for-woocommerce' ) ),
			array( 'value' => 'created', 'label' => __( 'New order is placed', 'receiptkit-for-woocommerce' ) ),
			array( 'value' => 'manual', 'label' => __( 'Manually (order action)', 'receiptkit-for-woocommerce' ) ),
		);
	}

	/**
	 * The whole catalog shaped for the browser.
	 *
	 * @return array
	 */
	public static function to_js() {
		return array(
			'fields'    => self::fields(),
			'operators' => self::operators(),
			'recipes'   => self::recipes(),
			'events'    => self::event_options(),
			'statuses'  => self::status_options(),
			'drawers'   => array(
				array( 'value' => 'NONE', 'label' => __( 'Do not open', 'receiptkit-for-woocommerce' ) ),
				array( 'value' => 'START', 'label' => __( 'Open before printing', 'receiptkit-for-woocommerce' ) ),
				array( 'value' => 'END', 'label' => __( 'Open after printing', 'receiptkit-for-woocommerce' ) ),
				array( 'value' => 'BOTH', 'label' => __( 'Open before and after', 'receiptkit-for-woocommerce' ) ),
			),
		);
	}
}
