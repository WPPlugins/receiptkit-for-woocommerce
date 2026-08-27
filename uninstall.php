<?php
/**
 * Uninstall cleanup for ReceiptKit for WooCommerce.
 *
 * Removes plugin options. Order meta (_rkwc_printed) is intentionally left in
 * place — it is harmless and preserves the print history on existing orders.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'rkwc_options' );
