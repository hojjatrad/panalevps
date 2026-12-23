<?php
/**
 * ارتباط با REST API پنل.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Api {

	/**
	 * یک درخواست به پنل. خروجی آرایه پاسخ یا WP_Error با پیام فارسی قابل نمایش است.
	 *
	 * @param string     $method GET یا POST.
	 * @param string     $path   مسیر بعد از /api/v1، مثل /shop/products.
	 * @param array|null $body   بدنه درخواست.
	 * @return array|WP_Error
	 */
	public static function request( $method, $path, $body = null ) {
		$base = untrailingslashit( (string) get_option( 'panalevps_url', '' ) );
		$key  = trim( (string) get_option( 'panalevps_key', '' ) );
		if ( '' === $base || '' === $key ) {
			return new WP_Error( 'not_configured', 'آدرس پنل و کلید API در تنظیمات ووکامرس وارد نشده است.' );
		}
		$response = wp_remote_request(
			$base . '/api/v1' . $path,
			array(
				'method'  => $method,
				// ساخت سرویس تا چند ثانیه طول می‌کشد؛ پنل حداکثر ۱۰ ثانیه منتظر می‌ماند.
				'timeout' => 'GET' === $method ? 15 : 35,
				'headers' => array(
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $key,
				),
				'body'    => null === $body ? null : wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'offline', 'پنل پاسخ نداد: ' . $response->get_error_message(), array( 'retry' => true ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return $data;
		}
		$message = is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : 'پاسخ نامعتبر از پنل (کد ' . $status . ').';
		// خطای ۴۰۰ تا ۴۲۲ با تکرار درست نمی‌شود، مگر شلوغی، کمبود موجودی یا خطای خود سرور.
		return new WP_Error( is_array( $data ) && ! empty( $data['error'] ) ? (string) $data['error'] : 'error', $message, array( 'retry' => $status >= 500 || in_array( $status, array( 402, 408, 425, 429 ), true ) ) );
	}

	/**
	 * محصول‌های پنل برای فهرست کشویی؛ ۱۰ دقیقه نگه داشته می‌شود.
	 *
	 * @param bool $fresh خواندن دوباره از پنل.
	 * @return array|WP_Error
	 */
	public static function products( $fresh = false ) {
		$known = $fresh ? false : get_transient( 'panalevps_products' );
		if ( is_array( $known ) ) {
			return $known;
		}
		$result = self::request( 'GET', '/shop/products' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$products = array();
		foreach ( (array) ( $result['products'] ?? array() ) as $product ) {
			$products[ (int) $product['id'] ] = $product;
		}
		set_transient( 'panalevps_products', $products, 10 * MINUTE_IN_SECONDS );
		return $products;
	}

	/**
	 * مبلغ فاکتور به تومان؛ برای واحد پول ناشناخته null برمی‌گردد و پنل قیمت خودش را ثبت می‌کند.
	 *
	 * @param float  $amount   مبلغ.
	 * @param string $currency کد واحد پول ووکامرس.
	 */
	public static function toman( $amount, $currency ) {
		$rates = array( 'IRT' => 1, 'IRR' => 0.1, 'IRHT' => 1000, 'IRHR' => 100 );
		return isset( $rates[ $currency ] ) ? (int) round( (float) $amount * $rates[ $currency ] ) : null;
	}

	/**
	 * حجم به شکل خوانا.
	 *
	 * @param int|null $bytes بایت.
	 */
	public static function size( $bytes ) {
		$bytes = (float) $bytes;
		$units = array( 'بایت', 'کیلوبایت', 'مگابایت', 'گیگابایت', 'ترابایت' );
		$i     = 0;
		while ( $bytes >= 1024 && $i < 4 ) {
			$bytes /= 1024;
			++$i;
		}
		return self::digits( str_replace( '.', '٫', (string) round( $bytes, $bytes >= 100 || 0 === $i ? 0 : 1 ) ) ) . ' ' . $units[ $i ];
	}

	/**
	 * رقم فارسی.
	 *
	 * @param string|int $text متن.
	 */
	public static function digits( $text ) {
		return strtr( (string) $text, array_combine( range( 0, 9 ), array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ) ) );
	}
}
