<?php

declare(strict_types=1);

namespace Modules\GatewayStars;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** Telegram Stars. */
final class Stars extends Gateway
{
    public static function key(): string
    {
        return 'stars';
    }

    public static function label(): string
    {
        return 'ستاره تلگرام';
    }

    public static function group(): string
    {
        return 'تلگرام';
    }

    public static function emoji(): string
    {
        return '⭐️';
    }

    public static function fields(): array
    {
        return [Field::money('toman_per_star', 'ارزش هر ستاره')->required()->suffix('تومان')->rules('min:1')->help('درآمد خالص شما از هر ستاره حدود ۰٫۰۱۳ دلار است؛ عدد را کمی بیشتر از نرخ روز بگذارید.')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $rate = max(1, (int) $this->config('toman_per_star', '0'));
        $stars = (int) ceil($payment->payableToman() / $rate);
        if ($stars < 1 || $stars > 100000) {
            throw new GatewayException('این مبلغ با ستاره قابل پرداخت نیست.', 'stars '.$stars);
        }
        $payment->update(['currency' => 'XTR', 'crypto_amount' => $stars, 'rate' => $rate]);
        $payment->remember(['stars' => $stars]);

        return PaymentStart::invoice(['title' => mb_substr($this->description($payment), 0, 32), 'description' => mb_substr((string) ($payment->order?->title() ?? 'شارژ کیف پول'), 0, 250), 'payload' => $payment->uuid, 'currency' => 'XTR', 'prices' => [['label' => 'پرداخت', 'amount' => $stars]]]);
    }

    /** رسید پرداخت را خود تلگرام از طریق وب‌هوک محافظت‌شده می‌فرستد. */
    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $charge = (string) ($payment->meta['stars_charge'] ?? '');
        if ($charge === '' || (int) ($payment->meta['stars_paid'] ?? 0) < (int) ($payment->meta['stars'] ?? PHP_INT_MAX)) {
            return PaymentResult::pending('پرداخت ستاره هنوز انجام نشده است.');
        }

        return PaymentResult::paid($charge, $charge);
    }

    public function canPoll(): bool
    {
        return false;
    }
}
