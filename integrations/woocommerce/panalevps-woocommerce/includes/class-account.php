<?php
/**
 * بخش «سرویس‌های VPN» در حساب کاربری.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Account {

	const ENDPOINT = 'vpn-services';

	/** @var array|null پاسخ پنل برای همین درخواست */
	private static $services = null;

	public static function init() {
		add_action(
			'init',
			static function () {
				add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
			}
		);
		add_filter(
			'woocommerce_get_query_vars',
			static function ( $vars ) {
				$vars[ self::ENDPOINT ] = self::ENDPOINT;
				return $vars;
			}
		);
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', static fn() => 'سرویس‌های VPN' );
		add_filter(
			'woocommerce_account_menu_items',
			static function ( $items ) {
				$at = array_search( 'orders', array_keys( $items ), true );
				$at = false === $at ? 1 : $at + 1;
				return array_slice( $items, 0, $at, true ) + array( self::ENDPOINT => 'سرویس‌های VPN' ) + array_slice( $items, $at, null, true );
			}
		);
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'page' ) );
	}

	/**
	 * سرویس‌های مشتری واردشده.
	 *
	 * @return array
	 */
	public static function services() {
		if ( null === self::$services ) {
			$user           = get_current_user_id();
			$answer         = $user > 0 ? Panalevps_Api::request( 'GET', '/shop/services?customer=' . rawurlencode( Panalevps_Orders::customer_id( $user ) ) ) : array();
			self::$services = is_wp_error( $answer ) ? array( 'error' => $answer->get_error_message() ) : (array) ( $answer['services'] ?? array() );
		}
		return isset( self::$services['error'] ) ? array() : self::$services;
	}

	/** محصول ووکامرسی که همان محصول پنل را می‌فروشد؛ تمدید با آن انجام می‌شود. */
	private static function renew_url( $remote ) {
		if ( $remote < 1 ) {
			return '';
		}
		$ids = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery -- فقط در صفحه حساب کاربری و برای چند محصول.
				'meta_query'     => array(
					array(
						'key'   => Panalevps_Product::META,
						'value' => $remote,
					),
				),
			)
		);
		$product = $ids ? wc_get_product( $ids[0] ) : null;
		return $product && $product->is_purchasable() ? add_query_arg( array( 'add-to-cart' => $product->get_id() ), wc_get_cart_url() ) : '';
	}

	public static function page() {
		$services = self::services();
		if ( isset( self::$services['error'] ) ) {
			wc_print_notice( 'اطلاعات سرویس‌ها همین حالا خوانده نشد. چند دقیقه دیگر دوباره ببینید.', 'error' );
			return;
		}
		if ( ! $services ) {
			wc_print_notice( 'هنوز سرویسی ندارید.', 'notice' );
			return;
		}
		echo '<table class="shop_table shop_table_responsive my_account_orders"><thead><tr><th>سرویس</th><th>وضعیت</th><th>مصرف</th><th>زمان مانده</th><th></th></tr></thead><tbody>';
		foreach ( $services as $service ) {
			$usage = $service['usage'];
			$used  = $usage['total'] > 0 ? Panalevps_Api::size( $usage['used'] ) . ' از ' . Panalevps_Api::size( $usage['total'] ) : Panalevps_Api::size( $usage['used'] ) . ' (نامحدود)';
			$days  = null === $service['time']['days_left'] ? ( 'on_hold' === $service['status'] ? 'شروع با اولین اتصال' : 'نامحدود' ) : Panalevps_Api::digits( max( 0, (int) $service['time']['days_left'] ) ) . ' روز';
			$renew = $service['is_test'] ? '' : self::renew_url( (int) ( $service['product']['id'] ?? 0 ) );
			echo '<tr><td data-title="سرویس"><strong>' . esc_html( $service['name'] ) . '</strong>' . ( ! empty( $service['location']['name'] ) ? '<br><small>' . esc_html( $service['location']['name'] ) . '</small>' : '' ) . '</td>';
			echo '<td data-title="وضعیت">' . esc_html( $service['status_label'] ) . '</td><td data-title="مصرف">' . esc_html( $used ) . '</td><td data-title="زمان مانده">' . esc_html( $days ) . '</td><td>';
			if ( in_array( $service['status'], array( 'active', 'on_hold' ), true ) ) {
				$detail = Panalevps_Api::request( 'GET', '/shop/services/' . (int) $service['id'] );
				if ( ! is_wp_error( $detail ) && ! empty( $detail['service']['subscription_url'] ) ) {
					echo '<a class="woocommerce-button button" target="_blank" rel="noopener" href="' . esc_url( $detail['service']['subscription_url'] ) . '">اتصال</a> ';
				}
			}
			if ( '' !== $renew ) {
				echo '<a class="woocommerce-button button" href="' . esc_url( add_query_arg( 'vpn_service', (int) $service['id'], $renew ) ) . '">تمدید</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
