<?php
/**
 * ساخت سرویس بعد از پرداخت سفارش و نمایش آن به مشتری.
 *
 * @package Panalevps
 */

defined( 'ABSPATH' ) || exit;

final class Panalevps_Orders {

	const RESULT  = '_panalevps_result';
	const SERVICE = '_panalevps_service';
	const RETRY   = 'panalevps_deliver';
	/** فاصله تلاش‌های بعدی، ثانیه */
	const DELAYS = array( 30, 60, 180, 600, 1800, 3600, 10800, 21600 );

	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'remember_service' ), 10, 3 );
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing', 'woocommerce_order_status_completed' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'paid' ), 20 );
		}
		add_action( self::RETRY, array( __CLASS__, 'deliver' ), 10, 2 );
		add_action( 'woocommerce_order_item_meta_end', array( __CLASS__, 'show' ), 10, 4 );
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'show_admin' ), 10, 2 );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'action' ), 10, 2 );
		add_action( 'woocommerce_order_action_panalevps_deliver', array( __CLASS__, 'retry_now' ) );
	}

	public static function remember_service( $item, $key, $values ) {
		if ( ! empty( $values['panalevps_service'] ) ) {
			$item->add_meta_data( self::SERVICE, absint( $values['panalevps_service'] ), true );
		}
	}

	/** @return array<int, WC_Order_Item_Product> آیتم‌هایی که اشتراک VPN هستند */
	private static function items( $order ) {
		return array_filter(
			$order->get_items(),
			static function ( $item ) {
				return $item instanceof WC_Order_Item_Product && Panalevps_Product::remote_id( $item->get_product() ) > 0;
			}
		);
	}

	/**
	 * پرداخت تأیید شد. ساخت سرویس در پس‌زمینه انجام می‌شود تا صفحه تشکر منتظر پنل نماند؛
	 * شماره یکتای هر آیتم جلوی ساخت سرویس تکراری را می‌گیرد.
	 */
	public static function paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::items( $order ) || self::finished( $order ) || as_has_scheduled_action( self::RETRY, null, 'panalevps-' . $order->get_id() ) ) {
			return;
		}
		as_enqueue_async_action( self::RETRY, array( $order->get_id(), 0 ), 'panalevps-' . $order->get_id() );
	}

	private static function finished( $order ) {
		foreach ( self::items( $order ) as $item ) {
			$result = $item->get_meta( self::RESULT );
			if ( ! is_array( $result ) || 'completed' !== ( $result['status'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	public static function deliver( $order_id, $try = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() ) {
			return; // در این فاصله لغو یا پس داده شده است.
		}
		$waiting = false;
		foreach ( self::items( $order ) as $item ) {
			$result = $item->get_meta( self::RESULT );
			if ( is_array( $result ) && 'completed' === ( $result['status'] ?? '' ) ) {
				continue;
			}
			$answer = Panalevps_Api::request( 'POST', '/shop/orders', self::body( $order, $item ) );
			if ( is_wp_error( $answer ) ) {
				$retry   = ! empty( $answer->get_error_data()['retry'] );
				$waiting = $waiting || $retry;
				$item->update_meta_data( self::RESULT, array( 'status' => $retry ? 'waiting' : 'error', 'message' => $answer->get_error_message() ) );
				$item->save();
				if ( 0 === (int) $try || ! $retry ) {
					$order->add_order_note( 'اشتراک VPN «' . $item->get_name() . '» ساخته نشد: ' . $answer->get_error_message() . ( $retry ? ' خودکار دوباره تلاش می‌شود.' : ' بعد از رفع مشکل، از «عملیات سفارش» گزینه «ساخت دوباره اشتراک VPN» را بزنید.' ) );
				}
				continue;
			}
			self::store( $order, $item, (array) $answer['order'] );
			$waiting = $waiting || 'completed' !== ( $answer['order']['status'] ?? '' );
		}
		if ( $waiting && isset( self::DELAYS[ (int) $try ] ) ) {
			as_schedule_single_action( time() + self::DELAYS[ (int) $try ], self::RETRY, array( $order->get_id(), (int) $try + 1 ), 'panalevps-' . $order->get_id() );
		} elseif ( $waiting ) {
			$order->add_order_note( 'پنل بعد از چند ساعت هم اشتراک VPN را نساخت. پنل را بررسی و بعد «ساخت دوباره اشتراک VPN» را بزنید.' );
		}
		self::complete( $order );
	}

	private static function body( $order, $item ) {
		$service  = absint( $item->get_meta( self::SERVICE ) );
		$customer = $order->get_customer_id();
		$body     = array(
			'ref'        => 'wc-' . $order->get_id() . '-' . $item->get_id(),
			'type'       => $service > 0 ? 'renew' : 'new',
			'product_id' => Panalevps_Product::remote_id( $item->get_product() ),
			'customer'   => array(
				'id'    => self::customer_id( $customer, $order->get_id() ),
				'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ?: 'مشتری سایت',
				'phone' => $order->get_billing_phone(),
			),
		);
		if ( $service > 0 ) {
			$body['service_id'] = $service;
		} else {
			$body['quantity'] = max( 1, (int) $item->get_quantity() );
		}
		$amount = Panalevps_Api::toman( (float) $item->get_total() + (float) $item->get_total_tax(), $order->get_currency() );
		if ( null !== $amount ) {
			$body['amount'] = $amount;
		}
		return $body;
	}

	/** مهمان حساب ندارد؛ هر سفارشش مشتری جدا حساب می‌شود. */
	public static function customer_id( $user_id, $order_id = 0 ) {
		return $user_id > 0 ? 'wp-' . $user_id : 'wc-guest-' . $order_id;
	}

	/** نتیجه پنل را روی آیتم سفارش می‌نویسد؛ هم پاسخ مستقیم و هم وب‌هوک از همین‌جا می‌گذرند. */
	public static function store( $order, $item, array $remote ) {
		$before = $item->get_meta( self::RESULT );
		$before = is_array( $before ) ? ( $before['status'] ?? '' ) : '';
		$status = (string) ( $remote['status'] ?? '' );
		$item->update_meta_data(
			self::RESULT,
			array(
				'status'   => $status,
				'message'  => (string) ( $remote['note'] ?? '' ),
				'services' => array_map(
					static function ( $service ) {
						return array(
							'id'       => (int) $service['id'],
							'name'     => (string) $service['name'],
							'link'     => (string) ( $service['subscription_url'] ?? '' ),
							'username' => (string) ( $service['account']['username'] ?? '' ),
							'password' => (string) ( $service['account']['password'] ?? '' ),
						);
					},
					(array) ( $remote['services'] ?? array() )
				),
			)
		);
		$item->save();
		if ( 'completed' === $status && 'completed' !== $before ) {
			$order->add_order_note( 'اشتراک VPN «' . $item->get_name() . '» ساخته شد.' );
			do_action( 'panalevps_delivered', $order, $item );
		} elseif ( 'refunded' === $status && 'refunded' !== $before ) {
			$order->add_order_note( 'پنل نتوانست اشتراک VPN «' . $item->get_name() . '» را بسازد و مبلغ در پنل برگشت خورد. سرورها را بررسی کنید.' );
		}
	}

	public static function complete( $order ) {
		if ( 'yes' !== get_option( 'panalevps_complete', 'yes' ) || ! $order->has_status( 'processing' ) || ! self::finished( $order ) ) {
			return;
		}
		if ( count( self::items( $order ) ) === count( $order->get_items() ) ) {
			$order->update_status( 'completed', 'همه اشتراک‌های VPN تحویل شد.' );
		}
	}

	/** جزئیات اتصال در صفحه تشکر، حساب کاربری و ایمیل سفارش. */
	public static function show( $item_id, $item, $order, $plain = false ) {
		$result = $item instanceof WC_Order_Item_Product ? $item->get_meta( self::RESULT ) : null;
		if ( ! is_array( $result ) ) {
			if ( $item instanceof WC_Order_Item_Product && $order->is_paid() && Panalevps_Product::remote_id( $item->get_product() ) > 0 ) {
				$text = 'اشتراک شما در حال ساخته شدن است؛ چند ثانیه دیگر صفحه را تازه کنید.';
				echo $plain ? "\n" . esc_html( $text ) . "\n" : '<p class="panalevps-wait">' . esc_html( $text ) . '</p>';
			}
			return;
		}
		if ( 'completed' !== $result['status'] ) {
			$text = 'error' === $result['status'] || 'refunded' === $result['status'] ? 'ساخت اشتراک به مشکل خورد؛ پشتیبانی پیگیری می‌کند.' : 'اشتراک شما در حال ساخته شدن است؛ چند دقیقه دیگر دوباره ببینید.';
			echo $plain ? "\n" . esc_html( $text ) . "\n" : '<p class="panalevps-wait">' . esc_html( $text ) . '</p>';
			return;
		}
		foreach ( (array) $result['services'] as $service ) {
			if ( $plain ) {
				echo "\n" . esc_html( $service['name'] ) . "\n" . esc_url_raw( $service['link'] ) . "\n" . ( '' !== $service['username'] ? 'نام کاربری: ' . esc_html( $service['username'] ) . "\nرمز: " . esc_html( $service['password'] ) . "\n" : '' );
				continue;
			}
			echo '<div class="panalevps-service" style="margin:10px 0;padding:14px 16px;border:1px solid #e2e4ee;border-radius:12px;line-height:2">';
			echo '<strong>' . esc_html( $service['name'] ) . '</strong>';
			if ( '' !== $service['link'] ) {
				echo '<br><a href="' . esc_url( $service['link'] ) . '" target="_blank" rel="noopener">اتصال و کیوآر</a><br><code style="direction:ltr;display:inline-block;max-width:100%;word-break:break-all">' . esc_html( $service['link'] ) . '</code>';
			}
			if ( '' !== $service['username'] ) {
				echo '<br>نام کاربری نرم‌افزار: <code>' . esc_html( $service['username'] ) . '</code>' . ( '' !== $service['password'] ? ' &nbsp; رمز: <code>' . esc_html( $service['password'] ) . '</code>' : '' );
			}
			echo '</div>';
		}
	}

	public static function show_admin( $item_id, $item ) {
		$result = $item instanceof WC_Order_Item_Product ? $item->get_meta( self::RESULT ) : null;
		if ( ! is_array( $result ) ) {
			return;
		}
		$labels = array( 'completed' => 'ساخته شد', 'waiting' => 'در انتظار پنل', 'error' => 'خطا', 'refunded' => 'ساخته نشد', 'processing' => 'در حال ساخت', 'paid' => 'در حال ساخت' );
		$ids    = implode( '، ', array_map( static fn( $s ) => '#' . (int) $s['id'], (array) ( $result['services'] ?? array() ) ) );
		echo '<p><strong>اشتراک VPN:</strong> ' . esc_html( ( $labels[ $result['status'] ] ?? $result['status'] ) . ( $ids ? ' (سرویس ' . $ids . ')' : '' ) . ( ! empty( $result['message'] ) ? ' — ' . $result['message'] : '' ) ) . '</p>';
	}

	public static function action( $actions, $order = null ) {
		$order = $order instanceof WC_Order ? $order : ( $GLOBALS['theorder'] ?? null );
		if ( $order instanceof WC_Order && $order->is_paid() && self::items( $order ) && ! self::finished( $order ) ) {
			$actions['panalevps_deliver'] = 'ساخت دوباره اشتراک VPN';
		}
		return $actions;
	}

	public static function retry_now( $order ) {
		as_unschedule_all_actions( self::RETRY, null, 'panalevps-' . $order->get_id() );
		self::deliver( $order->get_id(), 0 );
	}
}
