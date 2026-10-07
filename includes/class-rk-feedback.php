<?php
/**
 * Optional "Quick feedback" dialog when the plugin is deactivated.
 *
 * On the Plugins screen, clicking this plugin's "Deactivate" link opens a
 * small dialog asking why (assets/js/deactivate-feedback.js). Nothing is
 * sent unless the user picks a reason and clicks "Send & deactivate"; then
 * the reason, an optional note and an optional email go to ReceiptKit
 * (POST /api/integrations/woocommerce/feedback) from the server, with the
 * API key only when the store is connected. The store URL travels in
 * WordPress's default User-Agent. Deactivation always goes ahead, whether
 * or not the send worked. See readme "External services".
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Feedback {

	/** AJAX action and nonce action. */
	const ACTION = 'rkwc_deactivate_feedback';

	/** Longest note sent. */
	const NOTE_MAX = 2000;

	/** Register hooks. */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		// admin_footer, not admin_footer-plugins.php: that one runs after the
		// footer scripts, so the script would find no dialog and the link would
		// deactivate straight away. render_dialog() checks for plugins.php.
		add_action( 'admin_footer', array( $this, 'render_dialog' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax_send' ) );
	}

	/**
	 * Reason codes (kept in step with FEEDBACK_REASONS in ReceiptKit's
	 * src/lib/woo-support.ts) and their labels.
	 *
	 * @return array<string, string>
	 */
	public static function reasons() {
		return array(
			'temporary'       => __( 'It’s temporary / I’m testing', 'receiptkit-for-woocommerce' ),
			'no_printer'      => __( 'I couldn’t get my printer to work', 'receiptkit-for-woocommerce' ),
			'setup_hard'      => __( 'Setup was too complicated', 'receiptkit-for-woocommerce' ),
			'missing_feature' => __( 'It’s missing a feature I need', 'receiptkit-for-woocommerce' ),
			'too_expensive'   => __( 'It’s too expensive', 'receiptkit-for-woocommerce' ),
			'other_plugin'    => __( 'I switched to another plugin', 'receiptkit-for-woocommerce' ),
			'not_needed'      => __( 'I don’t need it anymore', 'receiptkit-for-woocommerce' ),
			'other'           => __( 'Other', 'receiptkit-for-woocommerce' ),
		);
	}

	/** Whether this request is the Plugins screen for someone who can deactivate. */
	private static function applies() {
		return current_user_can( 'activate_plugins' ) && ! is_network_admin();
	}

	/**
	 * Load the dialog's script and styles on plugins.php only.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( $hook ) {
		if ( 'plugins.php' !== $hook || ! self::applies() ) {
			return;
		}
		$css = 'assets/css/support.css';
		$js  = 'assets/js/deactivate-feedback.js';
		wp_enqueue_style( 'rkwc-support', RKWC_PLUGIN_URL . $css, array(), self::ver( $css ) );
		wp_enqueue_script( 'rkwc-deactivate-feedback', RKWC_PLUGIN_URL . $js, array(), self::ver( $js ), true );
		wp_localize_script(
			'rkwc-deactivate-feedback',
			'rkwcFeedback',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::ACTION,
				'nonce'    => wp_create_nonce( self::ACTION ),
				'plugin'   => RKWC_PLUGIN_BASENAME,
				'timeout'  => 3500,
				'sending'  => __( 'Sending…', 'receiptkit-for-woocommerce' ),
			)
		);
	}

	/**
	 * Asset version: file time, so an edit busts the cache.
	 *
	 * @param string $rel Path relative to the plugin dir.
	 * @return string
	 */
	public static function ver( $rel ) {
		$path = RKWC_PLUGIN_DIR . $rel;
		return file_exists( $path ) ? (string) filemtime( $path ) : RKWC_VERSION;
	}

	/** The dialog markup (hidden until the Deactivate link is clicked). */
	public function render_dialog() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! self::applies() ) {
			return;
		}
		$user  = wp_get_current_user();
		$email = ( $user && $user->exists() ) ? (string) $user->user_email : '';
		?>
		<dialog id="rkwc-feedback" class="rkwc-feedback" aria-labelledby="rkwc-feedback-title" aria-describedby="rkwc-feedback-intro">
			<form method="dialog" class="rkwc-feedback__form">
				<div class="rkwc-feedback__head">
					<h2 id="rkwc-feedback-title"><?php esc_html_e( 'Quick feedback', 'receiptkit-for-woocommerce' ); ?></h2>
					<button type="button" class="rkwc-feedback__close" data-rkwc-close aria-label="<?php esc_attr_e( 'Close', 'receiptkit-for-woocommerce' ); ?>"><span aria-hidden="true">&times;</span></button>
				</div>
				<p id="rkwc-feedback-intro"><?php esc_html_e( 'If you have a moment, tell us why you’re deactivating ReceiptKit. It’s optional.', 'receiptkit-for-woocommerce' ); ?></p>
				<fieldset class="rkwc-feedback__reasons">
					<legend class="screen-reader-text"><?php esc_html_e( 'Why are you deactivating?', 'receiptkit-for-woocommerce' ); ?></legend>
					<?php foreach ( self::reasons() as $code => $label ) : ?>
						<label><input type="radio" name="rkwc_reason" value="<?php echo esc_attr( $code ); ?>" /> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<label class="rkwc-feedback__label" for="rkwc-feedback-note"><?php esc_html_e( 'Anything else you’d like to tell us? (optional)', 'receiptkit-for-woocommerce' ); ?></label>
				<textarea id="rkwc-feedback-note" class="large-text" rows="3" maxlength="<?php echo (int) self::NOTE_MAX; ?>"></textarea>
				<label class="rkwc-feedback__contact"><input type="checkbox" id="rkwc-feedback-contact" aria-controls="rkwc-feedback-email-row" aria-expanded="false" /> <?php esc_html_e( 'You can email me about this', 'receiptkit-for-woocommerce' ); ?></label>
				<p id="rkwc-feedback-email-row" class="rkwc-feedback__email" hidden>
					<label for="rkwc-feedback-email"><?php esc_html_e( 'Your email', 'receiptkit-for-woocommerce' ); ?></label>
					<input type="email" id="rkwc-feedback-email" class="regular-text" maxlength="254" autocomplete="email" value="<?php echo esc_attr( $email ); ?>" />
				</p>
				<p class="rkwc-feedback__privacy description"><?php esc_html_e( 'Sends your answer, your store URL, the plugin and WooCommerce versions and, if your store is connected, its ReceiptKit key to ReceiptKit. Nothing else.', 'receiptkit-for-woocommerce' ); ?></p>
				<div class="rkwc-feedback__actions">
					<button type="button" class="button button-primary" data-rkwc-send disabled><?php esc_html_e( 'Send & deactivate', 'receiptkit-for-woocommerce' ); ?></button>
					<button type="button" class="button" data-rkwc-skip><?php esc_html_e( 'Skip & deactivate', 'receiptkit-for-woocommerce' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
	}

	/** AJAX: send the feedback to ReceiptKit. The page deactivates afterwards either way. */
	public function ajax_send() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_ajax_referer() above.
		$reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$note   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$email  = ( ! empty( $_POST['contact'] ) && isset( $_POST['email'] ) ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$body = self::body( $reason, $note, $email );
		if ( null === $body ) {
			wp_send_json_error( array( 'message' => 'invalid_reason' ), 400 );
		}

		$options = RKWC_Plugin::get_options();
		$result  = RKWC_Api_Client::send_feedback( $options['api_base'], $options['api_key'], $body );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success();
	}

	/**
	 * The JSON body: the reason, plus the note and email only when given.
	 *
	 * @param string $reason Reason code.
	 * @param string $note   Note (already sanitized).
	 * @param string $email  Email, or '' when the user didn't tick the box.
	 * @return array|null Null for an unknown reason.
	 */
	public static function body( $reason, $note, $email ) {
		if ( ! array_key_exists( (string) $reason, self::reasons() ) ) {
			return null;
		}
		$body = array( 'reason' => (string) $reason );
		$note = trim( (string) $note );
		if ( '' !== $note ) {
			$body['note'] = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::NOTE_MAX ) : substr( $note, 0, self::NOTE_MAX );
		}
		$email = trim( (string) $email );
		if ( '' !== $email && is_email( $email ) ) {
			$body['email'] = $email;
		}
		return $body;
	}
}
