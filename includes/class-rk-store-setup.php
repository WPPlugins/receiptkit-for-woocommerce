<?php
/**
 * "Setting up your receipts": the card shown once after connecting, while
 * ReceiptKit's new templates get this store's preview data and logo.
 *
 * The connect callback only marks setup as pending (so returning from
 * ReceiptKit is instant); the settings page then runs the real steps over
 * AJAX and shows each as it finishes:
 *
 *   build  RKWC_Store_Sample::build() (+ RKWC_Store_Logo::pick())
 *   send   POST the sample to ReceiptKit (apply=connect)
 *
 * and ends on a preview of the store's Customer Receipt. Connecting and
 * printing never depend on it; a failure offers Try again.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Store_Setup {

	/** Set by the connect callback; cleared when setup finishes or is dismissed. */
	const PENDING_OPTION = 'rkwc_store_setup_pending';

	/** AJAX action (also the nonce action). */
	const ACTION = 'rkwc_store_setup';

	/** The built sample between the two steps (per user). */
	const TRANSIENT = 'rkwc_store_setup_';

	public function register() {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax' ) );
	}

	/** After a successful connect: run setup on the next settings page load. */
	public static function mark_pending() {
		update_option( self::PENDING_OPTION, time(), false );
	}

	public static function is_pending() {
		return (bool) get_option( self::PENDING_OPTION, false );
	}

	/**
	 * Script config for the card (the settings page localizes it when pending).
	 *
	 * @param string $api_base ReceiptKit base URL.
	 * @return array
	 */
	public static function script_config( $api_base ) {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::ACTION ),
			'action'  => self::ACTION,
			'editBase' => untrailingslashit( $api_base ) . '/dashboard/templates/',
			'i18n'    => array(
				'ready'        => __( 'Your receipts are ready', 'receiptkit-for-woocommerce' ),
				'logoSkipped'  => __( 'No logo found', 'receiptkit-for-woocommerce' ),
				'failed'       => __( 'We couldn’t set up your template previews.', 'receiptkit-for-woocommerce' ),
				'failedNote'   => __( 'Printing works either way.', 'receiptkit-for-woocommerce' ),
				'previewAlt'   => __( 'Your customer receipt', 'receiptkit-for-woocommerce' ),
				/* translators: 1: position, 2: number of templates. */
				'position'     => __( '%1$d of %2$d', 'receiptkit-for-woocommerce' ),
				'created'      => __( 'New', 'receiptkit-for-woocommerce' ),
				'updated'      => __( 'Updated', 'receiptkit-for-woocommerce' ),
				'prev'         => __( 'Previous template', 'receiptkit-for-woocommerce' ),
				'next'         => __( 'Next template', 'receiptkit-for-woocommerce' ),
			),
		);
	}

	/**
	 * The card (markup only; assets/js/store-setup.js runs the steps).
	 */
	public static function render_card() {
		if ( ! self::is_pending() ) {
			return;
		}
		$steps = array(
			'connected' => __( 'Connected', 'receiptkit-for-woocommerce' ),
			'populate'  => __( 'Populating your template preview data…', 'receiptkit-for-woocommerce' ),
			'logo'      => __( 'Adding your logo', 'receiptkit-for-woocommerce' ),
			'prepare'   => __( 'Preparing your templates', 'receiptkit-for-woocommerce' ),
		);
		echo '<section class="rkwc-card rkwc-setup" data-rkwc-setup aria-live="polite">';
		echo '<div class="rkwc-setup__body">';
		echo '<div class="rkwc-setup__main">';
		echo '<h2 class="rkwc-setup__title" data-rkwc-setup-title>' . esc_html__( 'Setting up your receipts', 'receiptkit-for-woocommerce' ) . '</h2>';
		echo '<ol class="rkwc-setup__steps" data-rkwc-setup-steps>';
		foreach ( $steps as $key => $label ) {
			$state = 'connected' === $key ? 'done' : 'todo';
			echo '<li class="rkwc-setup__step" data-step="' . esc_attr( $key ) . '" data-state="' . esc_attr( $state ) . '"><span class="rkwc-setup__icon" aria-hidden="true"></span><span class="rkwc-setup__label">' . esc_html( $label ) . '</span></li>';
		}
		echo '</ol>';
		echo '<ul class="rkwc-setup__done" data-rkwc-setup-done hidden></ul>';
		echo '<p class="rkwc-setup__error" data-rkwc-setup-error hidden></p>';
		echo '<div class="rkwc-setup__actions" data-rkwc-setup-actions hidden>';
		echo '<a class="button button-primary" href="#printers" data-rkwc-setup-printers>' . esc_html__( 'Choose a printer →', 'receiptkit-for-woocommerce' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( untrailingslashit( RKWC_Plugin::get_options()['api_base'] ?? RKWC_DEFAULT_API_BASE ) . '/dashboard/templates' ) . '" target="_blank" rel="noopener" data-rkwc-setup-edit>' . esc_html__( 'Edit in designer', 'receiptkit-for-woocommerce' ) . '</a> ';
		echo '<button type="button" class="button-link" data-rkwc-setup-close>' . esc_html__( 'Close', 'receiptkit-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '<div class="rkwc-setup__actions" data-rkwc-setup-retry hidden>';
		echo '<button type="button" class="button button-primary" data-rkwc-setup-again>' . esc_html__( 'Try again', 'receiptkit-for-woocommerce' ) . '</button> ';
		echo '<button type="button" class="button-link" data-rkwc-setup-close>' . esc_html__( 'Close', 'receiptkit-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '</div>';
		// One template at a time; ‹ › browse every one the connect set up.
		echo '<figure class="rkwc-setup__preview" data-rkwc-setup-preview hidden>';
		echo '<figcaption class="rkwc-setup__pv-head"><span class="rkwc-setup__pv-tag" data-rkwc-setup-pv-tag></span><span class="rkwc-setup__pv-count" data-rkwc-setup-pv-count></span></figcaption>';
		// Full receipt, scrollable: a long one would otherwise be cut off.
		echo '<div class="rkwc-setup__pv-frame"><img alt="" data-rkwc-setup-img /></div>';
		echo '<div class="rkwc-setup__pv-nav" data-rkwc-setup-pv-nav hidden>';
		echo '<button type="button" class="button" data-rkwc-setup-pv-prev aria-label="' . esc_attr__( 'Previous template', 'receiptkit-for-woocommerce' ) . '">‹</button>';
		echo '<span class="rkwc-setup__pv-name" data-rkwc-setup-pv-name></span>';
		echo '<button type="button" class="button" data-rkwc-setup-pv-next aria-label="' . esc_attr__( 'Next template', 'receiptkit-for-woocommerce' ) . '">›</button>';
		echo '</div>';
		echo '</figure>';
		echo '</div></section>';
	}

	/**
	 * AJAX: step = build | send | dismiss.
	 */
	public function ajax() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		$key  = self::TRANSIENT . get_current_user_id();

		if ( 'dismiss' === $step ) {
			delete_option( self::PENDING_OPTION );
			delete_transient( $key );
			wp_send_json_success();
		}

		if ( 'build' === $step ) {
			try {
				$sample = RKWC_Store_Sample::build();
			} catch ( Throwable $e ) {
				wp_send_json_error( array( 'message' => $e->getMessage() ) );
			}
			set_transient( $key, $sample, 10 * MINUTE_IN_SECONDS );
			wp_send_json_success(
				array(
					'items' => isset( $sample['order']['items'] ) ? count( $sample['order']['items'] ) : 0,
					'logo'  => ! empty( $sample['logo'] ),
				)
			);
		}

		if ( 'send' === $step ) {
			$sample = get_transient( $key );
			$res    = is_array( $sample ) ? RKWC_Store_Sample::send_built( $sample, 'connect' ) : RKWC_Store_Sample::send( 'connect' );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ) );
			}
			delete_transient( $key );
			delete_option( self::PENDING_OPTION );
			RKWC_Template_Cache::clear();

			$templates = isset( $res['templates'] ) && is_array( $res['templates'] ) ? $res['templates'] : array();
			$preview   = '';
			foreach ( $templates as $t ) {
				if ( ! empty( $t['id'] ) && ( '' === $preview || false !== stripos( (string) ( isset( $t['name'] ) ? $t['name'] : '' ), 'Customer Receipt' ) ) ) {
					$preview = (string) $t['id'];
				}
			}
			$updated = isset( $res['updated'] ) ? (int) $res['updated'] : 0;
			// Templates the account already had (a reconnect): left as they are.
			$kept    = isset( $res['kept'] ) ? (int) $res['kept'] : 0;
			$summary = array();
			if ( $updated > 0 || 0 === $kept ) {
				$summary[] = ! empty( $res['relocalized'] )
					/* translators: %d: number of templates. */
					? sprintf( _n( '%d template set up in your store’s language', '%d templates set up in your store’s language', $updated, 'receiptkit-for-woocommerce' ), $updated )
					/* translators: %d: number of templates. */
					: sprintf( _n( '%d template set up', '%d templates set up', $updated, 'receiptkit-for-woocommerce' ), $updated );
				$summary[] = ! empty( $res['logo'] )
					? __( 'Your logo, example items and prices', 'receiptkit-for-woocommerce' )
					: __( 'Your example items and prices', 'receiptkit-for-woocommerce' );
			}
			if ( $kept > 0 ) {
				/* translators: %d: number of templates. */
				$summary[] = sprintf( _n( '%d existing template kept as it was', '%d existing templates kept as they were', $kept, 'receiptkit-for-woocommerce' ), $kept );
			}
			if ( $kept > 0 ) {
				$hint = __( 'To show your store’s items in your existing templates, use “Update previews from my store” on the Templates tab.', 'receiptkit-for-woocommerce' );
			} elseif ( empty( $res['logo'] ) ) {
				$hint = __( 'No logo that prints well was found. You can add one in the designer.', 'receiptkit-for-woocommerce' );
			} else {
				$hint = '';
			}
			// Every template the connect created or updated, for the card's
			// preview browser (created first, as the server orders them).
			$list = array();
			foreach ( $templates as $t ) {
				if ( ! empty( $t['id'] ) ) {
					$list[] = array(
						'id'      => (string) $t['id'],
						'name'    => isset( $t['name'] ) ? (string) $t['name'] : '',
						'created' => ! empty( $t['created'] ),
					);
				}
			}
			wp_send_json_success(
				array(
					'summary'   => $summary,
					'hint'      => $hint,
					'preview'   => $preview,
					'templates' => $list,
				)
			);
		}

		wp_send_json_error( array( 'message' => 'Unknown step.' ), 400 );
	}
}
