<?php

declare(strict_types=1);

namespace Modules\GatewayEMoney;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** WebMoney با امضای SHA-256. */
final class WebMoney extends EMoneyGateway
{
    public static function key(): string
    {
        return 'webmoney';
    }

    public static function label(): string
    {
        return 'WebMoney';
    }

    public static function warning(): string
    {
        return 'پیش از فعال کردن، از باز بودن این سرویس برای کشور خودتان مطمئن شوید.';
    }

    public static function fields(): array
    {
        return [Field::text('purse', 'کیف پول دلاری')->required()->ltr()->placeholder('Z123456789012')->rules('regex:/^[A-Z]\d{12}$/'), Field::secret('secret', 'Secret Key')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $this->remember($payment, $payment->uuid);

        return PaymentStart::form('https://merchant.webmoney.com/lmi/payment_utf.asp', ['LMI_PAYEE_PURSE' => $this->config('purse'), 'LMI_PAYMENT_AMOUNT' => $this->usd($payment), 'LMI_PAYMENT_NO' => (string) $payment->id, 'LMI_PAYMENT_DESC_BASE64' => base64_encode($this->description($payment)), 'LMI_RESULT_URL' => $payment->notifyUrl(), 'LMI_SUCCESS_URL' => $payment->callbackUrl(), 'LMI_SUCCESS_METHOD' => '0', 'LMI_FAIL_URL' => $payment->callbackUrl(), 'LMI_FAIL_METHOD' => '0']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        return PaymentResult::pending('پس از تأیید WebMoney، پرداخت خودکار ثبت می‌شود.');
    }

    public function canPoll(): bool
    {
        return false;
    }

    public function webhook(Payment $payment, Request $request): ?PaymentResult
    {
        $get = fn (string $key): string => (string) $request->input($key);
        if ($get('LMI_PREREQUEST') === '1') {
            return PaymentResult::pending(); // پیش‌درخواست؛ هنوز پولی جابه‌جا نشده است
        }
        $hash = strtoupper(hash('sha256', $get('LMI_PAYEE_PURSE').$get('LMI_PAYMENT_AMOUNT').$get('LMI_PAYMENT_NO').$get('LMI_MODE').$get('LMI_SYS_INVS_NO').$get('LMI_SYS_TRANS_NO').$get('LMI_SYS_TRANS_DATE').$this->config('secret').$get('LMI_PAYER_PURSE').$get('LMI_PAYER_WM')));
        // LMI_MODE برابر ۱ یعنی پرداخت آزمایشی
        if (! hash_equals($hash, strtoupper($get('LMI_HASH'))) || $get('LMI_PAYMENT_NO') !== (string) $payment->id || $get('LMI_PAYEE_PURSE') !== $this->config('purse') || $get('LMI_MODE') === '1') {
            return null;
        }
        $this->assertUsd($payment, $get('LMI_PAYMENT_AMOUNT'));

        return PaymentResult::paid($get('LMI_SYS_TRANS_NO'), $get('LMI_SYS_TRANS_NO'));
    }

    public function webhookReply(Payment $payment): string
    {
        return 'YES';
    }
}
