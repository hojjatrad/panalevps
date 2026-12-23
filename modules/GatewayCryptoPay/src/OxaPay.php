<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** OxaPay نسخه ۱. */
final class OxaPay extends UsdGateway
{
    public static function key(): string
    {
        return 'oxapay';
    }

    public static function label(): string
    {
        return 'OxaPay';
    }

    public static function fields(): array
    {
        return [Field::secret('merchant_key', 'Merchant API Key')->required(), Field::toggle('sandbox', 'حالت آزمایشی')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://api.oxapay.com/v1/payment/invoice', ['amount' => (float) $this->usd($payment), 'currency' => 'USD', 'lifetime' => 60, 'callback_url' => $payment->notifyUrl(), 'return_url' => $payment->callbackUrl(), 'order_id' => $payment->uuid, 'description' => $this->description($payment), 'sandbox' => $this->sandbox()], ['merchant_api_key' => $this->config('merchant_key')]);
        if (empty($result['data']['payment_url'])) {
            throw new GatewayException('OxaPay درخواست را نپذیرفت.', 'oxapay '.json_encode($result['error'] ?? $result['message'] ?? $result));
        }
        $this->remember($payment, $result['data']['track_id'] ?? null);

        return PaymentStart::redirect((string) $result['data']['payment_url']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->json(fn () => $this->http()->withHeaders(['merchant_api_key' => $this->config('merchant_key')])->get('https://api.oxapay.com/v1/payment/'.rawurlencode($this->authority($payment))));
        $data = (array) ($result['data'] ?? []);
        $status = strtolower((string) ($data['status'] ?? ''));
        if (in_array($status, ['paid', 'manual_accept'], true)) {
            $this->assertUsd($payment, $data['amount'] ?? 0);

            return PaymentResult::paid($this->authority($payment), $this->authority($payment));
        }

        return match ($status) {
            'underpaid' => PaymentResult::review('مبلغ واریزی کمتر از فاکتور است.'), 'expired', 'refunded', 'refunding' => PaymentResult::failed('پرداخت رمزارز انجام نشد.'), default => PaymentResult::pending('در انتظار تأیید شبکه'),
        };
    }
}
