<?php
/**
 * Remove everything the plugin stored (credentials are already encrypted).
 *
 * @package Sendnord
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'sendnord_settings' );
delete_option( 'sendnord_credentials' );
delete_option( 'sendnord_recent_errors' );
delete_option( 'sendnord_bridges' );
delete_option( 'sendnord_elementor_forms' );
delete_option( 'sendnord_catalog_dirty' );
delete_transient( 'sendnord_forms' );
foreach ( array( 'sendnord_deliver', 'sendnord_import_orders', 'sendnord_daily', 'sendnord_catalog_sync', 'sendnord_catalog_flush', 'sendnord_users_backfill' ) as $sendnord_hook ) {
	wp_clear_scheduled_hook( $sendnord_hook );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'sendnord_deliver', 'sendnord_coupons', 'sendnord_catalog_sync', 'sendnord_catalog_flush' ) as $sendnord_hook ) {
		as_unschedule_all_actions( $sendnord_hook, array(), 'sendnord' );
	}
}
// Coupon codes already made stay in WooCommerce: customers may hold them.
