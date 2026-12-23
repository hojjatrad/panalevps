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
use Illuminate\Support\Facades\Cache;

/** جیبیت نسخه ۳. */
final class Jibit extends Gateway
{
    public static function key(): string
    {
        return 'jibit';
    }

    public static function label(): string
    {
        return 'جیبیت';
    }

    public static function emoji(): string
    {
        return '🟠';
    }

    public static function fields(): array
    {
        return [Field::text('api_key', 'کلید API')->required()->ltr(), Field::secret('secret_key', 'کلید مخفی')->required()];
    }

    private const BASE = 'https://napi.jibit.ir/ppg/v3';

    public function start(Payment $payment): PaymentStart
    {
        $result = $this->post(self::BASE.'/purchases', ['amount' => $payment->payable_rial, 'currency' => 'IRR', 'callbackUrl' => $payment->callbackUrl(), 'clientReferenceNumber' => $payment->uuid, 'userIdentifier' => (string) $payment->user_id, 'payerMobileNumber' => $this->mobile($payment), 'description' => $this->description($payment)], $this->headers());
        if (empty($result['pspSwitchingUrl'])) {
            throw new GatewayException('جیبیت درخواست را نپذیرفت.', 'jibit '.json_encode($result['errors'] ?? $result, JSON_UNESCAPED_UNICODE));
        }
        $this->remember($payment, $result['purchaseIdStr'] ?? $result['purchaseId'] ?? null);

        return PaymentStart::redirect((string) $result['pspSwitchingUrl']);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $id = $this->authority($payment);
        $result = $this->json(fn () => $this->http()->withHeaders($this->headers())->get(self::BASE.'/purchases/'.rawurlencode($id).'/verify'));

        return in_array($result['status'] ?? '', ['SUCCESSFUL', 'ALREADY_VERIFIED'], true) ? PaymentResult::paid($id, $id) : PaymentResult::pending('پرداخت هنوز در جیبیت تأیید نشده است.');
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        $token = Cache::remember('jibit:'.sha1($this->config('api_key').$this->config('secret_key')), 3600, function (): string {
            $result = $this->post(self::BASE.'/tokens', ['apiKey' => $this->config('api_key'), 'secretKey' => $this->config('secret_key')]);

            return (string) ($result['accessToken'] ?? throw new GatewayException('ورود به جیبیت ناموفق بود. کلیدها را بررسی کنید.', 'jibit token'));
        });

        return ['Authorization' => 'Bearer '.$token];
    }
}
