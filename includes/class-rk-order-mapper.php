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
		$item_config       = self::item_config();
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$sku     = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? $product->get_sku() : '';
			$parts   = self::item_parts( $item, $item, $product, $item_config );

			$subtotal_incl_tax += (float) $order->get_line_subtotal( $item, true );
			$items[]            = array_merge(
				array(
					'name'         => $parts['name'],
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
					'meta'         => $parts['meta'],
				),
				// The Variant field and the Custom item fields, when set up.
				$parts['fields']
			);
		}

		// Lists for the Line items "one line per fee / coupon" rows (1.7.0+).
		// Their amounts are as the store shows prices: with tax when its
		// prices include tax, so the rows add up to the total either way.
		$incl_tax   = (bool) $order->get_prices_include_tax();
		$fees_total = 0.0;
		$fees_tax   = 0.0;
		$fee_lines  = array();
		foreach ( $order->get_fees() as $fee ) {
			$fee_total   = (float) $fee->get_total();
			$fee_tax     = (float) $fee->get_total_tax();
			$fees_total += $fee_total;
			$fees_tax   += $fee_tax;
			if ( abs( $fee_total ) > 0.005 ) {
				$fee_lines[] = array(
					'label'  => $fee->get_name(),
					'amount' => self::money( $order, $incl_tax ? $fee_total + $fee_tax : $fee_total ),
				);
			}
		}

		$coupon_lines = array();
		foreach ( $order->get_items( 'coupon' ) as $coupon ) {
			/** @var WC_Order_Item_Coupon $coupon */
			$amount = (float) $coupon->get_discount() + ( $incl_tax ? (float) $coupon->get_discount_tax() : 0.0 );
			if ( $amount > 0.005 ) {
				$coupon_lines[] = array(
					'label'  => $coupon->get_code(),
					'amount' => self::money( $order, $amount ),
				);
			}
		}

		// What was paid, one line per tender (1.7.0+). Core WooCommerce
		// records one payment method per order; a POS plugin that records cash
		// tendered and change can fill `payments`, `change` and `rounding`
		// through the rkwc_order_data filter (with rounding, `total` is then
		// the rounded amount due: the rounding row prints just above TOTAL).
		$payments = array();
		if ( '' !== $order->get_payment_method_title() && (float) $order->get_total() > 0 ) {
			$payments[] = array(
				'label'  => $order->get_payment_method_title(),
				'amount' => self::money( $order, (float) $order->get_total() ),
			);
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
			// The store's own contact details for the receipt header (1.6.0+).
			'storeAddress'    => self::store_address(),
			'storePhone'      => self::store_phone(),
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
			'couponLines'     => $coupon_lines,
			// With tax, for receipts whose prices include tax (1.7.0+): with
			// subtotalInclTax and the items' *InclTax they add up to `total`.
			'discountInclTax' => $order->get_total_discount( false ) > 0 ? self::money( $order, (float) $order->get_total_discount( false ) ) : '',
			'shippingInclTax' => self::money( $order, (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ),
			'feesInclTax'     => abs( $fees_total ) > 0.005 ? self::money( $order, $fees_total + $fees_tax ) : '',
			'pricesIncludeTax' => $incl_tax,
			'shipping'        => self::money( $order, (float) $order->get_shipping_total() ),
			'fees'            => abs( $fees_total ) > 0.005 ? self::money( $order, $fees_total ) : '',
			'feeLines'        => $fee_lines,
			'tax'             => self::money( $order, (float) $order->get_total_tax() ),
			// Per-rate breakdown ("VAT 20%": "£4.28") for tax-invoice templates.
			'taxLines'        => $tax_lines,
			'total'           => self::money( $order, (float) $order->get_total() ),
			'paymentMethod'   => $order->get_payment_method_title(),
			'payments'        => $payments,
			'customerName'    => trim( $order->get_formatted_billing_full_name() ),
			'customerEmail'   => $order->get_billing_email(),
			'customerPhone'   => $order->get_billing_phone(),
			'shippingAddress' => self::plain( $order->get_formatted_shipping_address() ),
			'billingAddress'  => self::plain( $order->get_formatted_billing_address() ),
			'customerNote'    => $order->get_customer_note(),
		);

		// The same order-level amounts as plain numbers (1.6.0+), for template
		// rules ("show Shipping when shippingAmount is not zero"): the
		// formatted fields above are for printing, and a store's own format
		// ("0,00 kr.", "۰٫۰۰ تومان") is not something a rule should parse.
		$data = array_merge( $data, self::amounts( $order->get_subtotal(), $order->get_total_discount(), $order->get_shipping_total(), $fees_total, $order->get_total_tax(), $order->get_total() ) );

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
	 * The store's address (WooCommerce → Settings → General), laid out the way
	 * the store's country writes addresses, one line per row. Blank when not
	 * set.
	 *
	 * @return string
	 */
	public static function store_address() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$c       = WC()->countries;
		$country = (string) $c->get_base_country();
		$state   = (string) $c->get_base_state();
		$parts   = array(
			'address_1' => (string) $c->get_base_address(),
			'address_2' => (string) $c->get_base_address_2(),
			'city'      => (string) $c->get_base_city(),
			'postcode'  => (string) $c->get_base_postcode(),
			'state'     => $state,
			'country'   => $country,
		);
		if ( '' === trim( $parts['address_1'] . $parts['city'] . $parts['postcode'] ) ) {
			return '';
		}
		// The store's own country is noise on its own receipt: never forced on,
		// whatever an order being formatted at the same time switched on.
		$hide = static function () {
			return false;
		};
		add_filter( 'woocommerce_formatted_address_force_country_display', $hide, PHP_INT_MAX );
		$address = self::plain( $c->get_formatted_address( $parts ) );
		remove_filter( 'woocommerce_formatted_address_force_country_display', $hide, PHP_INT_MAX );
		return $address;
	}

	/**
	 * The store's phone number (WooCommerce's "Point of Sale" store details,
	 * WooCommerce 9.9+), or blank.
	 *
	 * @return string
	 */
	public static function store_phone() {
		return trim( (string) get_option( 'woocommerce_pos_store_phone', '' ) );
	}

	/**
	 * Order-level amounts as plain numbers, rounded to the store's price
	 * decimals: subtotalAmount, discountAmount, shippingAmount, feesAmount,
	 * taxAmount, totalAmount. Shared with RKWC_Store_Sample.
	 *
	 * @return array
	 */
	public static function amounts( $subtotal, $discount, $shipping, $fees, $tax, $total ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$num      = function ( $v ) use ( $decimals ) {
			return round( (float) $v, $decimals );
		};
		return array(
			'subtotalAmount' => $num( $subtotal ),
			'discountAmount' => $num( $discount ),
			'shippingAmount' => $num( $shipping ),
			'feesAmount'     => $num( $fees ),
			'taxAmount'      => $num( $tax ),
			'totalAmount'    => $num( $total ),
		);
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
	 * Standard item keys a Custom item field can't take over.
	 *
	 * @var string[]
	 */
	const RESERVED_ITEM_FIELDS = array( 'name', 'sku', 'qty', 'price', 'total', 'priceInclTax', 'totalInclTax', 'meta', 'variant', 'details', 'id', 'title' );

	/**
	 * The item settings the mapper applies (read once per order): the Custom
	 * item fields, the Variant field and "Don’t repeat options that are
	 * already in the product name".
	 *
	 * @return array{fields: array, variant: bool, hide_name_options: bool}
	 */
	public static function item_config() {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$options = is_array( $options ) ? $options : array();
		return array(
			'fields'            => self::item_field_specs( isset( $options['item_meta_keys'] ) && is_array( $options['item_meta_keys'] ) ? $options['item_meta_keys'] : array() ),
			'variant'           => ! empty( $options['variant_field'] ),
			'hide_name_options' => self::hide_name_options(),
		);
	}

	/**
	 * The Custom item fields setting as field specs: "pa_size | Size" →
	 * { key: "pa_size", field: "size", label: "Size", match: ["pa_size", "size"] }. The field
	 * name is the meta key without a leading "pa_" / "attribute_", camelCased;
	 * names a standard item key already uses are skipped.
	 *
	 * @param array $lines Lines of "meta_key" or "meta_key | Label".
	 * @return array List of { key, field, label, match }.
	 */
	public static function item_field_specs( array $lines ) {
		$specs = array();
		foreach ( $lines as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
			$key   = $parts[0];
			$bare  = ltrim( (string) preg_replace( '/^(attribute_)?(pa_)?/i', '', $key ), '_' );
			$field = self::camelize_meta_key( $bare );
			if ( '' === $field || isset( $specs[ $field ] ) || in_array( $field, self::RESERVED_ITEM_FIELDS, true ) ) {
				continue;
			}
			$match           = array_unique( array( strtolower( $key ), strtolower( $bare ), 'pa_' . strtolower( $bare ) ) );
			$specs[ $field ] = array(
				'key'   => $key,
				'field' => $field,
				'label' => isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : self::humanize_meta_key( $bare ),
				'match' => array_values( $match ),
			);
		}
		return array_values( $specs );
	}

	/**
	 * The fields the item settings add to every item, for ReceiptKit's
	 * designer (sent with the rules sync): names and labels only. Variant and
	 * Details are always sent (1.9.0+), so always listed: the designer offers
	 * them to stores whose plugin sends them.
	 *
	 * @param array $config From item_config().
	 * @return array List of { key, label }.
	 */
	public static function item_fields( array $config ) {
		$out = array(
			array(
				'key'   => 'variant',
				'label' => __( 'Variant', 'receiptkit-for-woocommerce' ),
			),
			array(
				'key'   => 'details',
				'label' => __( 'Details', 'receiptkit-for-woocommerce' ),
			),
		);
		foreach ( $config['fields'] as $spec ) {
			$out[] = array(
				'key'   => $spec['field'],
				'label' => $spec['label'],
			);
		}
		return $out;
	}

	/**
	 * An item's name, meta and extra fields, by the item settings.
	 *
	 * @param WC_Order_Item   $item      The line (its name).
	 * @param WC_Order_Item   $meta_item The line whose options to read (a refund line reads its order line).
	 * @param WC_Product|null $product   The product or variation.
	 * @param array           $config    From item_config().
	 * @return array{name: string, meta: string, fields: array}
	 */
	private static function item_parts( $item, $meta_item, $product, array $config ) {
		$name    = (string) $item->get_name();
		$entries = array();
		if ( is_callable( array( $meta_item, 'get_formatted_meta_data' ) ) ) {
			// Everything, then what WooCommerce shows with the options already in
			// the name left out (wc_is_attribute_in_product_name, as in its order
			// emails): the difference is "in the name".
			$all   = $meta_item->get_formatted_meta_data( '_', true );
			$shown = $meta_item->get_formatted_meta_data( '_', false );
			$attrs = self::variation_keys( $product, $all );
			foreach ( $all as $id => $meta ) {
				$key       = strtolower( str_replace( 'attribute_', '', (string) $meta->key ) );
				$entries[] = array(
					'key'       => $key,
					'label'     => self::plain( $meta->display_key ),
					'value'     => self::plain( $meta->display_value ),
					'in_name'   => ! isset( $shown[ $id ] ),
					'variation' => in_array( $key, $attrs, true ),
				);
			}
		}
		// A listed hidden key ("_monogram"): not in the formatted meta, so read it.
		foreach ( $config['fields'] as $spec ) {
			if ( '_' !== substr( $spec['key'], 0, 1 ) || ! is_callable( array( $meta_item, 'get_meta' ) ) ) {
				continue;
			}
			$value = $meta_item->get_meta( $spec['key'] );
			if ( is_scalar( $value ) && '' !== self::plain( (string) $value ) ) {
				$entries[] = array(
					'key'       => strtolower( $spec['key'] ),
					'label'     => $spec['label'],
					'value'     => self::plain( (string) $value ),
					'in_name'   => false,
					'variation' => false,
				);
			}
		}
		$split = self::split_item_meta( $entries, $config );
		if ( $config['variant'] && $product && ( $product->is_type( 'variation' ) || ( $product->is_type( 'variable' ) && '' !== $split['fields']['variant'] ) ) ) {
			// The product's own title, without the options ("Ramen", not "Ramen - Small").
			// A deleted variation's line points at its variable parent: the same title.
			$title = (string) $product->get_title();
			$name  = '' !== $title ? $title : $name;
		} elseif ( $config['variant'] && ! $product && '' !== $split['fields']['variant'] ) {
			// The variation is gone: drop the options from the name WooCommerce saved.
			$suffix = ' - ' . $split['fields']['variant'];
			if ( strlen( $name ) > strlen( $suffix ) && substr( $name, -strlen( $suffix ) ) === $suffix ) {
				$name = substr( $name, 0, -strlen( $suffix ) );
			}
		}
		return array(
			'name'   => $name,
			'meta'   => $split['meta'],
			'fields' => $split['fields'],
		);
	}

	/**
	 * The meta keys of a variation's own options ("pa_size", "size"): from the
	 * variation; when it's gone, from its variable parent (WooCommerce points
	 * the line at the parent then), or with no product at all, the global
	 * attributes ("pa_…") on the line.
	 *
	 * @param WC_Product|null $product The product or variation.
	 * @param array           $all     The line's formatted meta.
	 * @return string[] Lower-case keys.
	 */
	private static function variation_keys( $product, array $all ) {
		if ( $product && $product->is_type( 'variation' ) ) {
			return array_map( 'strtolower', array_keys( (array) $product->get_variation_attributes( false ) ) );
		}
		$keys = array();
		if ( $product && $product->is_type( 'variable' ) ) {
			// Line meta keys are the attribute slugs ("pa_size", "spice-level").
			foreach ( $product->get_attributes() as $attribute ) {
				if ( is_object( $attribute ) && $attribute->get_variation() ) {
					$keys[] = strtolower( sanitize_title( $attribute->get_name() ) );
				}
			}
			return $keys;
		}
		if ( ! $product ) {
			foreach ( $all as $meta ) {
				$key = strtolower( str_replace( 'attribute_', '', (string) $meta->key ) );
				if ( 0 === strpos( $key, 'pa_' ) ) {
					$keys[] = $key;
				}
			}
		}
		return $keys;
	}

	/**
	 * Pure: an item's options split by the item settings.
	 *
	 *   - Custom item fields: each listed key's value as its own field ("" when
	 *     the item has none; several matches joined ", "), taken out of meta.
	 *   - variant: the variation's options (joined ", ", as WooCommerce names
	 *     variations), always. With the Variant setting on they're also taken
	 *     out of meta (and item_parts takes them out of the name).
	 *   - meta: the rest as "Label: Value" lines, newline-separated; with
	 *     hide_name_options, options the product name already shows are left
	 *     out (unless Variant is on: then the name doesn't show them).
	 *   - details: meta's lines keyed, always.
	 *
	 * @param array $entries List of { key, label, value, in_name, variation }.
	 * @param array $config  { fields, variant, hide_name_options } (item_config()).
	 * @return array{meta: string, fields: array}
	 */
	public static function split_item_meta( array $entries, array $config ) {
		$fields  = array();
		$taken   = array();
		$variant = array();
		foreach ( $config['fields'] as $spec ) {
			$values = array();
			foreach ( $entries as $i => $entry ) {
				if ( '' === $entry['value'] ) {
					continue;
				}
				if ( in_array( $entry['key'], $spec['match'], true ) || in_array( strtolower( $entry['label'] ), $spec['match'], true ) ) {
					$values[]    = $entry['value'];
					$taken[ $i ] = true;
				}
			}
			$fields[ $spec['field'] ] = implode( ', ', $values );
		}
		$lines   = array();
		$details = array();
		foreach ( $entries as $i => $entry ) {
			if ( '' === $entry['value'] ) {
				continue;
			}
			if ( $entry['variation'] ) {
				$variant[] = $entry['value'];
				if ( ! empty( $config['variant'] ) ) {
					continue;
				}
			}
			if ( isset( $taken[ $i ] ) || ( ! empty( $config['hide_name_options'] ) && $entry['in_name'] ) ) {
				continue;
			}
			$lines[] = '' !== $entry['label'] ? $entry['label'] . ': ' . $entry['value'] : $entry['value'];
			// The same line, keyed (unique per item: "size", "size2"), so a template can place or style one.
			$base = self::camelize_meta_key( (string) preg_replace( '/^(attribute_)?(pa_)?/i', '', '' !== $entry['key'] ? $entry['key'] : $entry['label'] ) );
			$base = '' !== $base ? $base : 'detail';
			$key  = $base;
			for ( $n = 2; isset( $details[ $key ] ); $n++ ) {
				$key = $base . $n;
			}
			$details[ $key ] = array(
				'key'   => $key,
				'label' => $entry['label'],
				'value' => $entry['value'],
			);
		}
		// Always sent (1.9.0+), as Shopify sends them: `variant` (the
		// variation's options, "Small, Red"; "" for a simple product) and
		// `details` (meta's lines as {key, label, value}). Both are new keys,
		// so templates made before print as they did; only the Variant
		// setting changes `name` and `meta` (it takes the options out).
		return array(
			'meta'   => implode( "\n", $lines ),
			'fields' => array_merge( array( 'variant' => implode( ', ', $variant ) ), $fields, array( 'details' => array_values( $details ) ) ),
		);
	}

	/**
	 * The "Don’t repeat options that are already in the product name" setting (on unless the
	 * merchant turned it off).
	 *
	 * @return bool
	 */
	public static function hide_name_options() {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		return ! is_array( $options ) || ! array_key_exists( 'hide_name_options', $options ) || ! empty( $options['hide_name_options'] );
	}

	/**
	 * The Extra order fields as the template fields they become, for
	 * ReceiptKit's designer (sent with the rules sync): field names and
	 * labels only, never values. "_delivery_time | Delivery" →
	 * { key: "deliveryTime", label: "Delivery" }.
	 *
	 * @param array $extra_meta_keys Lines of "meta_key" or "meta_key | Label".
	 * @return array List of { key, label }.
	 */
	public static function extra_fields( array $extra_meta_keys ) {
		$fields = array();
		foreach ( $extra_meta_keys as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
			$key   = self::camelize_meta_key( $parts[0] );
			if ( '' === $key || isset( $fields[ $key ] ) ) {
				continue;
			}
			$fields[ $key ] = array(
				'key'   => $key,
				'label' => isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : self::humanize_meta_key( $parts[0] ),
			);
		}
		return array_values( $fields );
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
	 * Build the template data payload for a refund against an order (1.8.0+).
	 *
	 * A refund is a credit note: the same fields as an order (items, subtotal,
	 * shipping, fees, taxLines, total, payments), filled with what this refund
	 * gives back, negative ("-$12.99") as WooCommerce stores them. So any order
	 * template — a Line items receipt included — prints a refund correctly,
	 * and the rows add up to `total`, the refund amount (unless the merchant
	 * typed a refund amount other than the lines' sum). Quantities stay
	 * positive ("1X Ceramic Mug  -$12.99"); a line refunded by amount only,
	 * without a quantity, has an empty `qty`. Shipping, fees and tax the
	 * refund doesn't give back are blank.
	 *
	 * On top: `context` ("refund"), the refund's own number, date, reason and
	 * where the money went (`refundedVia`: the gateway's title,
	 * or "Manual refund" when it was recorded but paid back outside
	 * WooCommerce), and the original sale (orderNumber, orderDate, orderTotal,
	 * totalRefunded and remainingTotal, all positive).
	 *
	 * @param WC_Order        $order  The order.
	 * @param WC_Order_Refund $refund The refund.
	 * @return array Flat, template-ready data.
	 */
	public static function map_refund( WC_Order $order, WC_Order_Refund $refund ) {
		// WooCommerce stores what a refund gives back negative (a refunded
		// negative fee comes out positive): kept as stored, rounding noise to 0
		// so nothing prints "-$0.00".
		$signed = static function ( $amount ) {
			$amount = (float) $amount;
			return abs( $amount ) < 0.005 ? 0.0 : $amount;
		};
		$incl_tax = (bool) $order->get_prices_include_tax();

		$items       = array();
		$sub_total   = 0.0;
		$sub_incl    = 0.0;
		$item_config = self::item_config();
		foreach ( $refund->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$sku     = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? $product->get_sku() : '';
			// Options live on the order's own line; a refund line only points at it.
			$original_id = (int) $item->get_meta( '_refunded_item_id' );
			$original    = $original_id ? $order->get_item( $original_id ) : null;

			$qty        = abs( (int) $item->get_quantity() );
			$total      = $signed( $item->get_total() );
			$total_incl = $signed( $refund->get_line_total( $item, true ) );
			$sub_total += $total;
			$sub_incl  += $total_incl;

			$parts   = self::item_parts( $item, $original ? $original : $item, $product, $item_config );
			$items[] = array_merge(
				array(
					'name'         => $parts['name'],
					'sku'          => $sku ? $sku : '',
					'qty'          => $qty ? (string) $qty : '',
					'price'        => $qty ? self::money( $order, $total / $qty ) : '',
					'total'        => self::money( $order, $total ),
					'priceInclTax' => $qty ? self::money( $order, $total_incl / $qty ) : '',
					'totalInclTax' => self::money( $order, $total_incl ),
					'meta'         => $parts['meta'],
				),
				$parts['fields']
			);
		}

		$shipping     = 0.0;
		$shipping_tax = 0.0;
		foreach ( $refund->get_items( 'shipping' ) as $line ) {
			$shipping     += $signed( $line->get_total() );
			$shipping_tax += $signed( $line->get_total_tax() );
		}

		$fees_total = 0.0;
		$fees_tax   = 0.0;
		$fee_lines  = array();
		foreach ( $refund->get_fees() as $fee ) {
			$fee_total   = $signed( $fee->get_total() );
			$fee_tax     = $signed( $fee->get_total_tax() );
			$fees_total += $fee_total;
			$fees_tax   += $fee_tax;
			if ( 0.0 !== $fee_total ) {
				$fee_lines[] = array(
					'label'  => $fee->get_name(),
					'amount' => self::money( $order, $incl_tax ? $fee_total + $fee_tax : $fee_total ),
				);
			}
		}

		$tax_lines = array();
		$tax_total = 0.0;
		foreach ( $refund->get_tax_totals() as $tax ) {
			$amount     = $signed( $tax->amount );
			$tax_total += $amount;
			if ( 0.0 !== $amount ) {
				$tax_lines[] = array(
					'label'  => self::plain( $tax->label ),
					'amount' => self::money( $order, $amount ),
				);
			}
		}

		// The refund amount is stored positive: what was given back.
		$total       = $signed( -1 * abs( (float) $refund->get_amount() ) );
		$refund_date = $refund->get_date_created() ? $refund->get_date_created() : new WC_DateTime();
		$via         = $refund->get_refunded_payment() && '' !== $order->get_payment_method_title()
			? $order->get_payment_method_title()
			: __( 'Manual refund', 'receiptkit-for-woocommerce' );
		// Refunded on this order up to and including this refund (a reprint of
		// an older refund doesn't count the ones made after it).
		$refunded = 0.0;
		foreach ( $order->get_refunds() as $r ) {
			if ( (int) $r->get_id() <= (int) $refund->get_id() ) {
				$refunded += abs( (float) $r->get_amount() );
			}
		}

		$data = array(
			'context'          => 'refund',
			'storeName'        => get_bloginfo( 'name' ),
			'storeAddress'     => self::store_address(),
			'storePhone'       => self::store_phone(),
			// The refund itself.
			'refundNumber'     => (string) $refund->get_id(),
			'refundDate'       => wc_format_datetime( $refund_date ),
			'refundTime'       => wc_format_datetime( $refund_date, wc_time_format() ),
			'refundDateTime'   => self::date_time( $refund_date ),
			'refundReason'     => $refund->get_reason(),
			'refundedVia'      => $via,
			// The sale it corrects.
			'orderNumber'      => $order->get_order_number(),
			'orderDate'        => wc_format_datetime( $order->get_date_created() ),
			'orderTime'        => wc_format_datetime( $order->get_date_created(), wc_time_format() ),
			'orderDateTime'    => self::date_time( $order->get_date_created() ),
			'orderStatus'      => wc_get_order_status_name( $order->get_status() ),
			'orderTotal'       => self::money( $order, (float) $order->get_total() ),
			'totalRefunded'    => self::money( $order, $refunded ),
			'remainingTotal'   => self::money( $order, max( 0.0, (float) $order->get_total() - $refunded ) ),
			'shippingMethod'   => $order->get_shipping_method(),
			// What this refund gives back, as an order's fields, negative.
			'items'            => $items,
			// Blank with no items (an amount-only refund): no "Subtotal $0.00".
			'subtotal'         => $items ? self::money( $order, $sub_total ) : '',
			'subtotalInclTax'  => $items ? self::money( $order, $sub_incl ) : '',
			'discount'         => '',
			'coupons'          => '',
			'couponLines'      => array(),
			'discountInclTax'  => '',
			// Shipping, fees and tax: blank when this refund gives none back.
			'shipping'         => 0.0 !== $shipping ? self::money( $order, $shipping ) : '',
			'shippingInclTax'  => 0.0 !== $shipping ? self::money( $order, $shipping + $shipping_tax ) : '',
			'fees'             => 0.0 !== $fees_total ? self::money( $order, $fees_total ) : '',
			'feesInclTax'      => 0.0 !== $fees_total ? self::money( $order, $fees_total + $fees_tax ) : '',
			'feeLines'         => $fee_lines,
			'pricesIncludeTax' => $incl_tax,
			'tax'              => $tax_lines ? self::money( $order, $tax_total ) : '',
			'taxLines'         => $tax_lines,
			'total'            => self::money( $order, $total ),
			'paymentMethod'    => $order->get_payment_method_title(),
			'payments'         => 0.0 !== $total ? array(
				array(
					'label'  => $via,
					'amount' => self::money( $order, $total ),
				),
			) : array(),
			'customerName'     => trim( $order->get_formatted_billing_full_name() ),
			'customerEmail'    => $order->get_billing_email(),
			'customerPhone'    => $order->get_billing_phone(),
			'shippingAddress'  => self::plain( $order->get_formatted_shipping_address() ),
			'billingAddress'   => self::plain( $order->get_formatted_billing_address() ),
		);
		$data = array_merge( $data, self::amounts( $sub_total, 0, $shipping, $fees_total, $tax_total, $total ) );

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
