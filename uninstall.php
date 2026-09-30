<?php
/**
 * Uninstall cleanup for ReceiptKit for WooCommerce.
 *
 * Removes plugin options. Order meta (_rkwc_printed, _rkwc_print_log) is
 * intentionally left in place — it is harmless and preserves the print history
 * on existing orders.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'rkwc_options' );
delete_option( 'rkwc_template_cache' );
delete_option( 'rkwc_last_browser_template' );
delete_option( 'rkwc_nudge_dismissed_until' );
delete_option( 'rkwc_manual_print_defaults' );
// Local settings only; sample orders already sent stay on ReceiptKit until
// deleted there (or from the settings page before uninstalling).
delete_option( 'rkwc_sample_orders' );
