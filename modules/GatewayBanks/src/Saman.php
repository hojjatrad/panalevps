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

/** پرداخت الکترونیک سامان. */
final class Saman extends Gateway
{
    public static function key(): string
    {
        return 'saman';
    }

    public static function label(): string
    {
        return 'سامان (سپ)';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::text('terminal_id', 'شماره ترمینال')->required()->ltr()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://sep.shaparak.ir/onlinepg/onlinepg', ['action' => 'token', 'TerminalId' => $this->config('terminal_id'), 'Amount' => $payment->payable_rial, 'ResNum' => $payment->uuid, 'RedirectUrl' => $payment->callbackUrl(), 'CellNumber' => $this->mobile($payment)]);
        if ((int) ($result['status'] ?? 0) !== 1 || empty($result['token'])) {
            throw new GatewayException('درگاه سامان درخواست را نپذیرفت. شماره ترمینال و آی‌پی سرور را بررسی کنید.', 'sep '.($result['errorCode'] ?? '').' '.($result['errorDesc'] ?? ''));
        }

        return PaymentStart::form('https://sep.shaparak.ir/OnlinePG/OnlinePG', ['Token' => $this->remember($payment, $result['token']), 'GetMethod' => '']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        if ($request !== null && $request->filled('Status')) {
            if ((int) $request->input('Status') !== 2) {
                return PaymentResult::failed('پرداخت در صفحه بانک انجام نشد.');
            }
            if ((string) $request->input('ResNum') !== $payment->uuid) {
                throw new GatewayException('پاسخ بانک با این پرداخت یکی نیست.', 'sep resnum mismatch');
            }
            $payment->remember(['sep_ref' => (string) $request->input('RefNum')]);
        }
        $reference = (string) ($payment->meta['sep_ref'] ?? '');
        if ($reference === '') {
            return PaymentResult::pending('هنوز بازگشتی از بانک ثبت نشده است.');
        }
        $result = $this->post('https://sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction', ['RefNum' => $reference, 'TerminalNumber' => $this->config('terminal_id')]);
        $detail = (array) ($result['TransactionDetail'] ?? []);
        if (! in_array((int) ($result['ResultCode'] ?? -1), [0, 2], true) || $detail === []) { // ۲: قبلاً تأیید شده
            return PaymentResult::pending('پرداخت هنوز در بانک سامان تأیید نشده است.');
        }
        $this->assertAmount($payment, $detail['AffectiveAmount'] ?? $detail['OrginalAmount'] ?? null);

        // RefNum یکتاست و در ستون txid ذخیره می‌شود؛ یک رسید بانکی برای دو پرداخت پذیرفته نمی‌شود
        return PaymentResult::paid((string) ($detail['RRN'] ?? $reference), $reference, $detail['MaskedPan'] ?? null);
    }
}
