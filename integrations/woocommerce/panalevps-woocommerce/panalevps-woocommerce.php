<?php
/**
 * Plugin Name:       فروش اشتراک VPN با پنل
 * Description:       محصول‌های پنل فروش VPN را در ووکامرس بفروشید. سرویس بعد از پرداخت خودکار ساخته می‌شود و مشتری لینک، مصرف و تمدید را در حساب کاربری خود می‌بیند.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * Text Domain:       panalevps-woocommerce
 * License:           GPL-2.0-or-later
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

define( 'PANALEVPS_WC_FILE', __FILE__ );
define( 'PANALEVPS_WC_VERSION', '1.0.0' );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PANALEVPS_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>افزونه «فروش اشتراک VPN» به ووکامرس نیاز دارد. اول ووکامرس را فعال کنید.</p></div>';
				}
			);
			return;
		}
		foreach ( array( 'api', 'settings', 'product', 'orders', 'account', 'webhook' ) as $part ) {
			require_once __DIR__ . '/includes/class-' . $part . '.php';
		}
		Panalevps_Settings::init();
		Panalevps_Product::init();
		Panalevps_Orders::init();
		Panalevps_Account::init();
		Panalevps_Webhook::init();
	}
);

// آدرس «سرویس‌های VPN» در حساب کاربری بدون تازه کردن پیوندهای یکتا ۴۰۴ می‌دهد.
register_activation_hook(
	__FILE__,
	static function () {
		add_rewrite_endpoint( 'vpn-services', EP_ROOT | EP_PAGES );
		flush_rewrite_rules();
	}
);
register_deactivation_hook( __FILE__, 'flush_rewrite_rules' );
