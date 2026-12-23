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

/** سداد بانک ملی. */
final class Sadad extends Gateway
{
    public static function key(): string
    {
        return 'sadad';
    }

    public static function label(): string
    {
        return 'سداد (بانک ملی)';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::text('merchant_id', 'شماره پذیرنده')->required()->ltr(), Field::text('terminal_id', 'شماره ترمینال')->required()->ltr(), Field::secret('key', 'کلید تراکنش')->required()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $order = $this->orderNumber($payment);
        $result = $this->post('https://sadad.shaparak.ir/api/v0/Request/PaymentRequest', [
            'MerchantId' => $this->config('merchant_id'), 'TerminalId' => $this->config('terminal_id'), 'Amount' => $payment->payable_rial, 'OrderId' => (int) $order, 'LocalDateTime' => now('Asia/Tehran')->format('m/d/Y g:i:s a'), 'ReturnUrl' => $payment->callbackUrl(),
            'SignData' => $this->sign($this->config('terminal_id').';'.$order.';'.$payment->payable_rial), 'AdditionalData' => $this->description($payment), 'UserId' => $this->mobile($payment),
        ]);
        if ((int) ($result['ResCode'] ?? -1) !== 0 || empty($result['Token'])) {
            throw new GatewayException('درگاه سداد درخواست را نپذیرفت: '.mb_substr((string) ($result['Description'] ?? ''), 0, 120), 'sadad '.($result['ResCode'] ?? ''));
        }

        return PaymentStart::redirect('https://sadad.shaparak.ir/Purchase?Token='.rawurlencode($this->remember($payment, $result['Token'])));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        if ($request !== null && $request->filled('ResCode') && (int) $request->input('ResCode') !== 0) {
            return PaymentResult::failed('پرداخت در صفحه بانک انجام نشد.');
        }
        $token = $this->authority($payment);
        $result = $this->post('https://sadad.shaparak.ir/VPG/api/v0/Advice/Verify', ['Token' => $token, 'SignData' => $this->sign($token)]);
        if ((int) ($result['ResCode'] ?? -1) !== 0) {
            return PaymentResult::pending('پرداخت هنوز در سداد تأیید نشده است.');
        }
        $this->assertAmount($payment, $result['Amount'] ?? null);
        if ((string) ($result['OrderId'] ?? '') !== $this->orderNumber($payment)) {
            throw new GatewayException('پاسخ بانک با این پرداخت یکی نیست.', 'sadad order mismatch');
        }

        return PaymentResult::paid((string) ($result['RetrivalRefNo'] ?? $result['SystemTraceNo'] ?? ''), $token);
    }

    /** امضای 3DES طبق مستند سداد. */
    private function sign(string $text): string
    {
        $cipher = openssl_encrypt($text, 'DES-EDE3', (string) base64_decode($this->config('key')), OPENSSL_RAW_DATA);

        return $cipher !== false ? base64_encode($cipher) : throw new GatewayException('کلید تراکنش سداد معتبر نیست.', 'sadad key');
    }
}
