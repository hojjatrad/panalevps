<?php

declare(strict_types=1);

namespace Modules\GatewayCrypto;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;

/** USDT TRC20 با TronGrid؛ فقط تراکنش‌های تأییدشده. */
final class UsdtTrc20 extends ChainGateway
{
    public static function key(): string
    {
        return 'usdt_trc20';
    }

    public static function label(): string
    {
        return 'تتر روی TRON (TRC20)';
    }

    public static function fields(): array
    {
        return [Field::secret('api_key', 'کلید TronGrid')->help('اختیاری؛ برای فروش زیاد از trongrid.io رایگان بگیرید تا درخواست‌ها محدود نشود.')];
    }

    protected function network(): string
    {
        return 'trc20';
    }

    protected function symbol(): string
    {
        return 'USDT';
    }

    protected function networkLabel(): string
    {
        return 'TRON (TRC20)';
    }

    /** قرارداد رسمی تتر روی TRON */
    private const CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    protected function transfers(Payment $payment, string $address): iterable
    {
        $key = $this->config('api_key');
        $response = $this->http()->withHeaders($key !== '' ? ['TRON-PRO-API-KEY' => $key] : [])->get('https://api.trongrid.io/v1/accounts/'.$address.'/transactions/trc20', [
            'only_to' => 'true', 'only_confirmed' => 'true', 'limit' => 100, 'contract_address' => self::CONTRACT, 'min_timestamp' => (($payment->created_at?->getTimestamp() ?? time()) - 120) * 1000,
        ]);
        if (! $response->successful()) {
            throw new GatewayException('شبکه TRON الان قابل بررسی نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'trongrid '.$response->status());
        }
        foreach ((array) $response->json('data') as $row) {
            // توکن جعلی با نام USDT قراردادش فرق دارد
            if (($row['token_info']['address'] ?? '') === self::CONTRACT && ($row['to'] ?? '') === $address && ($row['type'] ?? 'Transfer') === 'Transfer') {
                yield ['txid' => (string) $row['transaction_id'], 'amount' => (float) $row['value'] / 10 ** (int) ($row['token_info']['decimals'] ?? 6), 'time' => intdiv((int) $row['block_timestamp'], 1000), 'memo' => null];
            }
        }
    }
}
