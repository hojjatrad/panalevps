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

/** به‌پرداخت ملت. تأیید و واریز هر دو باید انجام شود وگرنه بانک پول را برمی‌گرداند. */
final class Mellat extends Gateway
{
    public static function key(): string
    {
        return 'mellat';
    }

    public static function label(): string
    {
        return 'به‌پرداخت ملت';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::text('terminal_id', 'شماره ترمینال')->required()->ltr(), Field::text('username', 'نام کاربری')->required()->ltr(), Field::secret('password', 'رمز')->required()];
    }

    private const URL = 'https://bpm.shaparak.ir/pgwchannel/services/pgw';

    private const NS = 'http://interfaces.core.sw.bps.com/';

    public function start(Payment $payment): PaymentStart
    {
        $now = now((string) config('platform.display_timezone'));
        $answer = $this->call('bpPayRequest', ['orderId' => $this->orderNumber($payment), 'amount' => $payment->payable_rial, 'localDate' => $now->format('Ymd'), 'localTime' => $now->format('His'), 'additionalData' => $this->description($payment), 'callBackUrl' => $payment->callbackUrl(), 'payerId' => 0]);
        [$code, $ref] = array_pad(explode(',', $answer, 2), 2, '');
        if ($code !== '0') {
            throw new GatewayException(match ($code) {
                '21' => 'اطلاعات پذیرنده ملت معتبر نیست.', '25' => 'مبلغ برای درگاه ملت معتبر نیست.', '41' => 'شماره درخواست ملت تکراری است.', '421' => 'آی‌پی سرور در درگاه ملت ثبت نشده است.', default => 'درگاه ملت درخواست را نپذیرفت.',
            }, 'mellat '.$answer);
        }
        $this->remember($payment, $ref);

        return PaymentStart::form('https://bpm.shaparak.ir/pgwchannel/startpay.mellat', array_filter(['RefId' => $ref, 'MobileNo' => $this->mobile($payment)]));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        if ($request !== null && $request->filled('ResCode')) {
            if ((string) $request->input('ResCode') !== '0') {
                return PaymentResult::failed('پرداخت در صفحه بانک انجام نشد.');
            }
            // پاسخ بانک باید مربوط به همین سفارش باشد
            if ((string) $request->input('SaleOrderId') !== $this->orderNumber($payment) || (string) $request->input('RefId') !== $this->authority($payment)) {
                throw new GatewayException('پاسخ بانک با این پرداخت یکی نیست.', 'mellat order mismatch');
            }
            $payment->remember(['mellat_ref' => (string) $request->input('SaleReferenceId'), 'mellat_card' => (string) $request->input('CardHolderPan')]);
        }
        $reference = (string) ($payment->meta['mellat_ref'] ?? '');
        if (! ctype_digit($reference)) {
            return PaymentResult::pending('هنوز بازگشتی از بانک ثبت نشده است.');
        }
        $data = ['orderId' => $this->orderNumber($payment), 'saleOrderId' => $this->orderNumber($payment), 'saleReferenceId' => $reference];
        $verified = $this->call('bpVerifyRequest', $data);
        if ($verified !== '0' && $verified !== '43') { // ۴۳: قبلاً تأیید شده
            return PaymentResult::pending('پرداخت هنوز در بانک ملت تأیید نشده است (کد '.$verified.').');
        }
        $settled = $this->call('bpSettleRequest', $data);
        if (! in_array($settled, ['0', '45'], true)) { // ۴۵: قبلاً واریز شده
            throw new GatewayException('بانک ملت تراکنش را نهایی نکرد؛ چند دقیقه دیگر دوباره بررسی کنید.', 'mellat settle '.$settled);
        }

        return PaymentResult::paid($reference, $reference, $payment->meta['mellat_card'] ?? null);
    }

    /** @param array<string,mixed> $params */
    private function call(string $method, array $params): string
    {
        $xml = Soap::call(self::URL, $method, ['terminalId' => $this->config('terminal_id'), 'userName' => $this->config('username'), 'userPassword' => $this->config('password'), ...$params], self::NS);

        return Soap::value($xml, 'return') ?? throw new GatewayException('بانک ملت پاسخ معتبری نداد.', 'mellat empty return');
    }
}
