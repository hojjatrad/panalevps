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

/** آقای پرداخت نسخه ۲؛ مبلغ‌ها به تومان است. */
final class AqayePardakht extends Gateway
{
    public static function key(): string
    {
        return 'aqayepardakht';
    }

    public static function label(): string
    {
        return 'آقای پرداخت';
    }

    public static function emoji(): string
    {
        return '🔹';
    }

    public static function fields(): array
    {
        return [Field::text('pin', 'پین درگاه')->required()->ltr(), Field::toggle('sandbox', 'حالت آزمایشی')->help('پول واقعی جابه‌جا نمی‌شود.')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://panel.aqayepardakht.ir/api/v2/create', ['pin' => $this->pin(), 'amount' => intdiv($payment->payable_rial, 10), 'callback' => $payment->callbackUrl(), 'invoice_id' => (string) $payment->id, 'mobile' => $this->mobile($payment), 'description' => $this->description($payment)]);
        if (($result['status'] ?? '') !== 'success') {
            throw new GatewayException('آقای پرداخت درخواست را نپذیرفت. پین درگاه را بررسی کنید.', 'aqayepardakht '.($result['code'] ?? ''));
        }

        return PaymentStart::redirect('https://panel.aqayepardakht.ir/startpay/'.($this->sandbox() ? 'sandbox/' : '').$this->remember($payment, $result['transid'] ?? null));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->post('https://panel.aqayepardakht.ir/api/v2/verify', ['pin' => $this->pin(), 'amount' => intdiv($payment->payable_rial, 10), 'transid' => $this->authority($payment)]);

        // کد ۲ یعنی قبلاً تأیید شده است
        return ($result['status'] ?? '') === 'success' || (string) ($result['code'] ?? '') === '2' ? PaymentResult::paid((string) ($request?->input('tracking_number') ?: $this->authority($payment)), $this->authority($payment)) : PaymentResult::pending('پرداخت هنوز در آقای پرداخت تأیید نشده است.');
    }

    private function pin(): string
    {
        return $this->sandbox() ? 'sandbox' : $this->config('pin');
    }
}
