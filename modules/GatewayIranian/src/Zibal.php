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

/** زیبال. */
final class Zibal extends Gateway
{
    public static function key(): string
    {
        return 'zibal';
    }

    public static function label(): string
    {
        return 'زیبال';
    }

    public static function emoji(): string
    {
        return '🔵';
    }

    public static function fields(): array
    {
        return [Field::text('merchant', 'مرچنت')->required()->ltr()->help('برای تست مقدار zibal را وارد کنید.'), Field::toggle('direct', 'ورود مستقیم به صفحه بانک')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://gateway.zibal.ir/v1/request', ['merchant' => $this->config('merchant'), 'amount' => $payment->payable_rial, 'callbackUrl' => $payment->callbackUrl(), 'description' => $this->description($payment), 'orderId' => (string) $payment->id, 'mobile' => $this->mobile($payment)]);
        if ((int) ($result['result'] ?? 0) !== 100) {
            throw new GatewayException(match ((int) ($result['result'] ?? 0)) {
                102 => 'مرچنت زیبال پیدا نشد.', 103 => 'مرچنت زیبال فعال نیست.', 105 => 'مبلغ کمتر از حداقل زیبال است.', 106 => 'آدرس بازگشت در زیبال پذیرفته نشد.', 113 => 'مبلغ از سقف تراکنش زیبال بیشتر است.', default => 'زیبال درخواست را نپذیرفت.',
            }, 'zibal '.json_encode($result, JSON_UNESCAPED_UNICODE));
        }

        return PaymentStart::redirect('https://gateway.zibal.ir/start/'.$this->remember($payment, $result['trackId'] ?? null).($this->method->setting('direct') ? '/direct' : ''));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->post('https://gateway.zibal.ir/v1/verify', ['merchant' => $this->config('merchant'), 'trackId' => (int) $this->authority($payment)]);
        if ((int) ($result['result'] ?? 0) === 201) {
            // قبلاً تأیید شده؛ جزئیات از استعلام خوانده می‌شود
            $result = $this->post('https://gateway.zibal.ir/v1/inquiry', ['merchant' => $this->config('merchant'), 'trackId' => (int) $this->authority($payment)]);
            if ((int) ($result['status'] ?? 0) !== 1) {
                return PaymentResult::pending();
            }
        }
        if ((int) ($result['result'] ?? 0) !== 100) {
            return PaymentResult::pending('پرداخت هنوز در زیبال تأیید نشده است.');
        }
        $this->assertAmount($payment, $result['amount'] ?? null);

        return PaymentResult::paid((string) ($result['refNumber'] ?? ''), $this->authority($payment), $result['cardNumber'] ?? null);
    }
}
