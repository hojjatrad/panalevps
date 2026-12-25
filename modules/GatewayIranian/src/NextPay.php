<?php

declare(strict_types=1);

namespace Modules\GatewayIranian;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** نکست‌پی؛ مبلغ‌ها به تومان است. */
final class NextPay extends Gateway
{
    public static function key(): string
    {
        return 'nextpay';
    }

    public static function label(): string
    {
        return 'نکست‌پی';
    }

    public static function emoji(): string
    {
        return '🔻';
    }

    public static function warning(): string
    {
        return 'طبق خبرهای منتشرشده این سرویس فعالیتش را متوقف کرده است. پیش از فعال کردن، از کار کردن آن مطمئن شوید.';
    }

    public static function fields(): array
    {
        return [Field::text('api_key', 'کلید API')->required()->ltr()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->json(fn () => $this->http()->asForm()->post('https://nextpay.org/nx/gateway/token', array_filter(['api_key' => $this->config('api_key'), 'order_id' => (string) $payment->id, 'amount' => intdiv($payment->payable_rial, 10), 'callback_uri' => $payment->callbackUrl(), 'customer_phone' => $this->mobile($payment)])));
        if ((int) ($result['code'] ?? 0) !== -1) {
            throw new GatewayException('نکست‌پی درخواست را نپذیرفت.', 'nextpay '.($result['code'] ?? ''));
        }

        return PaymentStart::redirect('https://nextpay.org/nx/gateway/payment/'.$this->remember($payment, $result['trans_id'] ?? null));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->json(fn () => $this->http()->asForm()->post('https://nextpay.org/nx/gateway/verify', ['api_key' => $this->config('api_key'), 'trans_id' => $this->authority($payment), 'amount' => intdiv($payment->payable_rial, 10)]));

        // -49 یعنی قبلاً تأیید شده است
        return isset($result['code']) && in_array((int) $result['code'], [0, -49], true) ? PaymentResult::paid((string) ($result['Shaparak_Ref_Id'] ?? $this->authority($payment)), $this->authority($payment), $result['card_holder'] ?? null) : PaymentResult::pending('پرداخت هنوز در نکست‌پی تأیید نشده است.');
    }
}
