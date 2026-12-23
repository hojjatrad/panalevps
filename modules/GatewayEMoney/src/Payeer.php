<?php

declare(strict_types=1);

namespace Modules\GatewayEMoney;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** Payeer با امضای SHA-256. */
final class Payeer extends EMoneyGateway
{
    public static function key(): string
    {
        return 'payeer';
    }

    public static function label(): string
    {
        return 'Payeer';
    }

    public static function warning(): string
    {
        return 'طبق اعلام خود شرکت، Payeer از ژانویه ۲۰۲۶ فعالیتش را متوقف کرده است. فعال کردن آن توصیه نمی‌شود.';
    }

    public static function fields(): array
    {
        return [Field::text('shop', 'شناسه فروشگاه')->required()->ltr(), Field::secret('secret', 'کلید مخفی')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $this->remember($payment, $payment->uuid);
        $amount = $this->usd($payment);
        $description = base64_encode($this->description($payment));
        $sign = strtoupper(hash('sha256', implode(':', [$this->config('shop'), $payment->uuid, $amount, 'USD', $description, $this->config('secret')])));

        return PaymentStart::form('https://payeer.com/merchant/', ['m_shop' => $this->config('shop'), 'm_orderid' => $payment->uuid, 'm_amount' => $amount, 'm_curr' => 'USD', 'm_desc' => $description, 'm_sign' => $sign, 'm_process' => 'send']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        return PaymentResult::pending('پس از تأیید Payeer، پرداخت خودکار ثبت می‌شود.');
    }

    public function canPoll(): bool
    {
        return false;
    }

    public function webhook(Payment $payment, Request $request): ?PaymentResult
    {
        $parts = array_map(fn (string $key): string => (string) $request->input($key), ['m_operation_id', 'm_operation_ps', 'm_operation_date', 'm_operation_pay_date', 'm_shop', 'm_orderid', 'm_amount', 'm_curr', 'm_desc', 'm_status']);
        if ($request->filled('m_params')) {
            $parts[] = (string) $request->input('m_params');
        }
        $sign = strtoupper(hash('sha256', implode(':', [...$parts, $this->config('secret')])));
        if (! hash_equals($sign, (string) $request->input('m_sign')) || $request->input('m_orderid') !== $payment->uuid || $request->input('m_curr') !== 'USD') {
            return null;
        }
        if ($request->input('m_status') !== 'success') {
            return PaymentResult::failed('پرداخت Payeer انجام نشد.');
        }
        $this->assertUsd($payment, $request->input('m_amount'));

        return PaymentResult::paid((string) $request->input('m_operation_id'), (string) $request->input('m_operation_id'));
    }

    public function webhookReply(Payment $payment): string
    {
        return $payment->uuid.'|success';
    }
}
