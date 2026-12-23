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

/** زرین‌پال نسخه ۴. */
final class Zarinpal extends Gateway
{
    public static function key(): string
    {
        return 'zarinpal';
    }

    public static function label(): string
    {
        return 'زرین‌پال';
    }

    public static function emoji(): string
    {
        return '🟡';
    }

    public static function fields(): array
    {
        return [Field::text('merchant_id', 'مرچنت کد')->required()->ltr()->rules('uuid')->placeholder('xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx'), Field::toggle('sandbox', 'حالت آزمایشی')->help('پول واقعی جابه‌جا نمی‌شود.')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post($this->base().'/pg/v4/payment/request.json', [
            'merchant_id' => $this->config('merchant_id'), 'amount' => $payment->payable_rial, 'currency' => 'IRR', 'callback_url' => $payment->callbackUrl(), 'description' => $this->description($payment),
            'metadata' => array_filter(['mobile' => $this->mobile($payment), 'order_id' => (string) $payment->id]),
        ]);
        if ((int) data_get($result, 'data.code') !== 100) {
            throw $this->failure($result);
        }

        return PaymentStart::redirect($this->base().'/pg/StartPay/'.$this->remember($payment, data_get($result, 'data.authority')));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->post($this->base().'/pg/v4/payment/verify.json', ['merchant_id' => $this->config('merchant_id'), 'authority' => $this->authority($payment), 'amount' => $payment->payable_rial]);
        // ۱۰۱ یعنی همین پرداخت قبلاً تأیید شده است
        if (in_array((int) data_get($result, 'data.code'), [100, 101], true)) {
            return PaymentResult::paid((string) data_get($result, 'data.ref_id'), $this->authority($payment), data_get($result, 'data.card_pan'));
        }
        $code = (int) (data_get($result, 'errors.code') ?? 0);

        return $code === -51 ? PaymentResult::pending('پرداخت هنوز انجام نشده یا ناموفق بوده است.') : ($code === -50 ? throw new GatewayException('مبلغ پرداخت با فاکتور یکی نیست.', 'zarinpal -50') : PaymentResult::pending('پرداخت هنوز در زرین‌پال تأیید نشده است.'));
    }

    private function base(): string
    {
        return $this->sandbox() ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com';
    }

    /** @param array<mixed> $result */
    private function failure(array $result): GatewayException
    {
        $code = (int) (data_get($result, 'errors.code') ?? data_get($result, 'data.code'));
        $message = match ($code) {
            -9 => 'اطلاعات ارسالی به زرین‌پال درست نیست؛ مبلغ یا دامنه بازگشت را بررسی کنید.', -10 => 'مرچنت کد یا آی‌پی سرور در زرین‌پال ثبت نشده است.', -11 => 'مرچنت زرین‌پال فعال نیست.', -12 => 'تعداد درخواست‌ها زیاد است؛ کمی بعد دوباره تلاش کنید.',
            -15 => 'درگاه زرین‌پال شما معلق شده است.', -16 => 'سطح تأیید حساب زرین‌پال کافی نیست.', default => 'زرین‌پال درخواست را نپذیرفت.',
        };

        return new GatewayException($message, 'zarinpal '.$code.' '.json_encode($result['errors'] ?? [], JSON_UNESCAPED_UNICODE));
    }
}
