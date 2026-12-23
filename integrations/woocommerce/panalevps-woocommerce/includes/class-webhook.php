<?php
/**
 * دریافت نتیجه سفارش از پنل؛ وقتی سرویس دیرتر از پاسخ اول آماده می‌شود، مشتری منتظر تلاش بعدی نمی‌ماند.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Webhook {

	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'panalevps/v1',
					'/webhook',
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'receive' ),
						'permission_callback' => array( __CLASS__, 'verify' ),
					)
				);
			}
		);
	}

	/** امضا روی «زمان.بدنه» است و درخواست قدیمی پذیرفته نمی‌شود تا دوباره فرستادن آن اثری نداشته باشد. */
	public static function verify( WP_REST_Request $request ) {
		$secret = trim( (string) get_option( 'panalevps_secret', '' ) );
		$time   = (string) $request->get_header( 'x-webhook-timestamp' );
		$given  = (string) $request->get_header( 'x-webhook-signature' );
		if ( '' === $secret || '' === $given || abs( time() - (int) $time ) > 600 ) {
			return new WP_Error( 'forbidden', 'امضا معتبر نیست.', array( 'status' => 403 ) );
		}
		return hash_equals( hash_hmac( 'sha256', $time . '.' . $request->get_body(), $secret ), $given ) ? true : new WP_Error( 'forbidden', 'امضا معتبر نیست.', array( 'status' => 403 ) );
	}

	public static function receive( WP_REST_Request $request ) {
		$data = $request->get_json_params();
		$ref  = (string) ( $data['data']['order']['ref'] ?? '' );
		// محتوای وب‌هوک لینک و رمز ندارد؛ جزئیات با کلید API از خود پنل خوانده می‌شود.
		if ( 1 === preg_match( '/^wc-(\d+)-(\d+)$/', $ref, $m ) && in_array( $data['event'] ?? '', array( 'order.completed', 'order.refunded', 'order.failed' ), true ) ) {
			$order = wc_get_order( (int) $m[1] );
			$item  = $order ? $order->get_item( (int) $m[2] ) : false;
			if ( $order && $item instanceof WC_Order_Item_Product ) {
				$answer = Panalevps_Api::request( 'GET', '/shop/orders/' . $ref );
				if ( ! is_wp_error( $answer ) ) {
					Panalevps_Orders::store( $order, $item, (array) $answer['order'] );
					Panalevps_Orders::complete( wc_get_order( $order->get_id() ) );
				}
			}
		}
		return new WP_REST_Response( array( 'ok' => true ) );
	}
}
