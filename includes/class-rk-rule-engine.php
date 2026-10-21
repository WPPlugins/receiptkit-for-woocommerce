<?php
/**
 * The rule engine — evaluates rules on WooCommerce events and runs print actions.
 *
 * Replaces the old single-route auto-print + manual reprint. For each enabled
 * rule it: waits for the rule's When event, evaluates the If conditions against a
 * fresh order/refund context, and runs each Then print action (respecting copies
 * and per-rule/per-refund de-dupe). Rules whose event is "manual" — or any rule
 * flagged allow_manual — also appear in the order screen's "Order actions" menu.
 *
 * Safety: every event entry point is wrapped so a rule/print failure can never
 * interrupt the order status transition, refund, or checkout. Failures land in an
 * order note, exactly like the previous printer did.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rule_Engine {

	/** Order meta: map of dedupe-key => ISO timestamp of rules already run. */
	const PRINTED_META = '_rkwc_printed';

	/** Order meta: set when "new order" rules found the order empty; the next status change retries them. */
	const CREATED_WAIT_META = '_rkwc_created_wait';

	/** Statuses a "new order" rule never prints: still a draft, or the order died before it was placed. */
	const CREATED_SKIP_STATUSES = array( 'auto-draft', 'draft', 'checkout-draft', 'new', 'failed', 'cancelled', 'trash' );

	/** @var array Plugin options. */
	private $options;

	/** @var array Sanitized rules. */
	private $rules;

	/** @var array Order ids created during this request, keyed by id, waiting for the request to finish. */
	private $created_queue = array();

	/**
	 * @param array $options Plugin options (incl. 'rules').
	 */
	public function __construct( array $options ) {
		$this->options = $options;
		$this->rules   = isset( $options['rules'] ) && is_array( $options['rules'] ) ? $options['rules'] : array();
	}

	/**
	 * Register only the hooks the current rule set actually needs.
	 */
	public function register() {
		$needs = array( 'status_changed' => false, 'refunded' => false, 'created' => false );

		foreach ( $this->rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}
			if ( isset( $needs[ $rule['event'] ] ) ) {
				$needs[ $rule['event'] ] = true;
			}
		}

		// "New order" rules also listen for status changes: an order they found empty retries there.
		if ( $needs['status_changed'] || $needs['created'] ) {
			add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		}
		if ( $needs['refunded'] ) {
			add_action( 'woocommerce_order_refunded', array( $this, 'on_refunded' ), 10, 2 );
		}
		if ( $needs['created'] ) {
			add_action( 'woocommerce_new_order', array( $this, 'on_created' ), 10, 1 );
		}

		// Manual "Order actions" for manual / allow_manual rules (HPOS + legacy safe).
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_actions' ) );
		foreach ( $this->manual_rules() as $rule ) {
			add_action( 'woocommerce_order_action_' . $this->action_key( $rule['id'] ), array( $this, 'on_manual_action' ) );
		}
	}

	/* ─────────────────────────── Event entry points ──────────────────────── */

	/**
	 * Order changed status.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status (bare).
	 * @param string   $to       New status (bare).
	 * @param WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order ) {
		try {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order_id );
			}
			if ( ! $order instanceof WC_Order ) {
				return;
			}

			// A "new order" rule that found this order empty when it was placed gets its turn now.
			if ( $order->get_meta( self::CREATED_WAIT_META ) ) {
				$this->run_created( $order );
			}

			$context = RKWC_Rule_Context::build( $order, 'status_changed', array( 'previous_status' => $from ) );

			foreach ( $this->rules_for( 'status_changed' ) as $rule ) {
				// A status rule only fires when the order reaches its chosen status.
				if ( $rule['status'] !== $to ) {
					continue;
				}
				$this->maybe_run( $order, $rule, $context, $rule['id'], array() );
			}
		} catch ( \Throwable $e ) {
			$this->log( $e );
		} catch ( \Exception $e ) {
			$this->log( $e );
		}
	}

	/**
	 * Order refunded (full or partial). Fires once per refund.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_refunded( $order_id, $refund_id ) {
		try {
			$order  = wc_get_order( $order_id );
			$refund = wc_get_order( $refund_id );
			if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund ) {
				return;
			}

			$context = RKWC_Rule_Context::build( $order, 'refunded', array( 'refund' => $refund ) );

			foreach ( $this->rules_for( 'refunded' ) as $rule ) {
				// Dedupe per refund so partial refunds each print once.
				$this->maybe_run( $order, $rule, $context, $rule['id'] . ':refund_' . $refund_id, array( 'refund' => $refund ) );
			}
		} catch ( \Throwable $e ) {
			$this->log( $e );
		} catch ( \Exception $e ) {
			$this->log( $e );
		}
	}

	/**
	 * Order created. WooCommerce fires woocommerce_new_order from the data
	 * store's create(), before the order's line items, fees and shipping are
	 * saved (classic checkout, REST and most plugins). So the order is only
	 * queued here; the rules run once this request has finished saving it.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_created( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}
		if ( empty( $this->created_queue ) ) {
			add_action( 'shutdown', array( $this, 'flush_created' ), 1 );
		}
		$this->created_queue[ $order_id ] = true;
	}

	/**
	 * End of the request that created the orders: run their "new order" rules
	 * against the saved order.
	 */
	public function flush_created() {
		$queue               = array_keys( $this->created_queue );
		$this->created_queue = array();

		foreach ( $queue as $order_id ) {
			try {
				$order = wc_get_order( $order_id );
				if ( $order instanceof WC_Order ) {
					$this->run_created( $order );
				}
			} catch ( \Throwable $e ) {
				$this->log( $e );
			} catch ( \Exception $e ) {
				$this->log( $e );
			}
		}
	}

	/**
	 * Run the "new order" rules for a saved order. An order with no line items
	 * isn't printed: it's flagged, and its next status change tries again.
	 *
	 * @param WC_Order $order Order.
	 */
	private function run_created( WC_Order $order ) {
		if ( in_array( $order->get_status(), self::CREATED_SKIP_STATUSES, true ) ) {
			return;
		}

		if ( ! count( $order->get_items() ) ) {
			if ( ! $order->get_meta( self::CREATED_WAIT_META ) ) {
				$order->update_meta_data( self::CREATED_WAIT_META, '1' );
				$order->save();
			}
			return;
		}

		if ( $order->get_meta( self::CREATED_WAIT_META ) ) {
			$order->delete_meta_data( self::CREATED_WAIT_META );
			$order->save();
		}

		$context = RKWC_Rule_Context::build( $order, 'created' );
		foreach ( $this->rules_for( 'created' ) as $rule ) {
			$this->maybe_run( $order, $rule, $context, $rule['id'], array() );
		}
	}

	/**
	 * Manual "Order actions" entry. Runs the rule's actions unconditionally
	 * (a deliberate click bypasses both conditions and de-dupe), like the old
	 * reprint. Which rule fired is encoded in the current action hook.
	 *
	 * @param WC_Order $order Order.
	 */
	public function on_manual_action( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$current = current_action(); // e.g. woocommerce_order_action_rkwc_rule_abc.
		$key     = str_replace( 'woocommerce_order_action_', '', (string) $current );

		foreach ( $this->manual_rules() as $rule ) {
			if ( $this->action_key( $rule['id'] ) === $key ) {
				$args = array();
				try {
					$this->run_rule( $order, $rule, RKWC_Rule_Context::build( $order, 'manual' ), $args );
				} catch ( \Throwable $e ) {
					$this->log( $e );
				} catch ( \Exception $e ) {
					$this->log( $e );
				}
				return;
			}
		}
	}

	/* ─────────────────────────── Order-actions menu ──────────────────────── */

	/**
	 * Add a "Print: {name}" entry for each manual / reprintable rule.
	 *
	 * @param array $actions Existing order actions.
	 * @return array
	 */
	public function add_order_actions( $actions ) {
		if ( ! $this->has_key() ) {
			return $actions;
		}
		foreach ( $this->manual_rules() as $rule ) {
			$actions[ $this->action_key( $rule['id'] ) ] = sprintf(
				/* translators: %s: rule name. */
				__( 'Print: %s (ReceiptKit)', 'receiptkit-for-woocommerce' ),
				$rule['name']
			);
		}
		return $actions;
	}

	/* ─────────────────────────────── Internals ───────────────────────────── */

	/**
	 * Enabled rules for a given wake event.
	 *
	 * @param string $event Event.
	 * @return array
	 */
	private function rules_for( $event ) {
		$out = array();
		foreach ( $this->rules as $rule ) {
			if ( ! empty( $rule['enabled'] ) && $rule['event'] === $event ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Rules exposed as manual order actions: explicit "manual" rules, plus any
	 * rule flagged allow_manual. Enabled only (a disabled rule offers no action).
	 *
	 * @return array
	 */
	private function manual_rules() {
		$out = array();
		foreach ( $this->rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}
			if ( 'manual' === $rule['event'] || ! empty( $rule['allow_manual'] ) ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Evaluate a rule's conditions and, if it passes and hasn't already run,
	 * execute its actions and record the de-dupe key.
	 *
	 * @param WC_Order $order       Order.
	 * @param array    $rule        Rule.
	 * @param array    $context     Evaluation context.
	 * @param string   $dedupe_key  Key identifying this rule+instance.
	 * @param array    $args        Extra args for print data (e.g. refund).
	 */
	private function maybe_run( WC_Order $order, array $rule, array $context, $dedupe_key, array $args ) {
		if ( ! RKWC_Rule_Evaluator::matches( $rule, $context ) ) {
			return;
		}

		if ( ! empty( $rule['run_once'] ) && $this->already_printed( $order, $dedupe_key ) ) {
			return;
		}

		$ran = $this->run_rule( $order, $rule, $context, $args );

		if ( $ran && ! empty( $rule['run_once'] ) ) {
			$this->mark_printed( $order, $dedupe_key );
		}
	}

	/**
	 * Print a rule's single destination (respecting copies). Returns true if a
	 * print was attempted (so de-dupe only records when something happened).
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $rule    Rule.
	 * @param array    $context Evaluation context (unused today; available to filters).
	 * @param array    $args    Extra args (e.g. { refund }).
	 * @return bool
	 */
	private function run_rule( WC_Order $order, array $rule, array $context, array $args ) {
		if ( ! $this->has_key() || ! RKWC_Rules::rule_is_printable( $rule ) ) {
			return false;
		}

		$is_refund = isset( $args['refund'] ) && $args['refund'] instanceof WC_Order_Refund;
		$meta_keys = ! empty( $this->options['meta_keys'] ) && is_array( $this->options['meta_keys'] ) ? $this->options['meta_keys'] : array();
		$data      = $is_refund
			? RKWC_Order_Mapper::map_refund( $order, $args['refund'] )
			: RKWC_Order_Mapper::map( $order, $meta_keys );

		$client = new RKWC_Api_Client(
			! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE,
			! empty( $this->options['api_key'] ) ? $this->options['api_key'] : ''
		);

		$copies = isset( $rule['copies'] ) ? max( 1, (int) $rule['copies'] ) : 1;

		for ( $i = 0; $i < $copies; $i++ ) {
			$result = $client->print_receipt(
				$rule['printer_endpoint'],
				$rule['template_id'],
				$data,
				! empty( $rule['drawer'] ) ? $rule['drawer'] : 'NONE',
				! empty( $rule['bridge_id'] ) ? $rule['bridge_id'] : '',
				array(
					'kind'   => 'rule',
					'ruleId' => $rule['id'],
					// What set it off: "manual" from the Order actions menu, else the rule's event.
					'event'  => ! empty( $context['event'] ) ? (string) $context['event'] : ( isset( $rule['event'] ) ? $rule['event'] : '' ),
				)
			);

			$failed   = is_wp_error( $result );
			$delivery = $failed ? null : RKWC_Print_Delivery::from_result( $result );

			if ( $failed ) {
				$order->add_order_note( sprintf(
					/* translators: 1: rule name, 2: error message. */
					__( 'ReceiptKit: “%1$s” print failed — %2$s', 'receiptkit-for-woocommerce' ),
					$rule['name'],
					$result->get_error_message()
				) );
			} elseif ( '' !== $delivery['warning'] ) {
				// ReceiptKit took the job, but the bridge is offline or gone: it won't print.
				$order->add_order_note( RKWC_Print_Delivery::failure_note( $rule['name'], $delivery['warning'] ) );
			} else {
				$order->add_order_note( sprintf(
					/* translators: 1: rule name, 2: printer endpoint. */
					__( 'ReceiptKit: “%1$s” sent to printer (%2$s).', 'receiptkit-for-woocommerce' ),
					$rule['name'],
					$rule['printer_endpoint']
				) );
			}

			// Per-order print history (shown in the order's ReceiptKit meta box).
			RKWC_Print_Log::append(
				$order,
				array_merge(
					array(
						'mode'             => 'bridge',
						'template_id'      => $rule['template_id'],
						'template_name'    => $this->template_name( $rule['template_id'] ),
						'rule_id'          => $rule['id'],
						'rule_name'        => $rule['name'],
						'ok'               => ! $failed,
						'error'            => $failed ? $result->get_error_message() : '',
						'printer_endpoint' => $rule['printer_endpoint'],
						'refund_id'        => $is_refund ? $args['refund']->get_id() : 0,
					),
					$delivery ? RKWC_Print_Delivery::log_fields( $delivery ) : array()
				)
			);
		}

		return true;
	}

	/**
	 * The de-dupe map stored on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function printed_map( WC_Order $order ) {
		$map = $order->get_meta( self::PRINTED_META );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * Whether this dedupe key already ran for the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Dedupe key.
	 * @return bool
	 */
	private function already_printed( WC_Order $order, $key ) {
		$map = $this->printed_map( $order );
		return isset( $map[ $key ] );
	}

	/**
	 * Record that a dedupe key has run.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Dedupe key.
	 */
	private function mark_printed( WC_Order $order, $key ) {
		$map         = $this->printed_map( $order );
		$map[ $key ] = current_time( 'mysql' );
		$order->update_meta_data( self::PRINTED_META, $map );
		$order->save();
	}

	/**
	 * Whether an API key is configured.
	 *
	 * @return bool
	 */
	private function has_key() {
		return ! empty( $this->options['api_key'] ) && 0 === strpos( $this->options['api_key'], 'rk_' );
	}

	/**
	 * Display name of a template, from the briefly cached org config. Falls back
	 * to the id so the log is still readable when the config is unavailable.
	 *
	 * @param string $template_id Template UUID.
	 * @return string
	 */
	private function template_name( $template_id ) {
		$config = RKWC_Api_Client::get_config_cached(
			! empty( $this->options['api_base'] ) ? $this->options['api_base'] : RKWC_DEFAULT_API_BASE,
			! empty( $this->options['api_key'] ) ? $this->options['api_key'] : ''
		);
		if ( is_array( $config ) && ! empty( $config['templates'] ) && is_array( $config['templates'] ) ) {
			foreach ( $config['templates'] as $t ) {
				if ( isset( $t['id'] ) && (string) $t['id'] === (string) $template_id && ! empty( $t['name'] ) ) {
					return (string) $t['name'];
				}
			}
		}
		return (string) $template_id;
	}

	/**
	 * The order-action hook key for a rule id.
	 *
	 * @param string $rule_id Rule id.
	 * @return string
	 */
	private function action_key( $rule_id ) {
		return 'rkwc_' . preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $rule_id );
	}

	/**
	 * Log a caught throwable to the PHP error log (never surfaced to checkout).
	 *
	 * @param mixed $e Throwable/Exception.
	 */
	private function log( $e ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && is_object( $e ) && method_exists( $e, 'getMessage' ) ) {
			error_log( 'ReceiptKit rule engine: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
