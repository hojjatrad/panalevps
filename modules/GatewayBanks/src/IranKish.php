<?php

declare(strict_types=1);

namespace Modules\GatewayBanks;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** ایران‌کیش نسخه ۳. */
final class IranKish extends Gateway
{
    public static function key(): string
    {
        return 'irankish';
    }

    public static function label(): string
    {
        return 'ایران‌کیش';
    }

    public static function emoji(): string
    {
        return '🏦';
    }

    public static function fields(): array
    {
        return [Field::text('terminal_id', 'شماره ترمینال')->required()->ltr(), Field::text('acceptor_id', 'شماره پذیرنده')->required()->ltr(), Field::secret('password', 'رمز درگاه (Passphrase)')->required(), Field::textarea('public_key', 'کلید عمومی')->required()->ltr()->full()->rules('max:4000')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://ikc.shaparak.ir/api/v3/tokenization/make', ['request' => ['acceptorId' => $this->config('acceptor_id'), 'amount' => $payment->payable_rial, 'billInfo' => null, 'paymentId' => null, 'requestId' => substr($this->orderNumber($payment), -20), 'requestTimestamp' => time(), 'revertUri' => $payment->callbackUrl(), 'terminalId' => $this->config('terminal_id'), 'transactionType' => 'Purchase'], 'authenticationEnvelope' => $this->envelope($payment->payable_rial)]);
        if (($result['responseCode'] ?? '') !== '00') {
            throw new GatewayException('درگاه ایران‌کیش درخواست را نپذیرفت: '.mb_substr((string) ($result['description'] ?? ''), 0, 120), 'irankish '.($result['responseCode'] ?? ''));
        }

        return PaymentStart::form('https://ikc.shaparak.ir/iuiv3/IPG/Index/', ['tokenIdentity' => $this->remember($payment, data_get($result, 'result.token'))]);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        if ($request !== null && $request->filled('responseCode')) {
            if ((string) $request->input('responseCode') !== '00') {
                return PaymentResult::failed('پرداخت در صفحه بانک انجام نشد.');
            }
            if ((string) $request->input('token') !== $this->authority($payment)) {
                throw new GatewayException('پاسخ بانک با این پرداخت یکی نیست.', 'irankish token mismatch');
            }
            $payment->remember(['ik_rrn' => (string) $request->input('retrievalReferenceNumber'), 'ik_trace' => (string) $request->input('systemTraceAuditNumber'), 'ik_card' => (string) $request->input('maskedPan')]);
        }
        $rrn = (string) ($payment->meta['ik_rrn'] ?? '');
        if ($rrn === '') {
            return PaymentResult::pending('هنوز بازگشتی از بانک ثبت نشده است.');
        }
        $result = $this->post('https://ikc.shaparak.ir/api/v3/confirmation/purchase', ['terminalId' => $this->config('terminal_id'), 'retrievalReferenceNumber' => $rrn, 'systemTraceAuditNumber' => $payment->meta['ik_trace'] ?? '', 'tokenIdentity' => $this->authority($payment)]);
        if (($result['responseCode'] ?? '') !== '00' || ($result['status'] ?? true) === false) {
            return PaymentResult::pending('پرداخت هنوز در ایران‌کیش تأیید نشده است.');
        }
        if (isset($result['result']['amount'])) {
            $this->assertAmount($payment, $result['result']['amount']);
        }

        return PaymentResult::paid($rrn, $rrn, $payment->meta['ik_card'] ?? null);
    }

    /** سرور ایران‌کیش هنوز رمزنگاری قدیمی دارد و OpenSSL جدید با سطح امنیت پیش‌فرض آن را رد می‌کند؛ فقط برای همین آدرس سطح پایین می‌آید. */
    protected function http(): PendingRequest
    {
        return defined('CURLOPT_SSL_CIPHER_LIST') ? parent::http()->withOptions(['curl' => [CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1']]) : parent::http();
    }

    /**
     * پاکت احراز هویت طبق مستند ایران‌کیش: AES برای داده و RSA برای کلید.
     *
     * @return array{data:string, iv:string}
     */
    private function envelope(int $amount): array
    {
        $plain = @hex2bin($this->config('terminal_id').$this->config('password').str_pad((string) $amount, 12, '0', STR_PAD_LEFT).'00');
        $key = random_bytes(16);
        $iv = random_bytes(16);
        $cipher = $plain !== false ? openssl_encrypt($plain, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv) : false;
        $sealed = '';
        if ($cipher === false || ! @openssl_public_encrypt($key.hash('sha256', $cipher, true), $sealed, $this->config('public_key'))) {
            throw new GatewayException('رمز یا کلید عمومی ایران‌کیش معتبر نیست.', 'irankish envelope');
        }

        return ['data' => bin2hex($sealed), 'iv' => bin2hex($iv)];
    }
}
