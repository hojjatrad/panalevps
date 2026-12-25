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

/** پی‌پینگ نسخه ۳؛ مبلغ‌ها به تومان است. */
final class PayPing extends Gateway
{
    public static function key(): string
    {
        return 'payping';
    }

    public static function label(): string
    {
        return 'پی‌پینگ';
    }

    public static function emoji(): string
    {
        return '🟢';
    }

    public static function fields(): array
    {
        return [Field::secret('token', 'توکن')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://api.payping.ir/v3/pay', ['amount' => intdiv($payment->payable_rial, 10), 'returnUrl' => $payment->callbackUrl(), 'payerIdentity' => $this->mobile($payment), 'description' => $this->description($payment), 'clientRefId' => $payment->uuid], $this->headers());
        if (empty($result['paymentCode'])) {
            throw new GatewayException('پی‌پینگ درخواست را نپذیرفت. توکن را بررسی کنید.', 'payping '.json_encode($result, JSON_UNESCAPED_UNICODE));
        }

        return PaymentStart::redirect('https://api.payping.ir/v3/pay/start/'.$this->remember($payment, $result['paymentCode']));
    }

    /** پی‌پینگ شناسه بازگشتی را برای تأیید لازم دارد؛ همان‌جا ذخیره می‌شود تا بعداً هم قابل پیگیری باشد. */
    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $data = json_decode((string) $request?->input('data'), true);
        $reference = (string) ((is_array($data) ? ($data['paymentRefId'] ?? null) : null) ?? $request?->input('refid') ?? $payment->meta['payping_ref'] ?? '');
        if (! ctype_digit($reference) || $reference === '0') {
            return PaymentResult::pending('هنوز بازگشتی از پی‌پینگ ثبت نشده است.');
        }
        $payment->remember(['payping_ref' => $reference]);
        $response = null;
        $result = $this->json(function () use ($payment, $reference, &$response) {
            return $response = $this->http()->withHeaders($this->headers())->post('https://api.payping.ir/v3/pay/verify', ['paymentRefId' => (int) $reference, 'paymentCode' => $this->authority($payment), 'amount' => intdiv($payment->payable_rial, 10)]);
        });
        $already = $response?->status() === 409 && (int) data_get($result, 'metaData.code') === 110;
        if ($response?->status() !== 200 && ! $already) {
            return PaymentResult::pending('پرداخت هنوز در پی‌پینگ تأیید نشده است.');
        }

        return PaymentResult::paid($reference, $this->authority($payment), $result['cardNumber'] ?? null);
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->config('token')];
    }
}
