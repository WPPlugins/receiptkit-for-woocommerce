<?php
/**
 * Orderable integration.
 *
 * Orderable (wordpress.org/plugins/orderable) is a restaurant ordering plugin
 * built on WooCommerce. Its orders are ordinary WooCommerce orders, so this
 * plugin already prints them; what Orderable adds is order meta for the
 * service type (delivery/pickup/table), the requested date and time slot, the
 * fulfilment location, and (Pro) the table number and a checkout tip.
 *
 * When Orderable is active this class, with zero configuration:
 *  - adds those values to every print payload as first-class template fields
 *    (`serviceType`, `serviceDate`, `serviceTime`, `serviceDateTime`,
 *    `locationName`, `tableNumber`, `tip`) so the "Orderable" starter
 *    templates in the gallery print correctly out of the box;
 *  - exposes `orderable_service_type` / `orderable_location` / `orderable_asap`
 *    to the rule builder so a rule can print a delivery ticket only for
 *    delivery orders, a table ticket only for table orders, and so on;
 *  - adds one-click "Orderable" recipes to the rule builder.
 *
 * Everything reads through WC_Order CRUD getters (HPOS-safe). Nothing here
 * runs unless Orderable is loaded, and nothing depends on Orderable Pro.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Integration_Orderable {

	/** Orderable order meta keys (verified against Orderable 1.21.1). */
	const META_SERVICE_TYPE = '_orderable_service_type';
	const META_DATE         = 'orderable_order_date';
	const META_TIME         = 'orderable_order_time';
	const META_TIMESTAMP    = '_orderable_order_timestamp';
	const META_LOCATION     = '_orderable_location_name';

	/**
	 * Is Orderable loaded on this site?
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'Orderable', false );
	}

	/**
	 * Hook in. Safe to call unconditionally; the filters bail when Orderable
	 * is not present so a merchant who deactivates Orderable loses nothing.
	 */
	public static function register() {
		add_filter( 'rkwc_order_data', array( __CLASS__, 'add_template_fields' ), 10, 2 );
		add_filter( 'rkwc_rule_context', array( __CLASS__, 'add_rule_context' ), 10, 2 );
	}

	/**
	 * Add Orderable fields to the print payload.
	 *
	 * @param array    $data  Mapped order data.
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function add_template_fields( array $data, $order ) {
		if ( ! self::is_active() || ! $order instanceof WC_Order ) {
			return $data;
		}
		$fields = self::fields( $order );

		// The tip is stored as a fee line, so the mapper's `fees` total includes
		// it. Templates that print both "Fees" and "Tip" would double it — take
		// the tip back out of `fees` (blank when nothing else is left).
		if ( '' !== $fields['tip'] ) {
			$other = 0.0;
			foreach ( $order->get_fees() as $fee ) {
				$name = is_callable( array( $fee, 'get_name' ) ) ? (string) $fee->get_name() : '';
				if ( '' === $name || false === stripos( $name, 'tip' ) ) {
					$other += (float) $fee->get_total();
				}
			}
			$data['fees'] = abs( $other ) > 0.005
				? RKWC_Order_Mapper::money_text( wc_price( $other, array( 'currency' => $order->get_currency() ) ) )
				: '';
			$data['feesAmount'] = round( $other, wc_get_price_decimals() );
		}

		return array_merge( $data, $fields );
	}

	/**
	 * Add Orderable facts to the rule-evaluation context.
	 *
	 * @param array    $context Flat facts.
	 * @param WC_Order $order   The order.
	 * @return array
	 */
	public static function add_rule_context( array $context, $order ) {
		if ( ! self::is_active() || ! $order instanceof WC_Order ) {
			return $context;
		}
		$type = self::service_type_key( $order );
		$date = (string) $order->get_meta( self::META_DATE );

		$context['orderable_service_type'] = $type;
		$context['orderable_location']     = (string) $order->get_meta( self::META_LOCATION );
		$context['orderable_asap']         = ( '' !== $date && '' === (string) $order->get_meta( self::META_TIME ) && '' === (string) $order->get_meta( self::META_TIMESTAMP ) ) ? 'yes' : 'no';
		return $context;
	}

	/**
	 * The Orderable template fields for an order. Blank strings when a value
	 * is absent so "hide if empty" template elements stay clean.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function fields( WC_Order $order ) {
		$type_key = self::service_type_key( $order );
		$date     = trim( (string) $order->get_meta( self::META_DATE ) );
		$time     = trim( (string) $order->get_meta( self::META_TIME ) );

		$date_time = trim( $date . ( '' !== $time ? ' ' . $time : '' ) );

		return array(
			'serviceType'     => self::service_type_label( $type_key ),
			'serviceTypeKey'  => $type_key,
			'serviceDate'     => $date,
			'serviceTime'     => $time,
			'serviceDateTime' => $date_time,
			'locationName'    => trim( (string) $order->get_meta( self::META_LOCATION ) ),
			'tableNumber'     => self::table_number( $order ),
			'tip'             => self::tip( $order ),
			'tipAmount'       => self::tip_amount( $order ),
			// Orderable's receipts show "Total items: N" (total quantity).
			'itemCount'       => (string) (int) $order->get_item_count(),
		);
	}

	/**
	 * Raw service type: "delivery", "pickup", "table" or "".
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private static function service_type_key( WC_Order $order ) {
		return strtolower( trim( (string) $order->get_meta( self::META_SERVICE_TYPE ) ) );
	}

	/**
	 * Human label for a service type, using Orderable's own (filterable,
	 * translated) labels when available.
	 *
	 * @param string $type_key delivery|pickup|table|''.
	 * @return string
	 */
	private static function service_type_label( $type_key ) {
		if ( '' === $type_key ) {
			return '';
		}
		if ( class_exists( 'Orderable_Services', false ) && is_callable( array( 'Orderable_Services', 'get_service_label' ) ) ) {
			$label = Orderable_Services::get_service_label( $type_key );
			if ( is_string( $label ) && '' !== $label ) {
				return $label;
			}
		}
		$labels = array(
			'delivery' => __( 'Delivery', 'receiptkit-for-woocommerce' ),
			'pickup'   => __( 'Pickup', 'receiptkit-for-woocommerce' ),
			'table'    => __( 'Table', 'receiptkit-for-woocommerce' ),
		);
		return isset( $labels[ $type_key ] ) ? $labels[ $type_key ] : ucfirst( $type_key );
	}

	/**
	 * Table number for Orderable Pro table ordering, blank otherwise.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private static function table_number( WC_Order $order ) {
		if ( class_exists( 'Orderable_Table_Ordering_Pro_Order', false ) && isset( Orderable_Table_Ordering_Pro_Order::$key_table ) ) {
			$key = (string) Orderable_Table_Ordering_Pro_Order::$key_table;
			if ( '' !== $key ) {
				return trim( (string) $order->get_meta( $key ) );
			}
		}
		return '';
	}

	/**
	 * Checkout tip (Orderable Pro), formatted as money, blank when none. Tips
	 * are stored as a fee line; match on the fee name so we don't depend on a
	 * Pro-only class.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private static function tip( WC_Order $order ) {
		$amount = self::tip_amount( $order );
		return $amount > 0.005 ? RKWC_Order_Mapper::money_text( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) : '';
	}

	/**
	 * The checkout tip as a plain number (0 when none), for template rules.
	 *
	 * @param WC_Order $order The order.
	 * @return float
	 */
	private static function tip_amount( WC_Order $order ) {
		foreach ( $order->get_fees() as $fee ) {
			$name = is_callable( array( $fee, 'get_name' ) ) ? (string) $fee->get_name() : '';
			if ( '' !== $name && false !== stripos( $name, 'tip' ) ) {
				$amount = (float) $fee->get_total();
				if ( $amount > 0.005 ) {
					return round( $amount, wc_get_price_decimals() );
				}
			}
		}
		return 0.0;
	}

	/**
	 * Rule-builder field group, shown only when Orderable is active.
	 *
	 * @return array|null { group, fields } or null.
	 */
	public static function catalog_group() {
		if ( ! self::is_active() ) {
			return null;
		}
		return array(
			'group'  => __( 'Orderable', 'receiptkit-for-woocommerce' ),
			'fields' => array(
				array(
					'id'      => 'orderable_service_type',
					'label'   => __( 'Orderable service type', 'receiptkit-for-woocommerce' ),
					'type'    => 'text',
					'hint'    => __( 'How the customer chose to receive the order.', 'receiptkit-for-woocommerce' ),
					'options' => array(
						array( 'value' => 'delivery', 'label' => __( 'Delivery', 'receiptkit-for-woocommerce' ) ),
						array( 'value' => 'pickup', 'label' => __( 'Pickup', 'receiptkit-for-woocommerce' ) ),
						array( 'value' => 'table', 'label' => __( 'Table', 'receiptkit-for-woocommerce' ) ),
					),
				),
				array(
					'id'      => 'orderable_asap',
					'label'   => __( 'Orderable ASAP order', 'receiptkit-for-woocommerce' ),
					'type'    => 'boolean',
					'hint'    => __( '“Yes” when the customer chose “As soon as possible” instead of a time slot.', 'receiptkit-for-woocommerce' ),
					'options' => array(
						array( 'value' => 'yes', 'label' => __( 'Yes', 'receiptkit-for-woocommerce' ) ),
						array( 'value' => 'no', 'label' => __( 'No', 'receiptkit-for-woocommerce' ) ),
					),
				),
				array(
					'id'      => 'orderable_location',
					'label'   => __( 'Orderable location', 'receiptkit-for-woocommerce' ),
					'type'    => 'text',
					'hint'    => __( 'The fulfilment location name (Orderable Pro multi-location).', 'receiptkit-for-woocommerce' ),
					'example' => 'Downtown',
				),
			),
		);
	}

	/**
	 * One-click recipes, shown only when Orderable is active. Orderable moves a
	 * paid order to Processing, which is when the kitchen should see it.
	 *
	 * @return array
	 */
	public static function recipes() {
		if ( ! self::is_active() ) {
			return array();
		}
		return array(
			array(
				'id'          => 'orderable_kitchen',
				'label'       => __( 'Orderable: kitchen ticket', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a kitchen ticket for every Orderable order the moment it is paid. Pair with the “Orderable – Kitchen Ticket” template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Orderable kitchen ticket', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(),
				),
			),
			array(
				'id'          => 'orderable_delivery',
				'label'       => __( 'Orderable: delivery ticket', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a driver ticket with the address and time slot for delivery orders only. Pair with the “Orderable – Delivery Driver Ticket” template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Orderable delivery ticket', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'orderable_service_type', 'operator' => 'eq', 'value' => 'delivery' ),
					),
				),
			),
			array(
				'id'          => 'orderable_pickup',
				'label'       => __( 'Orderable: pickup ticket', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a counter ticket with the pickup time for pickup orders only. Pair with the “Orderable – Packing Slip” template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Orderable pickup ticket', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'orderable_service_type', 'operator' => 'eq', 'value' => 'pickup' ),
					),
				),
			),
			array(
				'id'          => 'orderable_table',
				'label'       => __( 'Orderable: table ticket', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a ticket with the table number for QR table orders (Orderable Pro). Pair with the “Orderable – Kitchen Ticket” template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Orderable table ticket', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(
						array( 'field' => 'orderable_service_type', 'operator' => 'eq', 'value' => 'table' ),
					),
				),
			),
			array(
				'id'          => 'orderable_customer_receipt',
				'label'       => __( 'Orderable: customer receipt', 'receiptkit-for-woocommerce' ),
				'description' => __( 'Print a priced receipt to hand to the customer or tape to the bag. Pair with the “Orderable – Order Confirmation” template.', 'receiptkit-for-woocommerce' ),
				'rule'        => array(
					'name'       => __( 'Orderable customer receipt', 'receiptkit-for-woocommerce' ),
					'enabled'    => true,
					'event'      => 'status_changed',
					'status'     => 'processing',
					'match'      => 'all',
					'conditions' => array(),
				),
			),
		);
	}

	/**
	 * Sample values for test prints so the Orderable starters render fully.
	 *
	 * @return array
	 */
	public static function sample_fields() {
		return array(
			'serviceType'     => __( 'Delivery', 'receiptkit-for-woocommerce' ),
			'serviceTypeKey'  => 'delivery',
			'serviceDate'     => __( 'Today', 'receiptkit-for-woocommerce' ),
			'serviceTime'     => '6:30 PM – 7:00 PM',
			'serviceDateTime' => __( 'Today 6:30 PM – 7:00 PM', 'receiptkit-for-woocommerce' ),
			'locationName'    => __( 'Main Street', 'receiptkit-for-woocommerce' ),
			'tableNumber'     => '',
			'tip'             => '',
			'tipAmount'       => 0,
			'itemCount'       => '3',
		);
	}
}
