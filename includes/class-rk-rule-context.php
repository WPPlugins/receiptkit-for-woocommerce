<?php
/**
 * Builds the flat evaluation context for a rule's conditions.
 *
 * This is the set of "facts" a condition can compare against. It is deliberately
 * separate from RKWC_Order_Mapper (which produces *print* data with formatted
 * money strings): the context carries money as **raw floats** so relational
 * operators (>, <) are exact and locale-proof.
 *
 * HPOS-safe: every value is read through the WC_Order / WC_Order_Refund CRUD
 * getters — never get_post_meta(). Any custom-meta access uses $order->get_meta().
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rule_Context {

	/**
	 * Build the context for an order + wake event.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $event Wake event (status_changed|refunded|created|manual).
	 * @param array    $args  Optional: { previous_status, refund (WC_Order_Refund) }.
	 * @return array Flat field => value map (values are string|float|array).
	 */
	public static function build( WC_Order $order, $event, array $args = array() ) {
		$context = array();

		try {
			$context = self::order_facts( $order );
		} catch ( \Throwable $e ) {
			$context = array();
		} catch ( \Exception $e ) {
			$context = array();
		}

		$context['event']           = (string) $event;
		$context['previous_status'] = isset( $args['previous_status'] ) ? self::bare_status( $args['previous_status'] ) : '';

		if ( isset( $args['refund'] ) && $args['refund'] instanceof WC_Order_Refund ) {
			try {
				$context = array_merge( $context, self::refund_facts( $order, $args['refund'] ) );
			} catch ( \Throwable $e ) {
				$context['refund_amount'] = '';
			} catch ( \Exception $e ) {
				$context['refund_amount'] = '';
			}
		}

		/**
		 * Filter the rule-evaluation context. Lets a site expose extra fields to
		 * the condition engine (must be HPOS-safe values read via CRUD getters).
		 *
		 * @param array    $context Flat facts.
		 * @param WC_Order $order   The order.
		 * @param string   $event   Wake event.
		 * @param array    $args    Build args.
		 */
		return apply_filters( 'rkwc_rule_context', $context, $order, $event, $args );
	}

	/**
	 * Core order-level facts.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function order_facts( WC_Order $order ) {
		$skus       = array();
		$names      = array();
		$categories = array();

		foreach ( $order->get_items() as $item ) {
			$names[] = $item->get_name();
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( $product ) {
				$sku = is_callable( array( $product, 'get_sku' ) ) ? $product->get_sku() : '';
				if ( $sku ) {
					$skus[] = $sku;
				}
				$cat_ids = is_callable( array( $product, 'get_category_ids' ) ) ? $product->get_category_ids() : array();
				foreach ( (array) $cat_ids as $cat_id ) {
					$term = get_term( $cat_id );
					if ( $term && ! is_wp_error( $term ) ) {
						$categories[] = $term->name;
					}
				}
			}
		}

		return array(
			// Event/order identity.
			'status'          => self::bare_status( $order->get_status() ),
			'order_id'        => (float) $order->get_id(),
			'order_number'    => (string) $order->get_order_number(),
			'created_via'     => (string) $order->get_created_via(),

			// Money — raw floats for exact comparison.
			'total'           => (float) $order->get_total(),
			'subtotal'        => (float) $order->get_subtotal(),
			'tax'             => (float) $order->get_total_tax(),
			'shipping_total'  => (float) $order->get_shipping_total(),
			'discount_total'  => (float) $order->get_total_discount(),
			'item_count'      => (float) $order->get_item_count(),
			'currency'        => (string) $order->get_currency(),

			// Payment.
			'payment_method'  => (string) $order->get_payment_method(),
			'payment_title'   => (string) $order->get_payment_method_title(),

			// Customer.
			'billing_email'    => (string) $order->get_billing_email(),
			'billing_country'  => (string) $order->get_billing_country(),
			'shipping_country' => (string) $order->get_shipping_country(),
			'customer_note'    => (string) $order->get_customer_note(),
			'customer_id'      => (float) $order->get_customer_id(),
			'is_returning_customer' => self::yn( self::is_returning_customer( $order ) ),

			// Items / shipping.
			'item_skus'        => array_values( array_unique( $skus ) ),
			'item_names'       => $names,
			'item_categories'  => array_values( array_unique( $categories ) ),
			'coupon_codes'     => array_map( 'strval', (array) $order->get_coupon_codes() ),
			'has_shipping'     => self::yn( (float) $order->get_shipping_total() > 0 || count( $order->get_shipping_methods() ) > 0 ),
		);
	}

	/**
	 * Refund-specific facts, merged over the order facts on refund events.
	 *
	 * @param WC_Order        $order  The order.
	 * @param WC_Order_Refund $refund The refund.
	 * @return array
	 */
	private static function refund_facts( WC_Order $order, WC_Order_Refund $refund ) {
		// get_amount() is positive; get_total() is negative on a refund object.
		$amount = abs( (float) $refund->get_amount() );
		$total  = abs( (float) $order->get_total() );

		return array(
			'refund_amount'    => $amount,
			'refund_reason'    => (string) $refund->get_reason(),
			'is_partial_refund' => self::yn( $total > 0 && $amount + 0.001 < $total ),
		);
	}

	/**
	 * Whether the order's customer has prior orders. Best-effort and guarded —
	 * a query failure just yields "no".
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_returning_customer( WC_Order $order ) {
		$customer_id = $order->get_customer_id();
		if ( ! $customer_id || ! function_exists( 'wc_get_customer_order_count' ) ) {
			return false;
		}
		try {
			return (int) wc_get_customer_order_count( $customer_id ) > 1;
		} catch ( \Throwable $e ) {
			return false;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Strip WooCommerce's "wc-" status prefix.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function bare_status( $status ) {
		return preg_replace( '/^wc-/', '', (string) $status );
	}

	/**
	 * Boolean → "yes"/"no" (so conditions compare with a plain equals).
	 *
	 * @param bool $v Value.
	 * @return string
	 */
	private static function yn( $v ) {
		return $v ? 'yes' : 'no';
	}
}
