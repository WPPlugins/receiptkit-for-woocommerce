<?php
/**
 * Maps a WooCommerce order to the ReceiptKit template data shape.
 *
 * HPOS-safe: reads exclusively through the WC_Order CRUD getters, never
 * get_post_meta() on the order. The output keys match the fields used by the
 * "WooCommerce Order" starter templates in the ReceiptKit gallery.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Order_Mapper {

	/**
	 * Build the template data payload for an order.
	 *
	 * @param WC_Order $order           The order.
	 * @param array    $extra_meta_keys Optional order meta keys to expose (each a
	 *                                  string "meta_key" or "meta_key | Label").
	 * @return array Flat, template-ready data.
	 */
	public static function map( WC_Order $order, array $extra_meta_keys = array() ) {
		$items             = array();
		$subtotal_incl_tax = 0.0;
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$sku     = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? $product->get_sku() : '';

			$subtotal_incl_tax += (float) $order->get_line_subtotal( $item, true );
			$items[]            = array(
				'name'         => $item->get_name(),
				'sku'          => $sku ? $sku : '',
				'qty'          => (string) $item->get_quantity(),
				'price'        => self::money( $order, (float) $order->get_item_subtotal( $item, false ) ),
				'total'        => self::money( $order, (float) $item->get_total() ),
				// Tax-inclusive twins for stores that show prices with tax
				// (EU/UK/AU): with these the lines add up to `total`.
				'priceInclTax' => self::money( $order, (float) $order->get_item_subtotal( $item, true ) ),
				'totalInclTax' => self::money( $order, (float) $order->get_line_total( $item, true ) ),
				// Variations and product add-ons ("Size: Large", "No onions"),
				// newline-separated so kitchen tickets can list them per line.
				'meta'         => self::item_meta( $item ),
			);
		}

		$fees_total = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$fees_total += (float) $fee->get_total();
		}

		$tax_lines = array();
		foreach ( $order->get_tax_totals() as $tax_total ) {
			$tax_lines[] = array(
				'label'  => self::plain( $tax_total->label ),
				'amount' => self::plain( $tax_total->formatted_amount ),
			);
		}

		$data = array(
			'storeName'       => get_bloginfo( 'name' ),
			'orderNumber'     => $order->get_order_number(),
			// Date only, in the store's date format (kept as-is for existing
			// templates); orderTime / orderDateTime add the store's time format.
			'orderDate'       => wc_format_datetime( $order->get_date_created() ),
			'orderTime'       => wc_format_datetime( $order->get_date_created(), wc_time_format() ),
			'orderDateTime'   => self::date_time( $order->get_date_created() ),
			'orderStatus'     => wc_get_order_status_name( $order->get_status() ),
			// Fulfillment: the chosen shipping/pickup method title (e.g. "Local pickup").
			'shippingMethod'  => $order->get_shipping_method(),
			'items'           => $items,
			'subtotal'        => self::money( $order, (float) $order->get_subtotal() ),
			'subtotalInclTax' => self::money( $order, $subtotal_incl_tax ),
			// Blank when zero so "hide if empty" template fields stay clean.
			'discount'        => $order->get_total_discount() > 0 ? self::money( $order, (float) $order->get_total_discount() ) : '',
			'coupons'         => implode( ', ', $order->get_coupon_codes() ),
			'shipping'        => self::money( $order, (float) $order->get_shipping_total() ),
			'fees'            => abs( $fees_total ) > 0.005 ? self::money( $order, $fees_total ) : '',
			'tax'             => self::money( $order, (float) $order->get_total_tax() ),
			// Per-rate breakdown ("VAT 20%": "£4.28") for tax-invoice templates.
			'taxLines'        => $tax_lines,
			'total'           => self::money( $order, (float) $order->get_total() ),
			'paymentMethod'   => $order->get_payment_method_title(),
			'customerName'    => trim( $order->get_formatted_billing_full_name() ),
			'customerEmail'   => $order->get_billing_email(),
			'customerPhone'   => $order->get_billing_phone(),
			'shippingAddress' => self::plain( $order->get_formatted_shipping_address() ),
			'billingAddress'  => self::plain( $order->get_formatted_billing_address() ),
			'customerNote'    => $order->get_customer_note(),
		);

		$data = self::add_extra_meta( $data, $order, $extra_meta_keys );

		/**
		 * Allow themes/plugins to customize the data sent to ReceiptKit.
		 *
		 * @param array    $data  Mapped data.
		 * @param WC_Order $order The order.
		 */
		return apply_filters( 'rkwc_order_data', $data, $order );
	}

	/**
	 * Merchant-selected order meta, exposed two ways: a repeatable `metaFields`
	 * array of { label, value } rows, and a flat camelCase key per entry
	 * (e.g. `_delivery_time` → `deliveryTime`) for prominent placement.
	 *
	 * Selective by design: only the keys the merchant listed are sent — never a
	 * dump of all hidden meta.
	 *
	 * @param array    $data            Mapped data so far.
	 * @param WC_Order $order           The order.
	 * @param array    $extra_meta_keys Lines of "meta_key" or "meta_key | Label".
	 * @return array
	 */
	private static function add_extra_meta( array $data, WC_Order $order, array $extra_meta_keys ) {
		$meta_fields = array();
		foreach ( $extra_meta_keys as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
			$key   = $parts[0];
			if ( '' === $key ) {
				continue;
			}
			$value = $order->get_meta( $key );
			if ( is_array( $value ) || is_object( $value ) ) {
				$value = wp_json_encode( $value );
			}
			$value = self::plain( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			$label = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : self::humanize_meta_key( $key );

			$meta_fields[] = array(
				'label' => $label,
				'value' => $value,
			);

			$flat = self::camelize_meta_key( $key );
			if ( '' !== $flat && ! array_key_exists( $flat, $data ) ) {
				$data[ $flat ] = $value;
			}
		}
		$data['metaFields'] = $meta_fields;
		return $data;
	}

	/**
	 * Item variations/add-ons as one newline-separated plain string
	 * (e.g. "Size: Large\nExtras: No onions").
	 *
	 * @param WC_Order_Item $item The line item.
	 * @return string
	 */
	private static function item_meta( $item ) {
		if ( ! is_callable( array( $item, 'get_formatted_meta_data' ) ) ) {
			return '';
		}
		$lines = array();
		foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
			$key   = self::plain( $meta->display_key );
			$value = self::plain( $meta->display_value );
			if ( '' === $value ) {
				continue;
			}
			$lines[] = '' !== $key ? $key . ': ' . $value : $value;
		}
		return implode( "\n", $lines );
	}

	/**
	 * "_delivery_time" → "Delivery Time".
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public static function humanize_meta_key( $key ) {
		$words = preg_split( '/[_\-\s]+/', trim( (string) $key, "_- \t" ) );
		return implode( ' ', array_map( 'ucfirst', array_filter( (array) $words, 'strlen' ) ) );
	}

	/**
	 * "_delivery_time" → "deliveryTime" (template field key).
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public static function camelize_meta_key( $key ) {
		$words = preg_split( '/[_\-\s]+/', trim( (string) $key, "_- \t" ) );
		$words = array_values( array_filter( (array) $words, 'strlen' ) );
		if ( empty( $words ) ) {
			return '';
		}
		$first = strtolower( array_shift( $words ) );
		return $first . implode( '', array_map( 'ucfirst', array_map( 'strtolower', $words ) ) );
	}

	/**
	 * Build the template data payload for a refund against an order.
	 *
	 * Reuses the order block (store/customer/original totals) and adds refund
	 * specifics: the refunded line items (quantities as positive numbers),
	 * refund amount, reason and date. A `context` flag lets a single template
	 * branch between an order receipt and a refund receipt if desired.
	 *
	 * @param WC_Order        $order  The order.
	 * @param WC_Order_Refund $refund The refund.
	 * @return array Flat, template-ready data.
	 */
	public static function map_refund( WC_Order $order, WC_Order_Refund $refund ) {
		$refunded_items = array();
		foreach ( $refund->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$sku     = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? $product->get_sku() : '';

			$refunded_items[] = array(
				'name'         => $item->get_name(),
				'sku'          => $sku ? $sku : '',
				// Refund line quantities/totals are stored negative; show them positive.
				'qty'          => (string) abs( (int) $item->get_quantity() ),
				'total'        => self::money( $order, abs( (float) $item->get_total() ) ),
				'totalInclTax' => self::money( $order, abs( (float) $refund->get_line_total( $item, true ) ) ),
			);
		}

		$amount      = abs( (float) $refund->get_amount() );
		$refund_date = $refund->get_date_created() ? $refund->get_date_created() : new WC_DateTime();

		$data = array(
			'context'         => 'refund',
			'storeName'       => get_bloginfo( 'name' ),
			'orderNumber'     => $order->get_order_number(),
			'refundNumber'    => (string) $refund->get_id(),
			'refundDate'      => wc_format_datetime( $refund_date ),
			'refundTime'      => wc_format_datetime( $refund_date, wc_time_format() ),
			'refundDateTime'  => self::date_time( $refund_date ),
			'refundReason'    => $refund->get_reason(),
			'refundAmount'    => self::money( $order, $amount ),
			'refundedItems'   => $refunded_items,
			'originalTotal'   => self::money( $order, (float) $order->get_total() ),
			'paymentMethod'   => $order->get_payment_method_title(),
			'customerName'    => trim( $order->get_formatted_billing_full_name() ),
			'customerEmail'   => $order->get_billing_email(),
			'customerPhone'   => $order->get_billing_phone(),
		);

		/**
		 * Allow themes/plugins to customize the refund data sent to ReceiptKit.
		 *
		 * @param array           $data   Mapped refund data.
		 * @param WC_Order        $order  The order.
		 * @param WC_Order_Refund $refund The refund.
		 */
		return apply_filters( 'rkwc_refund_data', $data, $order, $refund );
	}

	/**
	 * Date and time in the store's own formats (Settings → General), e.g.
	 * "September 22, 2026 2:30 pm". Empty when there is no date.
	 *
	 * @param WC_DateTime|null $date The date.
	 * @return string
	 */
	private static function date_time( $date ) {
		if ( ! $date ) {
			return '';
		}
		return wc_format_datetime( $date, wc_date_format() . ' ' . wc_time_format() );
	}

	/**
	 * Format an amount as a currency string in the order's currency
	 * (e.g. "$12.99"), stripped of HTML for thermal rendering.
	 *
	 * @param WC_Order $order  The order (for currency context).
	 * @param float    $amount Raw amount.
	 * @return string
	 */
	private static function money( WC_Order $order, $amount ) {
		return self::money_text( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) );
	}

	/**
	 * Plain text of a wc_price() result, without spaces at either end.
	 *
	 * Some currency symbols carry their own space: WooCommerce defines the
	 * taka as "&#2547;&nbsp;", so with the symbol on the right a price comes
	 * out "1,650৳ " and a right-aligned price stops a space short of the edge
	 * (wider at bigger sizes). trim() keeps the no-break space, so strip it
	 * too; spaces inside the value ("1,650 ৳") stay.
	 *
	 * @param string $html wc_price() output.
	 * @return string
	 */
	public static function money_text( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return (string) preg_replace( '/^[\s\x{00A0}\x{2007}\x{202F}]+|[\s\x{00A0}\x{2007}\x{202F}]+$/u', '', $text );
	}

	/**
	 * Strip HTML tags and decode entities to a single plain string.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	private static function plain( $html ) {
		$text = wp_strip_all_tags( str_replace( array( '<br/>', '<br>', '<br />' ), "\n", (string) $html ) );
		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}
}
