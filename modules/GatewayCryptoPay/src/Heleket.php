<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** Heleket؛ ساختار API آن مانند Cryptomus است. */
final class Heleket extends UsdGateway
{
    public static function key(): string
    {
        return 'heleket';
    }

    public static function label(): string
    {
        return 'Heleket';
    }

    public static function fields(): array
    {
        return [Field::text('merchant', 'Merchant UUID')->required()->ltr(), Field::secret('api_key', 'Payment API Key')->required()];
    }

    private const BASE = 'https://api.heleket.com/v1';

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->signed('/payment', ['amount' => $this->usd($payment), 'currency' => 'USD', 'order_id' => $payment->uuid, 'url_callback' => $payment->notifyUrl(), 'url_return' => $payment->callbackUrl(), 'url_success' => $payment->callbackUrl(), 'lifetime' => 3600]);
        if (empty($result['result']['url'])) {
            throw new GatewayException('Heleket درخواست را نپذیرفت.', 'heleket '.json_encode($result['errors'] ?? $result['message'] ?? $result));
        }
        $this->remember($payment, $result['result']['uuid'] ?? null);

        return PaymentStart::redirect((string) $result['result']['url']);
    }

    /** وب‌هوک فقط زنگ خبر است؛ نتیجه همیشه با API خوانده می‌شود. */
    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = (array) ($this->signed('/payment/info', ['uuid' => $this->authority($payment)])['result'] ?? []);
        $status = (string) ($result['payment_status'] ?? $result['status'] ?? '');
        if (in_array($status, ['paid', 'paid_over'], true)) {
            $this->assertUsd($payment, $result['amount'] ?? 0);

            return PaymentResult::paid($this->authority($payment), $this->authority($payment));
        }

        return match ($status) {
            'wrong_amount', 'wrong_amount_waiting' => PaymentResult::review('مبلغ واریزی با فاکتور یکی نیست.'), 'locked' => PaymentResult::review('پول رسیده ولی درگاه آن را برای بررسی AML نگه داشته است.'), 'cancel', 'fail', 'system_fail' => PaymentResult::failed('پرداخت رمزارز انجام نشد.'), default => PaymentResult::pending('در انتظار تأیید شبکه'),
        };
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function signed(string $path, array $data): array
    {
        $body = (string) json_encode($data);

        return $this->json(fn () => $this->http()->withHeaders(['merchant' => $this->config('merchant'), 'sign' => md5(base64_encode($body).$this->config('api_key'))])->withBody($body)->post(self::BASE.$path));
    }
}
