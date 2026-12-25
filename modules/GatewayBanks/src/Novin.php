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

/** پرداخت نوین آرین، شرکت پرداخت بانک اقتصاد نوین. */
final class Novin extends Gateway
{
    public static function key(): string
    {
        return 'novin';
    }

    public static function label(): string
    {
        return 'پرداخت نوین (اقتصاد نوین)';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::secret('pin', 'پین پذیرنده (CorporationPin)')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://pna.shaparak.ir/mhipg/api/Payment/NormalSale', ['CorporationPin' => $this->config('pin'), 'Amount' => $payment->payable_rial, 'OrderId' => $this->orderNumber($payment), 'CallBackUrl' => $payment->callbackUrl(), 'AdditionalData' => $this->description($payment), 'Originator' => $this->mobile($payment)]);
        if ((string) ($result['status'] ?? '') !== '0') {
            throw new GatewayException('درگاه پرداخت نوین درخواست را نپذیرفت: '.mb_substr((string) ($result['message'] ?? $result['title'] ?? ''), 0, 120), 'pna '.($result['status'] ?? ''));
        }

        return PaymentStart::redirect('https://pna.shaparak.ir/mhui/home/index/'.$this->remember($payment, $result['token'] ?? null));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $token = $this->authority($payment);
        $result = $this->post('https://pna.shaparak.ir/mhipg/api/Payment/confirm', ['CorporationPin' => $this->config('pin'), 'Token' => $token]);
        $rrn = (string) ($result['rrn'] ?? '0');
        // وضعیت ۲ یعنی قبلاً تأیید شده است
        if (! in_array((string) ($result['status'] ?? ''), ['0', '2'], true) || $rrn === '0' || $rrn === '') {
            return PaymentResult::pending('پرداخت هنوز در پرداخت نوین تأیید نشده است.');
        }

        return PaymentResult::paid($rrn, $token, $result['cardNumberMasked'] ?? null);
    }
}
