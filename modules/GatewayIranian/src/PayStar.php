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

/** پی‌استار با امضای HMAC. */
final class PayStar extends Gateway
{
    public static function key(): string
    {
        return 'paystar';
    }

    public static function label(): string
    {
        return 'پی‌استار';
    }

    public static function emoji(): string
    {
        return '🟣';
    }

    public static function fields(): array
    {
        return [Field::text('gateway_id', 'شناسه درگاه')->required()->ltr(), Field::secret('sign_key', 'کلید امضا')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $sign = hash_hmac('sha512', "{$payment->payable_rial}#{$payment->uuid}#{$payment->callbackUrl()}", $this->config('sign_key'));
        $result = $this->post('https://core.paystar.ir/api/pardakht/create', ['amount' => $payment->payable_rial, 'order_id' => $payment->uuid, 'callback' => $payment->callbackUrl(), 'phone' => $this->mobile($payment), 'description' => $this->description($payment), 'sign' => $sign], $this->headers());
        if ((int) ($result['status'] ?? 0) !== 1) {
            throw new GatewayException('پی‌استار درخواست را نپذیرفت. شناسه درگاه و کلید امضا را بررسی کنید.', 'paystar '.json_encode($result, JSON_UNESCAPED_UNICODE));
        }
        $this->remember($payment, data_get($result, 'data.ref_num'));

        return PaymentStart::form('https://core.paystar.ir/api/pardakht/payment', ['token' => (string) data_get($result, 'data.token')]);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $tracking = (string) ($request?->input('tracking_code') ?? $payment->meta['paystar_tracking'] ?? '');
        $card = (string) ($request?->input('card_number') ?? $payment->meta['paystar_card'] ?? '');
        if ($tracking === '') {
            return PaymentResult::pending('هنوز بازگشتی از پی‌استار ثبت نشده است.');
        }
        $payment->remember(['paystar_tracking' => $tracking, 'paystar_card' => $card]);
        $ref = $this->authority($payment);
        $sign = hash_hmac('sha512', "{$payment->payable_rial}#{$ref}#{$card}#{$tracking}", $this->config('sign_key'));
        $result = $this->post('https://core.paystar.ir/api/pardakht/verify', ['ref_num' => $ref, 'amount' => $payment->payable_rial, 'tracking_code' => $tracking, 'sign' => $sign], $this->headers());

        // -6 یعنی همین پرداخت قبلاً تأیید شده است
        return in_array((int) ($result['status'] ?? 0), [1, -6], true) ? PaymentResult::paid($tracking, $ref, $card ?: null) : PaymentResult::pending('پرداخت هنوز در پی‌استار تأیید نشده است.');
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->config('gateway_id')];
    }
}
