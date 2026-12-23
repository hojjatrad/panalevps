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

/** وندار نسخه ۳. */
final class Vandar extends Gateway
{
    public static function key(): string
    {
        return 'vandar';
    }

    public static function label(): string
    {
        return 'وندار';
    }

    public static function emoji(): string
    {
        return '🔷';
    }

    public static function fields(): array
    {
        return [Field::text('api_key', 'کلید API')->required()->ltr()];
    }

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post('https://ipg.vandar.io/api/v3/send', ['api_key' => $this->config('api_key'), 'amount' => $payment->payable_rial, 'callback_url' => $payment->callbackUrl(), 'mobile_number' => $this->mobile($payment), 'factorNumber' => (string) $payment->id, 'description' => $this->description($payment)]);
        if ((int) ($result['status'] ?? 0) !== 1) {
            throw new GatewayException('وندار درخواست را نپذیرفت. کلید API و دامنه را بررسی کنید.', 'vandar '.json_encode($result['errors'] ?? $result, JSON_UNESCAPED_UNICODE));
        }

        return PaymentStart::redirect('https://ipg.vandar.io/v3/'.$this->remember($payment, $result['token'] ?? null));
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $result = $this->post('https://ipg.vandar.io/api/v3/verify', ['api_key' => $this->config('api_key'), 'token' => $this->authority($payment)]);
        if ((int) ($result['status'] ?? 0) !== 1) {
            return PaymentResult::pending('پرداخت هنوز در وندار تأیید نشده است.');
        }
        $this->assertAmount($payment, (int) (float) ($result['amount'] ?? 0));

        return PaymentResult::paid((string) ($result['transId'] ?? $this->authority($payment)), $this->authority($payment), $result['cardNumber'] ?? null);
    }
}
