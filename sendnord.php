<?php
/**
 * Plugin Name:       Sendnord – Email Marketing, Signup Forms and Automations
 * Plugin URI:        https://sendnord.com/integrations/wordpress
 * Description:       Sendnord signup forms, opt-in checkboxes, form plugin connections and WooCommerce sync: orders, abandoned checkouts, products and unique coupon codes.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Sendnord
 * Author URI:        https://sendnord.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sendnord
 * Domain Path:       /languages
 * WC requires at least: 7.1
 * WC tested up to:   11.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SENDNORD_VERSION', '1.1.0' );
define( 'SENDNORD_FILE', __FILE__ );
define( 'SENDNORD_DIR', plugin_dir_path( __FILE__ ) );
define( 'SENDNORD_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'SENDNORD_API_BASE' ) ) {
	define( 'SENDNORD_API_BASE', 'https://api.sendnord.com' );
}
if ( ! defined( 'SENDNORD_APP_BASE' ) ) {
	define( 'SENDNORD_APP_BASE', 'https://app.sendnord.com' );
}
if ( ! defined( 'SENDNORD_OAUTH_CLIENT_ID' ) ) {
	// The public (PKCE) client registered with scripts/oauth_clients.py create wordpress.
	define( 'SENDNORD_OAUTH_CLIENT_ID', 'sendnord-wordpress' );
}

require_once SENDNORD_DIR . 'includes/class-sendnord-crypto.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-settings.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-api.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-oauth.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-queue.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-forms.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-optins.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-woo.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-store.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-coupons.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-bridges.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-users.php';
require_once SENDNORD_DIR . 'includes/class-sendnord-admin.php';

// WooCommerce High-Performance Order Storage and the block checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SENDNORD_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SENDNORD_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		Sendnord_Queue::init();
		Sendnord_Forms::init();
		Sendnord_Optins::init();
		Sendnord_Bridges::init();
		Sendnord_Users::init();
		Sendnord_Store::init();
		Sendnord_Admin::init();
		if ( class_exists( 'WooCommerce' ) ) {
			Sendnord_Woo::init();
			Sendnord_Coupons::init();
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( Sendnord_Queue::HOOK );
		wp_clear_scheduled_hook( Sendnord_Woo::IMPORT_HOOK );
		wp_clear_scheduled_hook( Sendnord_Store::DAILY_HOOK );
		wp_clear_scheduled_hook( Sendnord_Store::SYNC_HOOK );
		wp_clear_scheduled_hook( Sendnord_Store::FLUSH_HOOK );
		wp_clear_scheduled_hook( Sendnord_Users::BACKFILL_HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( Sendnord_Coupons::HOOK, Sendnord_Store::SYNC_HOOK, Sendnord_Store::FLUSH_HOOK ) as $hook ) {
				as_unschedule_all_actions( $hook, array(), Sendnord_Queue::GROUP );
			}
		}
	}
);
