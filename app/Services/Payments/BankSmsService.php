<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Core\Support\Fa;
use App\Models\BankSms;
use App\Models\Payment;
use App\Services\Orders\PaymentService;
use Illuminate\Database\UniqueConstraintViolationException;

/** پیامک واریز بانک: مبلغ و کارت از متن خوانده و با مبلغ یکتای پرداخت تطبیق داده می‌شود. */
final class BankSmsService
{
    public function __construct(private readonly PaymentService $payments) {}

    public function receive(string $body, ?string $sender = null, ?string $sentAt = null): ?Payment
    {
        $body = trim($body);
        $deposit = $this->parse($body);
        try {
            // برنامه انتقال پیامک ممکن است یک پیامک را دو بار بفرستد
            $sms = BankSms::query()->create(['hash' => hash('sha256', $body.'|'.$sentAt), 'sender' => mb_substr((string) $sender, 0, 40), 'body' => mb_substr($body, 0, 1000), 'amount_rial' => $deposit['rial'] ?? null]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
        if ($deposit === null) {
            return null; // برداشت، رمز پویا یا پیام تبلیغاتی
        }
        $payment = $this->payments->matchDeposit($deposit['rial'], $deposit['card']);
        if ($payment !== null) {
            $sms->update(['payment_id' => $payment->id]);
        }

        return $payment;
    }

    /** @return array{rial:int, card:?string}|null فقط واریز */
    public function parse(string $text): ?array
    {
        $text = Fa::normalize(Fa::en($text));
        if (preg_match('/رمز|برداشت|خرید|انتقال\s*از|کسر|بدهکار/u', $text) === 1 && preg_match('/واریز|\+\s*\d|\d\s*\+/u', $text) !== 1) {
            return null;
        }
        $amount = null;
        // «واریز: 1,000,370»، «واریز مبلغ 1,000,370 ریال»، «مبلغ: 1,000,370+» و «+1,000,370»
        foreach (['/واریز[^\d\n\r]{0,25}([\d,٬.]{4,})/u', '/([\d,٬.]{4,})\s*\+/u', '/\+\s*([\d,٬.]{4,})/u', '/(?:مبلغ|بستانکار)[^\d\n\r]{0,12}([\d,٬.]{4,})/u'] as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                $amount = (int) preg_replace('/\D/', '', $m[1]);
                break;
            }
        }
        if ($amount === null || $amount < 1000) {
            return null;
        }
        if (preg_match('/[\d,٬.]{4,}\s*\+?\s*تومان/u', $text) === 1) {
            $amount *= 10;
        }
        // چهار رقم آخر کارت، اگر در پیامک آمده باشد؛ شماره شاید ستاره‌دار (6037-99**-****-7893) باشد
        $card = preg_match('/کارت[^\d*\n]{0,12}([\d*xX\- ]{4,25})/u', $text, $m) === 1 && preg_match('/(\d{4})\D*$/', $m[1], $last) === 1 ? $last[1] : null;

        return ['rial' => $amount, 'card' => $card];
    }
}
