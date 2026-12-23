<?php

declare(strict_types=1);

namespace Modules\GatewayBanks;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** پرداخت الکترونیک پاسارگاد (REST). */
final class Pasargad extends Gateway
{
    public static function key(): string
    {
        return 'pasargad';
    }

    public static function label(): string
    {
        return 'پاسارگاد';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::text('terminal', 'شماره ترمینال')->required()->ltr(), Field::text('username', 'نام کاربری')->required()->ltr(), Field::secret('password', 'رمز')->required(), Field::text('base_url', 'آدرس سرویس')->ltr()->default('https://pep.shaparak.ir/dorsa1')->rules('url')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $invoice = $this->orderNumber($payment);
        $result = $this->call('/api/payment/purchase', ['invoice' => $invoice, 'invoiceDate' => now('Asia/Tehran')->format('Y/m/d H:i:s'), 'amount' => $payment->payable_rial, 'serviceCode' => 8, 'serviceType' => 'PURCHASE', 'terminalNumber' => $this->config('terminal'), 'callbackApi' => $payment->callbackUrl(), 'mobileNumber' => $this->mobile($payment)]);
        if ((int) ($result['resultCode'] ?? -1) !== 0 || empty($result['data']['url'])) {
            throw new GatewayException('درگاه پاسارگاد درخواست را نپذیرفت: '.mb_substr((string) ($result['resultMsg'] ?? ''), 0, 120), 'pasargad '.($result['resultCode'] ?? ''));
        }
        $this->remember($payment, $invoice);

        return PaymentStart::redirect((string) $result['data']['url']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $invoice = $this->authority($payment);
        $inquiry = $this->call('/api/payment/payment-inquiry', ['invoiceId' => $invoice]);
        $data = (array) ($inquiry['data'] ?? []);
        // وضعیت ۰ یعنی پرداخت‌شده و منتظر تأیید؛ ۲ یعنی قبلاً تأیید شده است
        if ((int) ($inquiry['resultCode'] ?? -1) !== 0 || ! in_array((int) ($data['status'] ?? -1), [0, 2], true)) {
            return PaymentResult::pending('پرداخت هنوز در پاسارگاد تأیید نشده است.');
        }
        $this->assertAmount($payment, $data['amount'] ?? null);
        if ((int) $data['status'] === 0) {
            $confirm = $this->call('/api/payment/confirm-transactions', ['invoice' => $invoice, 'urlId' => $data['url'] ?? '']);
            if ((int) ($confirm['resultCode'] ?? -1) !== 0) {
                throw new GatewayException('پاسارگاد تراکنش را نهایی نکرد؛ کمی بعد دوباره بررسی کنید.', 'pasargad confirm '.($confirm['resultCode'] ?? ''));
            }
            $data = [...$data, ...(array) ($confirm['data'] ?? [])];
        }

        return PaymentResult::paid((string) ($data['referenceNumber'] ?? $invoice), $invoice, $data['maskedCardNumber'] ?? null);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function call(string $path, array $data): array
    {
        $base = rtrim($this->config('base_url', 'https://pep.shaparak.ir/dorsa1'), '/');
        $token = Cache::remember('pasargad:'.sha1($base.$this->config('username').$this->config('password')), 480, function () use ($base): string {
            $result = $this->post($base.'/token/getToken', ['username' => $this->config('username'), 'password' => $this->config('password')]);

            return (string) ($result['token'] ?? throw new GatewayException('ورود به درگاه پاسارگاد ناموفق بود.', 'pasargad token '.($result['resultCode'] ?? '')));
        });

        return $this->post($base.$path, $data, ['Authorization' => 'Bearer '.$token]);
    }
}
