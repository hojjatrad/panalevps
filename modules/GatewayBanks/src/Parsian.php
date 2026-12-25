<?php

declare(strict_types=1);

namespace Modules\GatewayBanks;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use App\Payments\Soap;
use Illuminate\Http\Request;

/** تجارت الکترونیک پارسیان. */
final class Parsian extends Gateway
{
    public static function key(): string
    {
        return 'parsian';
    }

    public static function label(): string
    {
        return 'پارسیان';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::secret('pin', 'پین درگاه (LoginAccount)')->required()];
    }

    private const BASE = 'https://pec.shaparak.ir/NewIPGServices/';

    private const NS = 'https://pec.Shaparak.ir/NewIPGServices/';

    public function start(Payment $payment): PaymentStart
    {
        $xml = Soap::call(self::BASE.'Sale/SaleService.asmx', 'SalePaymentRequest', ['requestData' => ['LoginAccount' => $this->config('pin'), 'Amount' => $payment->payable_rial, 'OrderId' => $this->orderNumber($payment), 'CallBackUrl' => $payment->callbackUrl(), 'AdditionalData' => $this->description($payment)]], self::NS.'Sale/SaleService');
        $token = Soap::value($xml, 'Token');
        if (Soap::value($xml, 'Status') !== '0' || $token === null || (int) $token < 1) {
            throw new GatewayException('درگاه پارسیان درخواست را نپذیرفت: '.mb_substr((string) Soap::value($xml, 'Message'), 0, 120), 'parsian '.Soap::value($xml, 'Status'));
        }

        return PaymentStart::redirect('https://pec.shaparak.ir/NewIPG/?Token='.$this->remember($payment, $token));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        if ($request !== null && $request->has('status') && (int) $request->input('status') !== 0) {
            return PaymentResult::failed('پرداخت در صفحه بانک انجام نشد.');
        }
        $token = $this->authority($payment);
        $xml = Soap::call(self::BASE.'Confirm/ConfirmService.asmx', 'ConfirmPayment', ['requestData' => ['LoginAccount' => $this->config('pin'), 'Token' => $token]], self::NS.'Confirm/ConfirmService');
        $status = Soap::value($xml, 'Status');
        $rrn = (string) Soap::value($xml, 'RRN');
        // -1533 یعنی قبلاً تأیید شده است
        if (($status === '0' && (int) $rrn > 0) || $status === '-1533') {
            return PaymentResult::paid($rrn !== '' ? $rrn : $token, $token, Soap::value($xml, 'CardNumberMasked'));
        }

        return PaymentResult::pending('پرداخت هنوز در بانک پارسیان تأیید نشده است.');
    }
}
