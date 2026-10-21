<?php
/**
 * Whether a bridge print actually printed.
 *
 * ReceiptKit accepts a print as soon as it hands the job to the bridge's
 * channel; a bridge that is off or asleep never gets it. So a bridge print
 * has three states in the order's print history:
 *
 *   ✓ printed        the bridge confirmed it
 *   ⏳ sent           waiting for the bridge (or it is retrying an unreachable printer)
 *   ✕ not printed    the bridge was offline, gave up, or never confirmed it
 *
 * At send time ReceiptKit says when the bridge is offline (bridgeWarning);
 * the rest comes from POST /api/bridge/print/status when someone opens the
 * order. Nothing runs in the background and nothing waits during checkout.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Print_Delivery {

	/** Entries still worth asking about (older ones stay as they are). */
	const CHECK_WINDOW = DAY_IN_SECONDS;

	/** A job ReceiptKit has no record of after this long is not confirmed. */
	const UNKNOWN_GRACE = 10 * MINUTE_IN_SECONDS;

	/**
	 * What a successful print response says about delivery.
	 *
	 * @param array $result Decoded POST /api/bridge/print response.
	 * @return array { job_token: string, warning: string } warning '' | 'bridge_offline' | 'bridge_not_found'.
	 */
	public static function from_result( $result ) {
		$result  = is_array( $result ) ? $result : array();
		$warning = isset( $result['bridgeWarning'] ) ? (string) $result['bridgeWarning'] : '';
		return array(
			'job_token' => isset( $result['jobToken'] ) ? sanitize_text_field( (string) $result['jobToken'] ) : '',
			'warning'   => in_array( $warning, array( 'bridge_offline', 'bridge_not_found' ), true ) ? $warning : '',
		);
	}

	/**
	 * Print-log fields for a send: state 'sent', or 'failed' when the bridge is offline.
	 *
	 * @param array $delivery From from_result().
	 * @return array Fields to merge into the RKWC_Print_Log entry.
	 */
	public static function log_fields( array $delivery ) {
		$fields = array( 'job_token' => $delivery['job_token'] );
		if ( '' !== $delivery['warning'] ) {
			$fields['ok']     = false;
			$fields['state']  = 'failed';
			$fields['reason'] = $delivery['warning'];
			$fields['error']  = self::reason_text( $delivery['warning'] );
			$fields['noted']  = true; // The send's own order note already says so.
		} elseif ( '' !== $delivery['job_token'] ) {
			$fields['ok']    = true;
			$fields['state'] = 'sent';
		}
		return $fields;
	}

	/**
	 * Plain-language reason a print didn't print.
	 *
	 * @param string $reason Reason code from ReceiptKit.
	 * @return string
	 */
	public static function reason_text( $reason ) {
		switch ( $reason ) {
			case 'bridge_offline':
				return __( 'The bridge was offline. Start the bridge, then reprint.', 'receiptkit-for-woocommerce' );
			case 'bridge_not_found':
				return __( 'The bridge this print goes to is no longer on your ReceiptKit account. Choose another bridge for the rule under WooCommerce → ReceiptKit → Print rules.', 'receiptkit-for-woocommerce' );
			case 'queue_expired':
				return __( 'The bridge could not reach the printer for an hour and gave up.', 'receiptkit-for-woocommerce' );
			case 'not_confirmed':
				return __( 'The bridge never confirmed it. It may have been off or asleep.', 'receiptkit-for-woocommerce' );
			default:
				/* translators: %s: error code from the bridge. */
				return sprintf( __( 'The bridge reported an error (%s).', 'receiptkit-for-woocommerce' ), $reason ? $reason : 'unknown' );
		}
	}

	/**
	 * The order note for a print that didn't print.
	 *
	 * @param string $what   Template (or rule) name.
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function failure_note( $what, $reason ) {
		return sprintf(
			/* translators: 1: template or rule name, 2: reason. */
			__( 'ReceiptKit: “%1$s” was not printed. %2$s', 'receiptkit-for-woocommerce' ),
			$what,
			self::reason_text( $reason )
		);
	}

	/**
	 * Entries waiting for an answer (sent or retrying, with a job token, recent).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_pending( WC_Order $order ) {
		foreach ( RKWC_Print_Log::entries( $order ) as $e ) {
			if ( self::is_pending( $e ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array $entry Print-log entry.
	 * @return bool
	 */
	private static function is_pending( array $entry ) {
		return self::is_recent( $entry ) && isset( $entry['state'] ) && in_array( $entry['state'], array( 'sent', 'retrying' ), true );
	}

	/**
	 * Pending, or marked offline at send time: bridge status can be a minute
	 * stale, so an "offline" print the bridge did get turns ✓ once it confirms.
	 *
	 * @param array $entry Print-log entry.
	 * @return bool
	 */
	private static function should_check( array $entry ) {
		return self::is_pending( $entry )
			|| ( self::is_recent( $entry ) && isset( $entry['state'], $entry['reason'] ) && 'failed' === $entry['state'] && 'bridge_offline' === $entry['reason'] );
	}

	/**
	 * @param array $entry Print-log entry.
	 * @return bool
	 */
	private static function is_recent( array $entry ) {
		return ! empty( $entry['job_token'] ) && ! empty( $entry['ts'] ) && ( time() - (int) $entry['ts'] ) < self::CHECK_WINDOW;
	}

	/**
	 * Ask ReceiptKit how the order's waiting prints ended and update the log
	 * (and add an order note for each one that didn't print).
	 *
	 * @param WC_Order       $order  Order.
	 * @param RKWC_Api_Client $client API client.
	 * @return bool Whether anything changed.
	 */
	public static function refresh( WC_Order $order, RKWC_Api_Client $client ) {
		$entries = RKWC_Print_Log::entries( $order );
		$tokens  = array();
		foreach ( $entries as $e ) {
			if ( self::should_check( $e ) ) {
				$tokens[] = (string) $e['job_token'];
			}
		}
		if ( empty( $tokens ) ) {
			return false;
		}
		$res = $client->print_status( array_slice( array_unique( $tokens ), 0, 50 ) );
		if ( is_wp_error( $res ) || empty( $res['jobs'] ) || ! is_array( $res['jobs'] ) ) {
			return false; // Leave them waiting; the next look asks again.
		}
		$by_token = array();
		foreach ( $res['jobs'] as $job ) {
			if ( is_array( $job ) && ! empty( $job['jobToken'] ) ) {
				$by_token[ (string) $job['jobToken'] ] = $job;
			}
		}

		$changed = false;
		$notes   = array();
		foreach ( $entries as $i => $e ) {
			if ( ! self::should_check( $e ) || ! isset( $by_token[ $e['job_token'] ] ) ) {
				continue;
			}
			$job    = $by_token[ $e['job_token'] ];
			$status = isset( $job['status'] ) ? (string) $job['status'] : '';
			$reason = isset( $job['reason'] ) ? sanitize_key( (string) $job['reason'] ) : '';
			// Marked offline at send: only a confirmed print changes it.
			if ( 'failed' === $e['state'] && 'printed' !== $status ) {
				continue;
			}
			if ( 'unknown' === $status ) {
				// No record yet: give it a few minutes, then call it unconfirmed.
				$status = ( time() - (int) $e['ts'] ) > self::UNKNOWN_GRACE ? 'not_confirmed' : 'sent';
			}

			$next = $e;
			if ( 'printed' === $status ) {
				$next['state'] = 'printed';
				$next['ok']    = true;
				unset( $next['error'], $next['reason'] );
			} elseif ( 'retrying' === $status ) {
				$next['state'] = 'retrying';
			} elseif ( 'failed' === $status || 'not_confirmed' === $status ) {
				$reason         = 'not_confirmed' === $status ? 'not_confirmed' : $reason;
				$next['state']  = 'failed';
				$next['ok']     = false;
				$next['reason'] = $reason;
				$next['error']  = self::reason_text( $reason );
				if ( empty( $e['noted'] ) ) {
					$next['noted'] = true;
					$what          = ! empty( $e['template_name'] ) ? $e['template_name'] : ( isset( $e['rule_name'] ) ? $e['rule_name'] : '' );
					$notes[]       = self::failure_note( $what, $reason );
				}
			}
			if ( $next !== $e ) {
				$entries[ $i ] = $next;
				$changed       = true;
			}
		}

		if ( $changed ) {
			RKWC_Print_Log::replace( $order, $entries );
			foreach ( $notes as $note ) {
				$order->add_order_note( $note );
			}
		}
		return $changed;
	}
}
