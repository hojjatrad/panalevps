<?php

declare(strict_types=1);

namespace Modules\GatewayIranian;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** آیدی‌پی نسخه ۱.۱. */
final class IdPay extends Gateway
{
    public static function key(): string
    {
        return 'idpay';
    }

    public static function label(): string
    {
        return 'آیدی‌پی';
    }

    public static function emoji(): string
    {
        return '🔺';
    }

    public static function warning(): string
    {
        return 'طبق خبرهای منتشرشده این سرویس فعالیتش را متوقف کرده است. پیش از فعال کردن، از کار کردن آن مطمئن شوید.';
    }

    public static function fields(): array
    {
        return [Field::text('api_key', 'کلید API')->required()->ltr(), Field::toggle('sandbox', 'حالت آزمایشی')->help('پول واقعی جابه‌جا نمی‌شود.')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://api.idpay.ir/v1.1/payment', ['order_id' => (string) $payment->id, 'amount' => $payment->payable_rial, 'callback' => $payment->callbackUrl(), 'phone' => $this->mobile($payment), 'desc' => $this->description($payment)], $this->headers());
        if (empty($result['id']) || empty($result['link'])) {
            throw new GatewayException('آیدی‌پی درخواست را نپذیرفت.', 'idpay '.($result['error_code'] ?? '').' '.($result['error_message'] ?? ''));
        }
        $this->remember($payment, $result['id']);

        return PaymentStart::redirect((string) $result['link']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->post('https://api.idpay.ir/v1.1/payment/verify', ['id' => $this->authority($payment), 'order_id' => (string) $payment->id], $this->headers());
        if (! in_array((int) ($result['status'] ?? 0), [100, 101], true)) {
            return PaymentResult::pending('پرداخت هنوز در آیدی‌پی تأیید نشده است.');
        }
        $this->assertAmount($payment, $result['amount'] ?? null);

        return PaymentResult::paid((string) (data_get($result, 'payment.track_id') ?? $result['track_id'] ?? ''), $this->authority($payment), data_get($result, 'payment.card_no'));
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['X-API-KEY' => $this->config('api_key'), 'X-SANDBOX' => $this->sandbox() ? '1' : '0'];
    }
}
