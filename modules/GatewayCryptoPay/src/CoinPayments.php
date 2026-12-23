<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** CoinPayments (API قدیمی v1). */
final class CoinPayments extends UsdGateway
{
    public static function key(): string
    {
        return 'coinpayments';
    }

    public static function label(): string
    {
        return 'CoinPayments';
    }

    public static function warning(): string
    {
        return 'این اتصال با API قدیمی (Legacy) کار می‌کند. اگر داشبورد CoinPayments شما نسخه تازه (V2) است، کلید آن اینجا کار نمی‌کند؛ درگاه دیگری را انتخاب کنید.';
    }

    public static function fields(): array
    {
        return [Field::text('public_key', 'Public Key')->required()->ltr(), Field::secret('private_key', 'Private Key')->required(), Field::text('coin', 'ارز دریافت')->ltr()->default('USDT.TRC20'), Field::text('email', 'ایمیل پیش‌فرض خریدار')->ltr()->required()->rules('email')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->command('create_transaction', ['amount' => $this->usd($payment), 'currency1' => 'USD', 'currency2' => $this->config('coin', 'USDT.TRC20'), 'buyer_email' => $this->config('email'), 'custom' => $payment->uuid, 'ipn_url' => $payment->notifyUrl(), 'success_url' => $payment->callbackUrl()]);
        $this->remember($payment, $result['txn_id'] ?? null);

        return PaymentStart::redirect((string) ($result['checkout_url'] ?? $result['status_url'] ?? ''));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->command('get_tx_info', ['txid' => $this->authority($payment)]);
        $status = (int) ($result['status'] ?? 0);
        if ($status >= 100 || $status === 2) {
            // مقدار دریافتی باید حداقل برابر مقدار درخواستی باشد
            if ((float) ($result['receivedf'] ?? 0) + 0.0000001 < (float) ($result['amountf'] ?? 0)) {
                return PaymentResult::review('مبلغ واریزی کمتر از فاکتور است.');
            }

            return PaymentResult::paid($this->authority($payment), $this->authority($payment));
        }

        return $status < 0 ? PaymentResult::failed('پرداخت رمزارز انجام نشد.') : PaymentResult::pending('در انتظار تأیید شبکه');
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<mixed>
     */
    private function command(string $command, array $params): array
    {
        $body = http_build_query(['version' => 1, 'cmd' => $command, 'key' => $this->config('public_key'), 'format' => 'json', ...$params]);
        $result = $this->json(fn () => $this->http()->withHeaders(['HMAC' => hash_hmac('sha512', $body, $this->config('private_key'))])->withBody($body, 'application/x-www-form-urlencoded')->post('https://www.coinpayments.net/api.php'));
        if (($result['error'] ?? '') !== 'ok') {
            throw new GatewayException('CoinPayments درخواست را نپذیرفت.', 'coinpayments '.($result['error'] ?? ''));
        }

        return (array) ($result['result'] ?? []);
    }
}
