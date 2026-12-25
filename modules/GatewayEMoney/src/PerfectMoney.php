<?php

declare(strict_types=1);

namespace Modules\GatewayEMoney;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** Perfect Money با امضای V2_HASH. */
final class PerfectMoney extends EMoneyGateway
{
    public static function key(): string
    {
        return 'perfectmoney';
    }

    public static function label(): string
    {
        return 'Perfect Money';
    }

    public static function warning(): string
    {
        return 'طبق خبرها Perfect Money در سال ۲۰۲۵ تعطیل شده است. فقط اگر از کار کردن حسابتان مطمئن هستید فعالش کنید.';
    }

    public static function fields(): array
    {
        return [Field::text('account', 'حساب دلاری')->required()->ltr()->placeholder('U1234567')->rules('regex:/^U\d+$/'), Field::secret('passphrase', 'Alternate Passphrase')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $this->remember($payment, $payment->uuid);

        return PaymentStart::form('https://perfectmoney.com/api/step1.asp', ['PAYEE_ACCOUNT' => $this->config('account'), 'PAYEE_NAME' => (string) setting('general.brand', 'VPN', $payment->bot_id), 'PAYMENT_ID' => $payment->uuid, 'PAYMENT_AMOUNT' => $this->usd($payment), 'PAYMENT_UNITS' => 'USD', 'STATUS_URL' => $payment->notifyUrl(), 'PAYMENT_URL' => $payment->callbackUrl(), 'PAYMENT_URL_METHOD' => 'GET', 'NOPAYMENT_URL' => $payment->callbackUrl(), 'NOPAYMENT_URL_METHOD' => 'GET']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        return PaymentResult::pending('پس از تأیید Perfect Money، پرداخت خودکار ثبت می‌شود.');
    }

    public function canPoll(): bool
    {
        return false;
    }

    public function webhook(Payment $payment, Request $request): ?PaymentResult
    {
        $get = fn (string $key): string => (string) $request->input($key);
        $hash = strtoupper(md5(implode(':', [$get('PAYMENT_ID'), $get('PAYEE_ACCOUNT'), $get('PAYMENT_AMOUNT'), $get('PAYMENT_UNITS'), $get('PAYMENT_BATCH_NUM'), $get('PAYER_ACCOUNT'), strtoupper(md5($this->config('passphrase'))), $get('TIMESTAMPGMT')])));
        if (! hash_equals($hash, $get('V2_HASH')) || $get('PAYMENT_ID') !== $payment->uuid || $get('PAYEE_ACCOUNT') !== $this->config('account') || $get('PAYMENT_UNITS') !== 'USD') {
            return null;
        }
        $this->assertUsd($payment, $get('PAYMENT_AMOUNT'));

        return PaymentResult::paid($get('PAYMENT_BATCH_NUM'), $get('PAYMENT_BATCH_NUM'));
    }
}
