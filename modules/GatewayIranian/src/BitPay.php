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

/** بیت‌پی. */
final class BitPay extends Gateway
{
    public static function key(): string
    {
        return 'bitpay';
    }

    public static function label(): string
    {
        return 'بیت‌پی';
    }

    public static function emoji(): string
    {
        return '🔶';
    }

    public static function fields(): array
    {
        return [Field::text('api', 'کلید API')->required()->ltr()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $response = $this->http()->asForm()->post('https://bitpay.ir/payment/gateway-send', ['api' => $this->config('api'), 'amount' => $payment->payable_rial, 'redirect' => $payment->callbackUrl(), 'factorId' => $payment->id, 'description' => $this->description($payment)]);
        $id = trim($response->body());
        if (! ctype_digit($id) || (int) $id < 1) {
            throw new GatewayException('بیت‌پی درخواست را نپذیرفت. کلید API را بررسی کنید.', 'bitpay '.mb_substr($id, 0, 100));
        }

        return PaymentStart::redirect('https://bitpay.ir/payment/gateway-'.$this->remember($payment, $id).'-get');
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $transaction = (string) ($request?->input('trans_id') ?? $payment->meta['bitpay_trans'] ?? '');
        if (! ctype_digit($transaction)) {
            return PaymentResult::pending('هنوز بازگشتی از بیت‌پی ثبت نشده است.');
        }
        $payment->remember(['bitpay_trans' => $transaction]);
        $result = $this->json(fn () => $this->http()->asForm()->post('https://bitpay.ir/payment/gateway-result-second', ['api' => $this->config('api'), 'id_get' => $this->authority($payment), 'trans_id' => $transaction, 'json' => 1]));
        if (! in_array((int) ($result['status'] ?? 0), [1, 11], true)) {
            return PaymentResult::pending('پرداخت هنوز در بیت‌پی تأیید نشده است.');
        }
        $this->assertAmount($payment, $result['amount'] ?? null);

        return PaymentResult::paid($transaction, $transaction, $result['cardNum'] ?? null);
    }
}
