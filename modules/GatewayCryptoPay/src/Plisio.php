<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** Plisio با استعلام از API. */
final class Plisio extends UsdGateway
{
    public static function key(): string
    {
        return 'plisio';
    }

    public static function label(): string
    {
        return 'Plisio';
    }

    public static function fields(): array
    {
        return [Field::secret('api_key', 'Secret Key')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->json(fn () => $this->http()->get('https://api.plisio.net/api/v1/invoices/new', ['api_key' => $this->config('api_key'), 'source_currency' => 'USD', 'source_amount' => $this->usd($payment), 'order_number' => $payment->id, 'order_name' => $this->description($payment), 'callback_url' => $payment->notifyUrl().'?json=true', 'success_callback_url' => $payment->notifyUrl().'?json=true', 'success_invoice_url' => $payment->callbackUrl()]));
        if (($result['status'] ?? '') !== 'success' || empty($result['data']['invoice_url'])) {
            throw new GatewayException('Plisio درخواست را نپذیرفت.', 'plisio '.json_encode($result['data'] ?? $result));
        }
        $this->remember($payment, $result['data']['txn_id'] ?? null);

        return PaymentStart::redirect((string) $result['data']['invoice_url']);
    }

    /** وب‌هوک فقط زنگ خبر است؛ نتیجه همیشه از خود Plisio خوانده می‌شود. */
    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $this->followSwitch($payment, (string) $request?->input('txn_id'));
        $result = $this->json(fn () => $this->http()->get('https://api.plisio.net/api/v1/operations/'.rawurlencode($this->authority($payment)), ['api_key' => $this->config('api_key')]));
        $data = (array) ($result['data'] ?? []);
        $status = (string) ($data['status'] ?? '');
        if ($status === 'completed') {
            $this->assertUsd($payment, $data['source_amount'] ?? data_get($data, 'params.source_amount') ?? $payment->crypto_amount);

            return PaymentResult::paid($this->authority($payment), $this->authority($payment));
        }

        return match ($status) {
            'mismatch' => PaymentResult::review('مبلغ واریزی بیشتر از فاکتور است.'),
            // فاکتور منقضی ممکن است بخشی از پول را گرفته باشد؛ آن پول نباید گم شود
            'expired', 'cancelled', 'error' => (float) ($data['amount'] ?? 0) > 0 ? PaymentResult::review('بخشی از مبلغ واریز شده و فاکتور منقضی شده است.') : PaymentResult::failed('پرداخت رمزارز انجام نشد.'), default => PaymentResult::pending('در انتظار تأیید شبکه'),
        };
    }

    /** وقتی خریدار در صفحه Plisio ارز را عوض می‌کند، فاکتور تازه‌ای با همان شماره سفارش ساخته می‌شود. */
    private function followSwitch(Payment $payment, string $id): void
    {
        if ($id === '' || $id === $payment->authority || preg_match('/^[a-z0-9]{10,64}$/i', $id) !== 1) {
            return;
        }
        $data = (array) ($this->json(fn () => $this->http()->get('https://api.plisio.net/api/v1/operations/'.rawurlencode($id), ['api_key' => $this->config('api_key')]))['data'] ?? []);
        // شماره سفارش از خود Plisio خوانده می‌شود، پس شناسه جعلی یا مربوط به پرداخت دیگر پذیرفته نمی‌شود
        if ((string) ($data['order_number'] ?? data_get($data, 'params.order_number')) === (string) $payment->id) {
            $payment->update(['authority' => $id]);
        }
    }
}
