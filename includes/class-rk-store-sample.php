<?php
/**
 * Store sample: example receipt data built from this store, so ReceiptKit can
 * preview its templates the way this store's receipts really print.
 *
 * Built, never saved: no order is created. The values come from the store's
 * own catalog and settings and are formatted with WooCommerce's own functions
 * (wc_price, wc_format_datetime, WC_Tax), the same ones RKWC_Order_Mapper uses
 * on real orders, so currency, separators, date format and tax names match a
 * real print. The keys are exactly the mapper's (pinned by ReceiptKit's
 * woocommerce-sample.test.ts against this file).
 *
 * No customer or order data: the customer is made up, the products are the
 * store's best sellers (published, purchasable, priced). See readme.txt
 * "External services".
 *
 * Sent at connect and when the owner clicks "Update previews from my store"
 * on the Templates tab; never in the background.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Store_Sample {

	/** Shape version, for the server. */
	const VERSION = 1;

	/** Best sellers looked at when picking the sample's products. */
	const CANDIDATES = 40;

	/** A name at least this long shows how long product names wrap. */
	const LONG_NAME = 40;

	/** Top sellers the BIG_QTY line is chosen from (the priciest of them). */
	const REGULARS = 5;

	/** Quantity of the most expensive line: shows how wide totals get. */
	const BIG_QTY = 10;

	/**
	 * The store sample: { version, order, refund }. `order` and `refund` have
	 * the keys of RKWC_Order_Mapper::map() / map_refund(). Never throws: on any
	 * error the caller sends nothing.
	 *
	 * @return array
	 */
	public static function build() {
		// A store with nothing to sell yet gets generic example items, priced
		// and taxed the store's way, so previews don't show an empty receipt.
		$picks = self::pick_products();
		$lines = self::lines( $picks ? $picks : self::example_products() );

		$now      = self::now();
		$date     = wc_format_datetime( $now );
		$time     = wc_format_datetime( $now, wc_time_format() );
		$datetime = wc_format_datetime( $now, wc_date_format() . ' ' . wc_time_format() );

		$items    = array();
		$subtotal = 0.0;
		$sub_incl = 0.0;
		$taxes    = array(); // rate id => amount.
		$count    = 0;
		foreach ( $lines as $line ) {
			$items[]   = $line['item'];
			$subtotal += $line['total'];
			$sub_incl += $line['total_incl'];
			$count    += $line['qty'];
			foreach ( $line['taxes'] as $rate_id => $amount ) {
				$taxes[ $rate_id ] = ( isset( $taxes[ $rate_id ] ) ? $taxes[ $rate_id ] : 0.0 ) + $amount;
			}
		}

		$tax_total = array_sum( $taxes );
		$tax_lines = array();
		foreach ( $taxes as $rate_id => $amount ) {
			$tax_lines[] = array(
				'label'  => WC_Tax::get_rate_label( $rate_id ),
				'amount' => self::money( $amount ),
			);
		}
		$total = $subtotal + $tax_total;

		$customer = 'Jane Smith';
		$address  = self::address();
		$payment  = self::payment_method();

		$order = array(
			'storeName'       => get_bloginfo( 'name' ),
			'storeAddress'    => RKWC_Order_Mapper::store_address(),
			'storePhone'      => RKWC_Order_Mapper::store_phone(),
			'orderNumber'     => '1042',
			'orderDate'       => $date,
			'orderTime'       => $time,
			'orderDateTime'   => $datetime,
			'orderStatus'     => wc_get_order_status_name( 'processing' ),
			'shippingMethod'  => self::shipping_method(),
			'items'           => $items,
			'subtotal'        => self::money( $subtotal ),
			'subtotalInclTax' => self::money( $sub_incl ),
			'discount'        => '',
			'coupons'         => '',
			'couponLines'     => array(),
			// Pickup: no shipping charge (templates hide a zero shipping row).
			'shipping'        => self::money( 0 ),
			'fees'            => '',
			'feeLines'        => array(),
			'discountInclTax'  => '',
			'shippingInclTax'  => self::money( 0 ),
			'feesInclTax'      => '',
			'pricesIncludeTax' => wc_prices_include_tax(),
			'tax'             => self::money( $tax_total ),
			'taxLines'        => $tax_lines,
			'total'           => self::money( $total ),
			'paymentMethod'   => $payment,
			'payments'        => '' !== $payment ? array( array( 'label' => $payment, 'amount' => self::money( $total ) ) ) : array(),
			'customerName'    => $customer,
			'customerEmail'   => 'jane@example.com',
			'customerPhone'   => '555-0100',
			'shippingAddress' => $address,
			'billingAddress'  => $address,
			'customerNote'    => __( 'Please ring the bell when you arrive.', 'receiptkit-for-woocommerce' ),
		);
		$order = array_merge( $order, RKWC_Order_Mapper::amounts( $subtotal, 0, 0, 0, $tax_total, $total ) );
		$order = array_merge( $order, self::meta_fields( $order ) );

		if ( class_exists( 'RKWC_Integration_Orderable' ) && RKWC_Integration_Orderable::is_active() ) {
			$order = array_merge( $order, self::orderable_fields( $now, $count ) );
		}

		$refund = self::refund( $order, $lines ? $lines[0] : null, $payment );

		return array(
			'version' => self::VERSION,
			'order'   => $order,
			'refund'  => $refund,
			// The store's own logo file for the header, or null (RKWC_Store_Logo).
			'logo'    => self::logo(),
		);
	}

	/**
	 * The store's logo, or null. Kept apart from the rest of the sample: a
	 * problem finding the logo never stops the products, prices and address
	 * from being sent.
	 *
	 * @return array|null
	 */
	private static function logo() {
		try {
			return RKWC_Store_Logo::pick();
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * Build the sample and send it to ReceiptKit with the stored key.
	 *
	 * @param string     $apply        "connect" or "all" (see RKWC_Api_Client::send_store_sample).
	 * @param array|null $template_ids "all": only these templates (the picker); null = every one.
	 * @return array|WP_Error { updated, relocalized } or error. Never throws.
	 */
	public static function send( $apply, $template_ids = null ) {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$key     = is_array( $options ) && ! empty( $options['api_key'] ) ? (string) $options['api_key'] : '';
		$base    = is_array( $options ) && ! empty( $options['api_base'] ) ? (string) $options['api_base'] : '';
		if ( '' === $key || '' === $base ) {
			return new WP_Error( 'rkwc_no_key', __( 'Connect ReceiptKit first.', 'receiptkit-for-woocommerce' ) );
		}
		try {
			$sample = self::build();
		} catch ( Throwable $e ) {
			return new WP_Error( 'rkwc_store_sample', $e->getMessage() );
		}
		return self::send_built( $sample, $apply, $template_ids );
	}

	/**
	 * Send a sample already built (the setup card builds it as its own step).
	 *
	 * @param array      $sample       From build().
	 * @param string     $apply        "connect" or "all".
	 * @param array|null $template_ids "all": only these templates; null = every one.
	 * @return array|WP_Error
	 */
	public static function send_built( array $sample, $apply, $template_ids = null ) {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$key     = is_array( $options ) && ! empty( $options['api_key'] ) ? (string) $options['api_key'] : '';
		$base    = is_array( $options ) && ! empty( $options['api_base'] ) ? (string) $options['api_base'] : '';
		if ( '' === $key || '' === $base ) {
			return new WP_Error( 'rkwc_no_key', __( 'Connect ReceiptKit first.', 'receiptkit-for-woocommerce' ) );
		}
		$client = new RKWC_Api_Client( $base, $key );
		// "starters" also adds the Orderable tickets when Orderable is active.
		$integrations = null;
		if ( 'starters' === $apply ) {
			$integrations = class_exists( 'RKWC_Integration_Orderable' ) && RKWC_Integration_Orderable::is_active() ? array( 'orderable' ) : array();
		}
		return $client->send_store_sample( $sample, $apply, $template_ids, $integrations );
	}

	/**
	 * Products for the sample, in order: the best seller, the longest name
	 * (when it's long), one with variations, topped up with best sellers to
	 * at least three, then the priciest of the top REGULARS sellers at BIG_QTY.
	 *
	 * @return array List of { product: WC_Product, qty: int }.
	 */
	public static function pick_products() {
		$candidates = self::candidates();
		if ( ! $candidates ) {
			return array();
		}

		$picked = array();
		$add    = function ( $product, $qty = 1 ) use ( &$picked ) {
			$id = $product->get_id();
			if ( isset( $picked[ $id ] ) ) {
				$picked[ $id ]['qty'] = max( $picked[ $id ]['qty'], $qty );
				return;
			}
			$picked[ $id ] = array(
				'product' => $product,
				'qty'     => $qty,
			);
		};

		$add( $candidates[0] );

		$longest = null;
		foreach ( $candidates as $p ) {
			if ( ! $longest || self::len( $p->get_name() ) > self::len( $longest->get_name() ) ) {
				$longest = $p;
			}
		}
		if ( $longest && self::len( $longest->get_name() ) >= self::LONG_NAME ) {
			$add( $longest );
		}

		foreach ( $candidates as $p ) {
			if ( $p->is_type( 'variation' ) ) {
				$add( $p );
				break;
			}
		}

		// The priciest of the regular sellers, not a one-off catering tray.
		$priciest = null;
		foreach ( array_slice( $candidates, 0, self::REGULARS ) as $p ) {
			if ( ! $priciest || (float) $p->get_price() > (float) $priciest->get_price() ) {
				$priciest = $p;
			}
		}

		foreach ( $candidates as $p ) {
			if ( count( $picked ) >= 3 ) {
				break;
			}
			if ( $p !== $priciest ) {
				$add( $p );
			}
		}
		$add( $priciest, self::BIG_QTY );

		return array_values( $picked );
	}

	/**
	 * Best-selling products that can actually be on an order: published,
	 * purchasable, priced above zero. A variable product stands in as its
	 * first priced variation. Best sellers first; never-sold products only
	 * when nothing has sold yet.
	 *
	 * @return WC_Product[]
	 */
	private static function candidates() {
		$ids = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'posts_per_page'   => self::CANDIDATES,
				'meta_key'         => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded by posts_per_page.
				'orderby'          => array(
					'meta_value_num' => 'DESC',
					'date'           => 'DESC',
				),
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);

		$sold   = array();
		$unsold = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			if ( $product->is_type( 'variable' ) ) {
				$product = self::first_variation( $product );
				if ( ! $product ) {
					continue;
				}
			}
			if ( ! $product->is_purchasable() || (float) $product->get_price() <= 0 ) {
				continue;
			}
			$sales = (int) get_post_meta( $id, 'total_sales', true );
			if ( $sales > 0 ) {
				$sold[] = $product;
			} else {
				$unsold[] = $product;
			}
		}
		return $sold ? $sold : $unsold;
	}

	/**
	 * A variable product's first purchasable, priced variation.
	 *
	 * @param WC_Product $product Variable product.
	 * @return WC_Product|null
	 */
	private static function first_variation( $product ) {
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation && $variation->is_purchasable() && (float) $variation->get_price() > 0 ) {
				return $variation;
			}
		}
		return null;
	}

	/**
	 * Stand-ins when the store has no product to show (a new store): two
	 * generic items, never saved, priced in the store's currency, the second
	 * at qty 2 so the "2 × price" line shows.
	 *
	 * @return array List of { product: WC_Product, qty: int }.
	 */
	private static function example_products() {
		$out = array();
		foreach ( array( array( __( 'Example item', 'receiptkit-for-woocommerce' ), '49', 1 ), array( __( 'Another example item', 'receiptkit-for-woocommerce' ), '12.50', 2 ) ) as $def ) {
			$product = new WC_Product_Simple();
			$product->set_name( $def[0] );
			$product->set_regular_price( $def[1] );
			$product->set_price( $def[1] );
			$out[]   = array(
				'product' => $product,
				'qty'     => $def[2],
			);
		}
		return $out;
	}

	/**
	 * The sample refund, in RKWC_Order_Mapper::map_refund()'s shape.
	 *
	 * @param array       $order   The sample order.
	 * @param array|null  $line    Its first line, from lines(); null for none.
	 * @param string      $payment The payment method's title.
	 * @return array
	 */
	private static function refund( array $order, $line, $payment ) {
		// One unit of the first line back, with its share of each tax:
		// map_refund()'s shape, every amount negative.
		$unit   = $line ? $line['unit'] : 0.0;
		$qty    = $line ? max( 1, (int) $line['qty'] ) : 1;
		$taxes  = array();
		foreach ( ( $line ? $line['taxes'] : array() ) as $rate_id => $amount ) {
			$taxes[ $rate_id ] = $amount / $qty;
		}
		$tax       = array_sum( $taxes );
		$tax_lines = array();
		foreach ( $taxes as $rate_id => $amount ) {
			$tax_lines[] = array(
				'label'  => WC_Tax::get_rate_label( $rate_id ),
				'amount' => self::money( -$amount ),
			);
		}
		$incl   = $line ? $line['total_incl'] / $qty : 0.0;
		$total  = $unit + $tax;
		$items  = $line ? array(
			array_merge(
				$line['item'],
				array(
					'qty'          => '1',
					'price'        => self::money( -$unit ),
					'total'        => self::money( -$unit ),
					'priceInclTax' => self::money( -$incl ),
					'totalInclTax' => self::money( -$incl ),
				)
			),
		) : array();
		$ordered = (float) $order['totalAmount'];

		return array_merge(
			array(
				'context'          => 'refund',
				'storeName'        => $order['storeName'],
				'storeAddress'     => $order['storeAddress'],
				'storePhone'       => $order['storePhone'],
				'refundNumber'     => '1043',
				'refundDate'       => $order['orderDate'],
				'refundTime'       => $order['orderTime'],
				'refundDateTime'   => $order['orderDateTime'],
				'refundReason'     => __( 'Customer changed their mind', 'receiptkit-for-woocommerce' ),
				'refundedVia'      => '' !== $payment ? $payment : __( 'Manual refund', 'receiptkit-for-woocommerce' ),
				'orderNumber'      => $order['orderNumber'],
				'orderDate'        => $order['orderDate'],
				'orderTime'        => $order['orderTime'],
				'orderDateTime'    => $order['orderDateTime'],
				'orderStatus'      => $order['orderStatus'],
				'orderTotal'       => $order['total'],
				'totalRefunded'    => self::money( $total ),
				'remainingTotal'   => self::money( max( 0.0, $ordered - $total ) ),
				'shippingMethod'   => $order['shippingMethod'],
				'items'            => $items,
				'subtotal'         => self::money( -$unit ),
				'subtotalInclTax'  => self::money( -$incl ),
				'discount'         => '',
				'coupons'          => '',
				'couponLines'      => array(),
				'discountInclTax'  => '',
				// No shipping back; blank, as map_refund() sends what isn't given back.
				'shipping'         => '',
				'shippingInclTax'  => '',
				'fees'             => '',
				'feesInclTax'      => '',
				'feeLines'         => array(),
				'pricesIncludeTax' => $order['pricesIncludeTax'],
				'tax'              => $tax_lines ? self::money( -$tax ) : '',
				'taxLines'         => $tax_lines,
				'total'            => self::money( -$total ),
				'paymentMethod'    => $payment,
				'payments'         => array(
					array(
						'label'  => '' !== $payment ? $payment : __( 'Manual refund', 'receiptkit-for-woocommerce' ),
						'amount' => self::money( -$total ),
					),
				),
				'customerName'     => $order['customerName'],
				'customerEmail'    => $order['customerEmail'],
				'customerPhone'    => $order['customerPhone'],
				'shippingAddress'  => $order['shippingAddress'],
				'billingAddress'   => $order['billingAddress'],
			),
			RKWC_Order_Mapper::amounts( -$unit, 0, 0, 0, -$tax, -$total )
		);
	}

	/**
	 * Receipt lines for the picked products, in the mapper's item shape, with
	 * the numbers needed for the totals.
	 *
	 * @param array $picked From pick_products().
	 * @return array
	 */
	private static function lines( array $picked ) {
		$lines  = array();
		$config = RKWC_Order_Mapper::item_config();
		foreach ( $picked as $pick ) {
			$product = $pick['product'];
			$qty     = (int) $pick['qty'];

			$unit       = (float) wc_get_price_excluding_tax( $product );
			$unit_incl  = (float) wc_get_price_including_tax( $product );
			$total      = $unit * $qty;
			$total_incl = (float) wc_get_price_including_tax( $product, array( 'qty' => $qty ) );

			$taxes = array();
			if ( wc_tax_enabled() && $product->is_taxable() ) {
				$rates = WC_Tax::get_base_tax_rates( $product->get_tax_class() );
				$taxes = WC_Tax::calc_tax( $total, $rates, false );
			}

			$parts   = self::item_parts( $product, $config, empty( $lines ) );
			$lines[] = array(
				'qty'        => $qty,
				'unit'       => $unit,
				'total'      => $total,
				'total_incl' => $total_incl,
				'taxes'      => $taxes,
				'item'       => array_merge(
					array(
						'name'         => $parts['name'],
						'sku'          => (string) $product->get_sku(),
						'qty'          => (string) $qty,
						'price'        => self::money( $unit ),
						'total'        => self::money( $total ),
						'priceInclTax' => self::money( $unit_incl ),
						'totalInclTax' => self::money( $total_incl ),
						'meta'         => $parts['meta'],
					),
					$parts['fields']
				),
			);
		}
		return $lines;
	}

	/**
	 * A product's name, meta and item fields as the mapper sends them
	 * (RKWC_Order_Mapper::split_item_meta): a variation's attributes as its
	 * options ("Size: Large"), by the Line items settings. A Custom item field
	 * the product doesn't have shows "…" on the first line, so the designer
	 * shows where it prints, and is blank on the others.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $config  RKWC_Order_Mapper::item_config().
	 * @param bool       $first   The sample's first line.
	 * @return array{name: string, meta: string, fields: array}
	 */
	private static function item_parts( $product, array $config, $first ) {
		$name    = $product->get_name();
		$entries = array();
		if ( $product->is_type( 'variation' ) ) {
			foreach ( $product->get_variation_attributes( false ) as $attr => $value ) {
				if ( '' === (string) $value ) {
					continue;
				}
				$label = wc_attribute_label( $attr, $product );
				if ( taxonomy_exists( $attr ) ) {
					$term  = get_term_by( 'slug', $value, $attr );
					$value = $term && ! is_wp_error( $term ) ? $term->name : $value;
				}
				$entries[] = array(
					'key'       => strtolower( (string) $attr ),
					'label'     => (string) $label,
					'value'     => (string) $value,
					'in_name'   => wc_is_attribute_in_product_name( $value, $name ),
					'variation' => true,
				);
			}
			if ( $config['variant'] ) {
				$title = (string) $product->get_title();
				$name  = '' !== $title ? $title : $name;
			}
		}
		$split  = RKWC_Order_Mapper::split_item_meta( $entries, $config );
		$fields = $split['fields'];
		if ( $first ) {
			foreach ( $config['fields'] as $spec ) {
				if ( '' === $fields[ $spec['field'] ] ) {
					$fields[ $spec['field'] ] = '…';
				}
			}
		}
		return array(
			'name'   => $name,
			'meta'   => $split['meta'],
			'fields' => $fields,
		);
	}

	/**
	 * Merchant-configured order meta fields ("Order meta keys to print"), with
	 * example values, in the mapper's metaFields + flat-key shape.
	 *
	 * @param array $data Data so far (flat keys never overwrite it).
	 * @return array { metaFields, <flat keys> }
	 */
	private static function meta_fields( array $data ) {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$keys    = ( is_array( $options ) && ! empty( $options['meta_keys'] ) && is_array( $options['meta_keys'] ) ) ? $options['meta_keys'] : array();
		$out     = array( 'metaFields' => array() );
		foreach ( $keys as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
			if ( '' === $parts[0] ) {
				continue;
			}
			$label               = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : RKWC_Order_Mapper::humanize_meta_key( $parts[0] );
			$value               = '…';
			$out['metaFields'][] = array(
				'label' => $label,
				'value' => $value,
			);
			$flat = RKWC_Order_Mapper::camelize_meta_key( $parts[0] );
			if ( '' !== $flat && ! array_key_exists( $flat, $data ) && ! array_key_exists( $flat, $out ) ) {
				$out[ $flat ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Orderable fields for a pickup in half an hour, in the store's formats.
	 *
	 * @param WC_DateTime $now        Now.
	 * @param int         $item_count Total quantity.
	 * @return array
	 */
	private static function orderable_fields( $now, $item_count ) {
		$at   = clone $now;
		$at->modify( '+30 minutes' );
		$date = wc_format_datetime( $at );
		$time = wc_format_datetime( $at, wc_time_format() );
		return array(
			'serviceType'     => __( 'Pickup', 'receiptkit-for-woocommerce' ),
			'serviceTypeKey'  => 'pickup',
			'serviceDate'     => $date,
			'serviceTime'     => $time,
			'serviceDateTime' => $date . ' ' . $time,
			'locationName'    => '',
			'tableNumber'     => '',
			'tip'             => '',
			'tipAmount'       => 0,
			'itemCount'       => (string) $item_count,
		);
	}

	/**
	 * The first enabled shipping method's title, else "Local pickup".
	 *
	 * @return string
	 */
	private static function shipping_method() {
		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			$zones   = WC_Shipping_Zones::get_zones();
			$zones[] = array( 'zone_id' => 0 );
			foreach ( $zones as $zone ) {
				$z = WC_Shipping_Zones::get_zone( (int) $zone['zone_id'] );
				if ( ! $z ) {
					continue;
				}
				foreach ( $z->get_shipping_methods( true ) as $method ) {
					$title = trim( (string) $method->get_title() );
					if ( '' !== $title ) {
						return $title;
					}
				}
			}
		}
		return __( 'Local pickup', 'receiptkit-for-woocommerce' );
	}

	/**
	 * The first enabled payment method's title, or blank.
	 *
	 * @return string
	 */
	private static function payment_method() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return '';
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( isset( $gateway->enabled ) && 'yes' === $gateway->enabled ) {
				$title = trim( wp_strip_all_tags( (string) $gateway->get_title() ) );
				if ( '' !== $title ) {
					return $title;
				}
			}
		}
		return '';
	}

	/**
	 * A made-up address laid out the way the store's country writes
	 * addresses (WooCommerce's own country formats).
	 *
	 * @return string
	 */
	private static function address() {
		$country = WC()->countries ? WC()->countries->get_base_country() : '';
		// Orders print the country even when it's the store's own (WC_Order
		// forces it); a plain get_formatted_address() would leave it out.
		add_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		$html = WC()->countries ? WC()->countries->get_formatted_address(
			array(
				'first_name' => 'Jane',
				'last_name'  => 'Smith',
				'address_1'  => '123 Main Street',
				'city'       => 'Springfield',
				'postcode'   => '12345',
				'country'    => $country,
			)
		) : '';
		remove_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		$text = wp_strip_all_tags( str_replace( array( '<br/>', '<br>', '<br />' ), "\n", (string) $html ) );
		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Money as a real print shows it (RKWC_Order_Mapper::money_text).
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return RKWC_Order_Mapper::money_text( wc_price( (float) $amount ) );
	}

	/**
	 * Now, in the store's time zone.
	 *
	 * @return WC_DateTime
	 */
	private static function now() {
		$now = new WC_DateTime();
		$now->setTimezone( new DateTimeZone( wc_timezone_string() ) );
		return $now;
	}

	/**
	 * Characters, not bytes ("bæreposeafgift").
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function len( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
	}
}
