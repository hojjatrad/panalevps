<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** NowPayments با وب‌هوک امضاشده. */
final class NowPayments extends UsdGateway
{
    public static function key(): string
    {
        return 'nowpayments';
    }

    public static function label(): string
    {
        return 'NowPayments';
    }

    public static function fields(): array
    {
        return [Field::secret('api_key', 'API Key')->required(), Field::secret('ipn_secret', 'IPN Secret')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://api.nowpayments.io/v1/invoice', ['price_amount' => (float) $this->usd($payment), 'price_currency' => 'usd', 'order_id' => $payment->uuid, 'order_description' => $this->description($payment), 'ipn_callback_url' => $payment->notifyUrl(), 'success_url' => $payment->callbackUrl(), 'cancel_url' => $payment->callbackUrl()], ['x-api-key' => $this->config('api_key')]);
        if (empty($result['invoice_url'])) {
            throw new GatewayException('NowPayments درخواست را نپذیرفت. مبلغ شاید کمتر از حداقل باشد.', 'nowpayments '.json_encode($result));
        }
        $this->remember($payment, $result['id'] ?? null);

        return PaymentStart::redirect((string) $result['invoice_url']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        return PaymentResult::pending('پس از تأیید شبکه، پرداخت خودکار ثبت می‌شود.');
    }

    public function canPoll(): bool
    {
        return false;
    }

    /** تأیید فقط با وب‌هوک امضاشده: HMAC-SHA512 روی JSON مرتب‌شده. */
    public function webhook(Payment $payment, Request $request): ?PaymentResult
    {
        $data = $request->json()->all();
        self::sort($data);
        $signature = hash_hmac('sha512', (string) json_encode($data, JSON_UNESCAPED_SLASHES), $this->config('ipn_secret'));
        if ($data === [] || ! hash_equals($signature, (string) $request->header('x-nowpayments-sig')) || ($data['order_id'] ?? '') !== $payment->uuid) {
            return null;
        }

        return match ($data['payment_status'] ?? '') {
            'finished' => $this->paid($payment, $data), 'partially_paid' => PaymentResult::review('مبلغ واریزی کمتر از فاکتور است.'), 'failed', 'expired', 'refunded' => PaymentResult::failed('پرداخت رمزارز انجام نشد.'), default => PaymentResult::pending('در انتظار تأیید شبکه'),
        };
    }

    /** @param array<string,mixed> $data */
    private function paid(Payment $payment, array $data): PaymentResult
    {
        $this->assertUsd($payment, $data['price_amount'] ?? 0);

        return PaymentResult::paid((string) ($data['payment_id'] ?? ''), (string) ($data['payment_id'] ?? '') ?: null);
    }

    /** @param array<mixed> $data */
    private static function sort(array &$data): void
    {
        ksort($data);
        foreach ($data as &$value) {
            is_array($value) && self::sort($value);
        }
    }
}
