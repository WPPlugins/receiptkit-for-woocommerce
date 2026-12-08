<?php
/**
 * "Your auto-print rule is on, but no printer is connected."
 *
 * Stores that switch a print rule on without a Receipt Bridge (or whose
 * bridge lost its printers) get no prints and, until now, no sign of it
 * outside the order notes. This shows a warning on every wp-admin page for
 * users who manage WooCommerce, with a link to the Printers & bridges tab and
 * "Remind me in 7 days" (per user).
 *
 * Cost on ordinary admin pages: one transient read. The state is computed from
 * the org config (GET /api/org/config) at most once an hour, never inline on
 * an ordinary admin page: when the cached state is missing, a single WP-Cron
 * event refreshes it in the background. ReceiptKit's own settings page and
 * the order screen already load the config, so they refresh the state for
 * free. Saving rules clears it. Any API error means "unknown": no notice.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Print_Health {

	/** Transient holding the computed state (array). */
	const TRANSIENT = 'rkwc_print_health';

	/** How long a computed state is trusted. */
	const TTL = HOUR_IN_SECONDS;

	/** How long an "unknown" (API error) state is kept before trying again. */
	const ERROR_TTL = 15 * MINUTE_IN_SECONDS;

	/** WP-Cron hook for the background refresh. */
	const CRON_HOOK = 'rkwc_refresh_print_health';

	/** User meta: the notice is snoozed until this Unix time. */
	const SNOOZE_META = 'rkwc_print_health_snoozed_until';

	/** Snooze length for "Remind me in 7 days". */
	const SNOOZE = 7 * DAY_IN_SECONDS;

	/** Option: successful browser prints logged on this site (all time). */
	const BROWSER_PRINTS_OPTION = 'rkwc_browser_print_count';

	/** Browser prints at which the order screen suggests automatic printing. */
	const ORDER_NUDGE_MIN_PRINTS = 3;

	/** User meta: the order-screen suggestion was closed. */
	const ORDER_NUDGE_DISMISSED = 'rkwc_order_nudge_dismissed';

	/** States. */
	const OK         = 'ok';
	const NO_PRINTER = 'no_printer';
	const MISSING    = 'missing_printer';
	const NO_TEMPLATE = 'missing_template';
	const UNKNOWN    = 'unknown';

	/** @var array Plugin options. */
	private $options;

	/**
	 * @param array $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Wire up hooks.
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_rkwc_snooze_print_health', array( $this, 'handle_snooze' ) );
		add_action( 'admin_post_rkwc_dismiss_order_nudge', array( $this, 'handle_dismiss_order_nudge' ) );
		add_action( 'update_option_' . RKWC_Plugin::OPTION_KEY, array( __CLASS__, 'clear' ) );
		add_action( 'add_option_' . RKWC_Plugin::OPTION_KEY, array( __CLASS__, 'clear' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'refresh' ) );
	}

	/* ─────────────────────────────── State ─────────────────────────────── */

	/**
	 * Whether a usable API key is configured.
	 *
	 * @param array $options Plugin options.
	 * @return bool
	 */
	private static function has_key( array $options ) {
		return ! empty( $options['api_key'] ) && 0 === strpos( (string) $options['api_key'], 'rk_' );
	}

	/**
	 * Enabled rules from the stored options.
	 *
	 * @param array $options Plugin options.
	 * @return array
	 */
	private static function enabled_rules( array $options ) {
		$out = array();
		foreach ( RKWC_Rules::from_options( $options ) as $rule ) {
			if ( ! empty( $rule['enabled'] ) && 'manual' !== ( isset( $rule['event'] ) ? $rule['event'] : '' ) ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Pure: the state from the enabled rules and an org config.
	 *
	 * no_printer      an automatic rule is on and the account has no printer at all
	 * missing_printer a rule points at a printer the account no longer has
	 * missing_template a rule's template isn't one of the account's templates
	 *                 (deleted, or from another ReceiptKit account, e.g. settings
	 *                 copied from a test site): the bridge can't load it
	 * ok              otherwise (including no enabled rules)
	 *
	 * @param array               $rules  Enabled automatic rules.
	 * @param array|WP_Error|null $config Org config.
	 * @return array { state, rules }
	 */
	public static function evaluate( array $rules, $config ) {
		if ( empty( $rules ) ) {
			return array( 'state' => self::OK, 'rules' => 0 );
		}
		if ( ! is_array( $config ) ) {
			return array( 'state' => self::UNKNOWN, 'rules' => count( $rules ) );
		}
		$endpoints = array();
		foreach ( isset( $config['printers'] ) && is_array( $config['printers'] ) ? $config['printers'] : array() as $p ) {
			if ( ! empty( $p['printerEndpoint'] ) ) {
				$endpoints[] = (string) $p['printerEndpoint'];
			}
		}
		if ( empty( $endpoints ) ) {
			return array( 'state' => self::NO_PRINTER, 'rules' => count( $rules ) );
		}
		$missing = 0;
		foreach ( $rules as $rule ) {
			$ep = isset( $rule['printer_endpoint'] ) ? (string) $rule['printer_endpoint'] : '';
			if ( '' === $ep || ! in_array( $ep, $endpoints, true ) ) {
				$missing++;
			}
		}
		if ( $missing > 0 ) {
			return array( 'state' => self::MISSING, 'rules' => $missing );
		}
		// Templates: only when the config lists them (an older or partial
		// config must never raise a false alarm).
		if ( isset( $config['templates'] ) && is_array( $config['templates'] ) ) {
			$template_ids = array();
			foreach ( $config['templates'] as $t ) {
				if ( is_array( $t ) && ! empty( $t['id'] ) ) {
					$template_ids[] = (string) $t['id'];
				}
			}
			$no_template = 0;
			foreach ( $rules as $rule ) {
				$tid = isset( $rule['template_id'] ) ? (string) $rule['template_id'] : '';
				if ( '' !== $tid && ! in_array( $tid, $template_ids, true ) ) {
					$no_template++;
				}
			}
			if ( $no_template > 0 ) {
				return array( 'state' => self::NO_TEMPLATE, 'rules' => $no_template );
			}
		}
		return array( 'state' => self::OK, 'rules' => 0 );
	}

	/**
	 * Store a state computed from a config the caller already loaded
	 * (settings page, order screen). Never calls the API.
	 *
	 * @param array|WP_Error|null $config Org config.
	 */
	public static function record_from_config( $config ) {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$options = is_array( $options ) ? $options : array();
		if ( ! self::has_key( $options ) || ! is_array( $config ) ) {
			return;
		}
		$state = self::evaluate( self::enabled_rules( $options ), $config );
		set_transient( self::TRANSIENT, $state, self::TTL );
	}

	/**
	 * Recompute the state (WP-Cron). Uses the shared, briefly cached config.
	 */
	public static function refresh() {
		$options = get_option( RKWC_Plugin::OPTION_KEY, array() );
		$options = is_array( $options ) ? $options : array();
		if ( ! self::has_key( $options ) ) {
			set_transient( self::TRANSIENT, array( 'state' => self::OK, 'rules' => 0 ), self::TTL );
			return;
		}
		$rules = self::enabled_rules( $options );
		if ( empty( $rules ) ) {
			set_transient( self::TRANSIENT, array( 'state' => self::OK, 'rules' => 0 ), self::TTL );
			return;
		}
		$config = RKWC_Api_Client::get_config_cached(
			! empty( $options['api_base'] ) ? $options['api_base'] : RKWC_DEFAULT_API_BASE,
			$options['api_key']
		);
		$state = self::evaluate( $rules, $config );
		set_transient( self::TRANSIENT, $state, self::UNKNOWN === $state['state'] ? self::ERROR_TTL : self::TTL );
	}

	/** Forget the state (rules saved, account changed). */
	public static function clear() {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * The cached state, or null when it isn't known yet (a background refresh
	 * is then scheduled). Never calls the API.
	 *
	 * @return array|null
	 */
	private function cached_state() {
		$state = get_transient( self::TRANSIENT );
		if ( is_array( $state ) && isset( $state['state'] ) ) {
			return $state;
		}
		// No enabled rules: nothing to check, no API call needed.
		if ( ! self::has_key( $this->options ) || empty( self::enabled_rules( $this->options ) ) ) {
			return array( 'state' => self::OK, 'rules' => 0 );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
		return null;
	}

	/* ─────────────────────────────── Notice ────────────────────────────── */

	/** URL of the Printers & bridges tab. */
	public static function printers_tab_url() {
		return admin_url( 'admin.php?page=' . RKWC_Settings::PAGE_SLUG ) . '#printers';
	}

	/**
	 * Whether the site-wide notice shows for the current user right now.
	 * Used by the settings page to hold back its own bridge nudge.
	 *
	 * @return bool
	 */
	public function notice_visible() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::has_key( $this->options ) ) {
			return false;
		}
		$snoozed = (int) get_user_meta( get_current_user_id(), self::SNOOZE_META, true );
		if ( $snoozed > time() ) {
			return false;
		}
		$state = $this->cached_state();
		return is_array( $state ) && in_array( $state['state'], array( self::NO_PRINTER, self::MISSING, self::NO_TEMPLATE ), true );
	}

	/**
	 * Render the warning (admin_notices).
	 */
	public function render_notice() {
		if ( ! $this->notice_visible() ) {
			return;
		}
		$state  = get_transient( self::TRANSIENT );
		$snooze = wp_nonce_url( admin_url( 'admin-post.php?action=rkwc_snooze_print_health' ), 'rkwc_snooze_print_health' );

		if ( is_array( $state ) && self::NO_TEMPLATE === $state['state'] ) {
			$headline = __( 'ReceiptKit: a print rule’s template isn’t in your ReceiptKit account — orders for that rule aren’t printing.', 'receiptkit-for-woocommerce' );
			$body     = __( 'This happens when settings were copied from a site connected to a different account, or the template was deleted. Choose a template for the rule.', 'receiptkit-for-woocommerce' );
			$cta      = __( 'Open print rules', 'receiptkit-for-woocommerce' );
			$url      = admin_url( 'admin.php?page=' . RKWC_Settings::PAGE_SLUG ) . '#rules';
		} elseif ( is_array( $state ) && self::MISSING === $state['state'] ) {
			$headline = __( 'ReceiptKit: a print rule’s printer is no longer connected — orders for that rule aren’t printing.', 'receiptkit-for-woocommerce' );
			$body     = __( 'Pick a connected printer for the rule, or check that the Receipt Bridge computer is on and still has the printer.', 'receiptkit-for-woocommerce' );
			$cta      = __( 'Open print rules', 'receiptkit-for-woocommerce' );
			$url      = admin_url( 'admin.php?page=' . RKWC_Settings::PAGE_SLUG ) . '#rules';
		} else {
			$headline = __( 'ReceiptKit: your auto-print rule is on, but no printer is connected — new orders aren’t printing.', 'receiptkit-for-woocommerce' );
			$body     = __( 'Install the free Receipt Bridge on the computer next to your printer (about 5 minutes) and orders print by themselves.', 'receiptkit-for-woocommerce' );
			$cta      = __( 'Connect a printer', 'receiptkit-for-woocommerce' );
			$url      = self::printers_tab_url();
		}

		echo '<div class="notice notice-warning rkwc-print-health-notice"><p><strong>' . esc_html( $headline ) . '</strong> ' . esc_html( $body ) . '</p><p>';
		echo '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $cta ) . '</a> ';
		echo '<a class="button-link" style="margin-left:8px" href="' . esc_url( $snooze ) . '">' . esc_html__( 'Remind me in 7 days', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * "Remind me in 7 days": snooze for this user, back to where they were.
	 */
	public function handle_snooze() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_snooze_print_health' );
		update_user_meta( get_current_user_id(), self::SNOOZE_META, time() + self::SNOOZE );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/* ─────────────────────────── Order-screen nudge ─────────────────────── */

	/** Count one successful browser print on this site. */
	public static function count_browser_print() {
		update_option( self::BROWSER_PRINTS_OPTION, (int) get_option( self::BROWSER_PRINTS_OPTION, 0 ) + 1, false );
	}

	/**
	 * Whether the order screen suggests automatic printing: no printer on the
	 * account, and 3+ browser prints (this site's count, or ReceiptKit's
	 * 30-day count from the config), and not closed by this user.
	 *
	 * @param array               $printers Printers on the account (already loaded).
	 * @param array|WP_Error|null $config   Org config (already loaded), for usage.
	 * @return bool
	 */
	public static function show_order_nudge( array $printers, $config ) {
		if ( ! empty( $printers ) || ! is_array( $config ) ) {
			return false;
		}
		if ( get_user_meta( get_current_user_id(), self::ORDER_NUDGE_DISMISSED, true ) ) {
			return false;
		}
		$local  = (int) get_option( self::BROWSER_PRINTS_OPTION, 0 );
		$remote = ( isset( $config['usage'] ) && is_array( $config['usage'] ) && isset( $config['usage']['browserPrints30d'] ) ) ? (int) $config['usage']['browserPrints30d'] : 0;
		return max( $local, $remote ) >= self::ORDER_NUDGE_MIN_PRINTS;
	}

	/**
	 * "Don’t show again" on the order-screen suggestion: close it for this user.
	 */
	public function handle_dismiss_order_nudge() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'receiptkit-for-woocommerce' ) );
		}
		check_admin_referer( 'rkwc_dismiss_order_nudge' );
		update_user_meta( get_current_user_id(), self::ORDER_NUDGE_DISMISSED, time() );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Render the order-screen suggestion (inside the ReceiptKit box).
	 */
	public static function render_order_nudge() {
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=rkwc_dismiss_order_nudge' ), 'rkwc_dismiss_order_nudge' );
		echo '<p class="rkwc-chooser__nudge description" style="margin-top:8px;padding:8px;background:#fcf9e8;border-left:4px solid #dba617">';
		echo '<strong>' . esc_html__( 'Print these automatically:', 'receiptkit-for-woocommerce' ) . '</strong> ';
		echo esc_html__( 'install Receipt Bridge on the computer next to your printer (about 5 minutes).', 'receiptkit-for-woocommerce' ) . ' ';
		echo '<a href="' . esc_url( self::printers_tab_url() ) . '">' . esc_html__( 'Set it up', 'receiptkit-for-woocommerce' ) . '</a>';
		echo ' · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Don’t show again', 'receiptkit-for-woocommerce' ) . '</a>';
		echo '</p>';
	}
}
