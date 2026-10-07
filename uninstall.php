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
// Settings of the retired "Sample orders" feature (older versions).
delete_option( 'rkwc_sample_orders' );
delete_option( 'rkwc_store_setup_pending' );
delete_option( 'rkwc_connect_first_rule_seeded' );
delete_option( 'rkwc_rules_synced' );
delete_transient( 'rkwc_rules_sync_wait' );
wp_clear_scheduled_hook( 'rkwc_sync_rules' );
delete_metadata( 'user', 0, 'rkwc_printer_notice_dismissed', '', true );
delete_metadata( 'user', 0, 'rkwc_handraise_dismissed', '', true );
// Its per-user connect opt-in transients (RKWC_Sample_Orders::CONNECT_OPTIN,
// 'rkwc_connect_samples_' . user id); short-lived, but expired ones can linger.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_rkwc_connect_samples_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_rkwc_connect_samples_' ) . '%'
	)
);
