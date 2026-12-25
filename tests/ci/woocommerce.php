<?php
/**
 * تست افزونه ووکامرس روی وردپرس واقعی: خرید، تحویل، حساب کاربری، تمدید و وب‌هوک. اجرا با wp eval-file
 *
 * @package Panalevps
 */

$shop = json_decode( getenv( 'SHOP' ), true );
$site = getenv( 'PANEL_URL' );
$ok   = static function ( $what, $pass, $detail = '' ) {
	if ( ! $pass ) {
		echo "✘ $what: " . ( is_string( $detail ) ? $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
		exit( 1 );
	}
	echo "✔ $what\n";
};
$run  = static function () {
	ActionScheduler::runner()->run( 'CI' );
};

update_option( 'woocommerce_currency', 'IRT' );
update_option( 'woocommerce_price_num_decimals', 0 );
update_option( 'panalevps_url', $site );
update_option( 'panalevps_key', 'pvk_wrong' );
update_option( 'panalevps_secret', 'ci-webhook-secret' );
$bad = Panalevps_Api::products( true );
$ok( 'کلید اشتباه پیام قابل فهم می‌دهد', is_wp_error( $bad ), $bad );
update_option( 'panalevps_key', $shop['key'] );
$products = Panalevps_Api::products( true );
$ok( 'محصول‌های پنل خوانده شد', ! is_wp_error( $products ) && isset( $products[ $shop['product'] ] ), $products );

// ---------- محصول و خرید
$product = new WC_Product_Simple();
$product->set_name( 'اشتراک یک‌ماهه' );
$product->set_regular_price( '130000' );
$product->update_meta_data( Panalevps_Product::META, $shop['product'] );
$product->save();
$ok( 'محصول VPN ارسال پستی ندارد', wc_get_product( $product->get_id() )->is_virtual() );
$user = wc_create_new_customer( 'mina@example.com', 'mina', 'Pass-12345-mina' );
$buy  = static function ( $service = 0 ) use ( $product, $user, $run ) {
	wp_set_current_user( $user );
	wc_load_cart();
	WC()->cart->empty_cart();
	wc_clear_notices();
	$_GET['vpn_service'] = $service;
	$added               = apply_filters( 'woocommerce_add_to_cart_validation', true, $product->get_id(), 1 ) && WC()->cart->add_to_cart( $product->get_id() );
	unset( $_GET['vpn_service'] );
	if ( ! $added ) {
		return null;
	}
	WC()->cart->calculate_totals();
	$id = WC()->checkout()->create_order( array( 'billing_first_name' => 'مینا', 'billing_last_name' => 'احمدی', 'billing_phone' => '09121234567', 'billing_email' => 'mina@example.com', 'payment_method' => 'cod' ) );
	$order = wc_get_order( $id );
	$order->payment_complete( 'T-1' );
	$run();
	return wc_get_order( $id );
};
$order = $buy();
$item  = current( $order->get_items() );
$data  = $item->get_meta( Panalevps_Orders::RESULT );
$ok( 'سرویس بعد از پرداخت ساخته شد', is_array( $data ) && 'completed' === $data['status'] && 1 === count( $data['services'] ), array( $data, array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) ) );
$ok( 'سفارش خودکار تکمیل شد', 'completed' === $order->get_status(), $order->get_status() );
$service = $data['services'][0];
$sub     = wp_remote_get( $service['link'], array( 'user-agent' => 'v2rayNG/1.8' ) );
$ok( 'لینک اشتراک کانفیگ می‌دهد', 200 === wp_remote_retrieve_response_code( $sub ) && strlen( wp_remote_retrieve_body( $sub ) ) > 40, wp_remote_retrieve_body( $sub ) );

// تکرار همان کار نباید سرویس دوم بسازد
$item->delete_meta_data( Panalevps_Orders::RESULT );
$item->save();
Panalevps_Orders::deliver( $order->get_id(), 0 );
$again = wc_get_order( $order->get_id() )->get_item( $item->get_id() )->get_meta( Panalevps_Orders::RESULT );
$ok( 'درخواست تکراری سرویس دوم نمی‌سازد', $again['services'][0]['id'] === $service['id'], $again );

ob_start();
do_action( 'woocommerce_order_item_meta_end', $item->get_id(), wc_get_order( $order->get_id() )->get_item( $item->get_id() ), $order, false );
$html = ob_get_clean();
$ok( 'لینک و رمز در صفحه سفارش هست', str_contains( $html, esc_html( $service['link'] ) ) && str_contains( $html, esc_html( $service['password'] ) ), $html );

ob_start();
Panalevps_Account::page();
$page = ob_get_clean();
$ok( 'سرویس در حساب کاربری دیده می‌شود', str_contains( $page, '۳۰ گیگابایت' ) && str_contains( $page, 'vpn_service=' . $service['id'] ) && str_contains( $page, 'اتصال' ), $page );

// ---------- تمدید
$before  = Panalevps_Api::request( 'GET', '/shop/services/' . $service['id'] )['service']['time']['expires_at'];
$renewal = $buy( $service['id'] );
$result  = $renewal ? current( $renewal->get_items() )->get_meta( Panalevps_Orders::RESULT ) : null;
$ok( 'همان سرویس تمدید شد', is_array( $result ) && 'completed' === $result['status'] && $result['services'][0]['id'] === $service['id'], $result );
$after = Panalevps_Api::request( 'GET', '/shop/services/' . $service['id'] )['service']['time']['expires_at'];
$ok( 'زمان سرویس تازه شد', $after >= $before, array( $before, $after ) );
$ok( 'سرویس دیگران قابل تمدید نیست', null === $buy( 999999 ) );

// ---------- وب‌هوک
$send = static function ( $signature ) use ( $item, $order ) {
	$body    = wp_json_encode( array( 'event' => 'order.completed', 'data' => array( 'order' => array( 'ref' => 'wc-' . $order->get_id() . '-' . $item->get_id() ) ) ) );
	$time    = (string) time();
	$request = new WP_REST_Request( 'POST', '/panalevps/v1/webhook' );
	$request->set_body( $body );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'x-webhook-timestamp', $time );
	$request->set_header( 'x-webhook-signature', $signature ? hash_hmac( 'sha256', $time . '.' . $body, 'ci-webhook-secret' ) : str_repeat( '0', 64 ) );
	return rest_do_request( $request )->get_status();
};
$ok( 'وب‌هوک بدون امضای درست رد می‌شود', 403 === $send( false ) );
$ok( 'وب‌هوک امضاشده پذیرفته می‌شود', 200 === $send( true ) );
echo "✔ ووکامرس کامل کار می‌کند\n";
