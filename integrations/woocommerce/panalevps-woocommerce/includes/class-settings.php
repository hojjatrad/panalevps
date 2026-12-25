<?php
/**
 * زبانه تنظیمات در ووکامرس.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Settings {

	const TAB = 'panalevps';

	public static function init() {
		add_filter(
			'woocommerce_settings_tabs_array',
			static function ( $tabs ) {
				$tabs[ self::TAB ] = 'فروش VPN';
				return $tabs;
			},
			60
		);
		add_action(
			'woocommerce_settings_tabs_' . self::TAB,
			static function () {
				woocommerce_admin_fields( self::fields() );
				self::status();
			}
		);
		add_action(
			'woocommerce_update_options_' . self::TAB,
			static function () {
				woocommerce_update_options( self::fields() );
				delete_transient( 'panalevps_products' );
			}
		);
		// کلید API در هر بار باز شدن سایت از دیتابیس خوانده نشود.
		add_action(
			'woocommerce_update_option',
			static function ( $option ) {
				if ( 'panalevps_key' === ( $option['id'] ?? '' ) ) {
					wp_cache_delete( 'alloptions', 'options' );
				}
			}
		);
		add_filter(
			'plugin_action_links_' . plugin_basename( PANALEVPS_WC_FILE ),
			static function ( $links ) {
				array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) ) . '">تنظیمات</a>' );
				return $links;
			}
		);
	}

	private static function fields() {
		return array(
			array(
				'title' => 'اتصال به پنل',
				'type'  => 'title',
				'desc'  => 'در پنل فروش، بخش «کلیدهای API» یک کلید با اجازه «فروش از راه API» بسازید و اینجا بگذارید.',
				'id'    => 'panalevps_connection',
			),
			array(
				'title'       => 'آدرس پنل',
				'id'          => 'panalevps_url',
				'type'        => 'url',
				'placeholder' => 'https://shop.example.com',
				'css'         => 'min-width:350px;direction:ltr;text-align:left',
			),
			array(
				'title'             => 'کلید API',
				'id'                => 'panalevps_key',
				'type'              => 'password',
				'css'               => 'min-width:350px;direction:ltr;text-align:left',
				'autoload'          => false,
				'custom_attributes' => array( 'autocomplete' => 'new-password' ),
			),
			array(
				'title'             => 'رمز وب‌هوک',
				'id'                => 'panalevps_secret',
				'type'              => 'password',
				'css'               => 'min-width:350px;direction:ltr;text-align:left',
				'autoload'          => false,
				'custom_attributes' => array( 'autocomplete' => 'new-password' ),
				'desc'              => '<br>اختیاری. در پنل، بخش «وب‌هوک‌های خروجی» این آدرس را با رویدادهای «تحویل سفارش» و «بازگشت وجه» اضافه کنید تا نتیجه فوری برسد:<br><code style="direction:ltr;display:inline-block">' . esc_html( rest_url( 'panalevps/v1/webhook' ) ) . '</code>',
			),
			array(
				'title'   => 'تکمیل خودکار سفارش',
				'id'      => 'panalevps_complete',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => 'اگر همه محصول‌های سفارش اشتراک VPN بودند و ساخته شدند، وضعیت سفارش «تکمیل شده» شود.',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'panalevps_connection',
			),
		);
	}

	/** نتیجه اتصال زیر فرم؛ بعد از ذخیره همان لحظه معلوم می‌شود کلید درست است یا نه. */
	private static function status() {
		if ( '' === (string) get_option( 'panalevps_url', '' ) || '' === (string) get_option( 'panalevps_key', '' ) ) {
			return;
		}
		$products = Panalevps_Api::products( true );
		if ( is_wp_error( $products ) ) {
			echo '<div class="notice notice-error inline"><p><strong>اتصال برقرار نیست:</strong> ' . esc_html( $products->get_error_message() ) . '</p></div>';
			return;
		}
		echo '<div class="notice notice-success inline"><p>اتصال برقرار است و ' . esc_html( Panalevps_Api::digits( count( $products ) ) ) . ' محصول از پنل خوانده شد. حالا در ویرایش هر محصول ووکامرس، زبانه «عمومی»، محصول پنل را انتخاب کنید.</p></div>';
	}
}
