<?php
/**
 * وصل کردن محصول ووکامرس (یا هر متغیر آن) به محصول پنل.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Product {

	const META = '_panalevps_product';

	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation' ), 10, 2 );
		// اشتراک VPN ارسال پستی ندارد.
		add_filter( 'woocommerce_is_virtual', array( __CLASS__, 'is_virtual' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'cart_data' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'cart_note' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_renewal' ), 10, 2 );
	}

	/**
	 * شناسه محصول پنل برای یک محصول یا متغیر؛ صفر یعنی محصول عادی.
	 *
	 * @param WC_Product|false|null $product محصول.
	 */
	public static function remote_id( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return 0;
		}
		$id = (int) $product->get_meta( self::META );
		if ( 0 === $id && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$id     = $parent ? (int) $parent->get_meta( self::META ) : 0;
		}
		return $id;
	}

	private static function options( $empty ) {
		$options  = array( '' => $empty );
		$products = Panalevps_Api::products();
		if ( is_wp_error( $products ) ) {
			return array( $options, $products->get_error_message() );
		}
		foreach ( $products as $id => $product ) {
			if ( 'custom' === $product['type'] ) {
				continue; // پلن دلخواه به حجم و روز نیاز دارد که در ووکامرس پرسیده نمی‌شود.
			}
			$options[ $id ] = $product['name'] . ' — ' . Panalevps_Api::digits( number_format( (float) $product['price'] ) ) . ' تومان';
		}
		return array( $options, '' );
	}

	public static function field() {
		global $product_object;
		list( $options, $error ) = self::options( 'این محصول اشتراک VPN نیست' );
		$value                   = $product_object ? (string) $product_object->get_meta( self::META ) : '';
		if ( '' !== $value && ! isset( $options[ $value ] ) ) {
			$options[ $value ] = 'محصول شماره ' . $value . ' (در پنل پیدا نشد)';
		}
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => self::META,
				'label'       => 'اشتراک VPN',
				'value'       => $value,
				'options'     => $options,
				'desc_tip'    => '' === $error,
				'description' => '' === $error ? 'بعد از پرداخت، همین محصول در پنل برای مشتری ساخته می‌شود. قیمت را در ووکامرس تعیین می‌کنید.' : $error,
			)
		);
		echo '</div>';
	}

	public static function save( $product ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ووکامرس پیش از این قلاب nonce را بررسی کرده است.
		$id = isset( $_POST[ self::META ] ) && is_scalar( $_POST[ self::META ] ) ? absint( $_POST[ self::META ] ) : 0;
		$id > 0 ? $product->update_meta_data( self::META, $id ) : $product->delete_meta_data( self::META );
	}

	public static function variation_field( $loop, $data, $variation ) {
		list( $options ) = self::options( 'مثل محصول اصلی' );
		$value           = (string) get_post_meta( $variation->ID, self::META, true );
		if ( '' !== $value && ! isset( $options[ $value ] ) ) {
			$options[ $value ] = 'محصول شماره ' . $value . ' (در پنل پیدا نشد)';
		}
		woocommerce_wp_select(
			array(
				'id'            => self::META . '_' . $loop,
				'name'          => self::META . '_variation[' . $loop . ']',
				'label'         => 'اشتراک VPN',
				'value'         => $value,
				'options'       => $options,
				'wrapper_class' => 'form-row form-row-full',
			)
		);
	}

	public static function save_variation( $variation_id, $loop ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ووکامرس پیش از این قلاب nonce را بررسی کرده است.
		$id        = isset( $_POST[ self::META . '_variation' ][ $loop ] ) ? absint( $_POST[ self::META . '_variation' ][ $loop ] ) : 0;
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) {
			return;
		}
		$id > 0 ? $variation->update_meta_data( self::META, $id ) : $variation->delete_meta_data( self::META );
		$variation->save();
	}

	public static function is_virtual( $virtual, $product ) {
		return $virtual || self::remote_id( $product ) > 0;
	}

	/** لینک «تمدید» شماره سرویس را همراه محصول به سبد خرید می‌برد. */
	private static function renewal() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- افزودن به سبد خرید کار حساسی نیست و مالکیت سرویس پایین بررسی می‌شود.
		return isset( $_GET['vpn_service'] ) ? absint( $_GET['vpn_service'] ) : 0;
	}

	public static function validate_renewal( $ok, $product_id ) {
		$service = self::renewal();
		if ( ! $ok || 0 === $service ) {
			return $ok;
		}
		// فقط سرویس خود همین مشتری تمدید می‌شود.
		if ( 0 === self::remote_id( wc_get_product( $product_id ) ) || ! in_array( $service, array_map( 'intval', wp_list_pluck( Panalevps_Account::services(), 'id' ) ), true ) ) {
			wc_add_notice( 'این سرویس در حساب شما پیدا نشد.', 'error' );
			return false;
		}
		return $ok;
	}

	public static function cart_data( $data, $product_id ) {
		$service = self::renewal();
		if ( $service > 0 && self::remote_id( wc_get_product( $product_id ) ) > 0 ) {
			$data['panalevps_service'] = $service;
			$data['panalevps_name']    = (string) ( wp_list_pluck( Panalevps_Account::services(), 'name', 'id' )[ $service ] ?? '' );
		}
		return $data;
	}

	public static function cart_note( $rows, $item ) {
		if ( ! empty( $item['panalevps_service'] ) ) {
			$rows[] = array(
				'key'   => 'تمدید سرویس',
				'value' => '' !== (string) $item['panalevps_name'] ? $item['panalevps_name'] : '#' . $item['panalevps_service'],
			);
		}
		return $rows;
	}
}
