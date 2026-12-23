<?php

declare(strict_types=1);

namespace Modules\GatewayCryptoPay;

use App\Models\Payment;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Services\RateService;

/** پایه درگاه‌هایی که فاکتور دلاری می‌سازند؛ مبلغ تومانی با نرخ لحظه‌ای تتر تبدیل می‌شود. */
abstract class UsdGateway extends Gateway
{
    public static function group(): string
    {
        return 'رمزارز';
    }

    public static function emoji(): string
    {
        return '🪙';
    }

    /** مبلغ دلاری فاکتور؛ یک بار حساب و ذخیره می‌شود تا تأیید با همان عدد انجام شود. */
    protected function usd(Payment $payment): string
    {
        $rate = app(RateService::class)->toman('USDT') ?? throw new GatewayException('نرخ ارز در دسترس نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'no usdt rate');
        $usd = max(0.01, ceil($payment->payableToman() / $rate * 100) / 100);
        $payment->update(['currency' => 'USD', 'crypto_amount' => $usd, 'rate' => $rate]);

        return number_format($usd, 2, '.', '');
    }

    /** مبلغ فاکتور درگاه نباید کمتر از مبلغ ما باشد. */
    protected function assertUsd(Payment $payment, mixed $amount): void
    {
        if ((float) $amount + 0.001 < (float) $payment->crypto_amount) {
            throw new GatewayException('مبلغ پرداخت‌شده با فاکتور یکی نیست.', "expected {$payment->crypto_amount} got {$amount}");
        }
    }
}
