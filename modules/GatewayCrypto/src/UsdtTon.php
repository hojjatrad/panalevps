<?php

declare(strict_types=1);

namespace Modules\GatewayCrypto;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;

/** USDT روی TON با مبلغ یکتا. */
final class UsdtTon extends ChainGateway
{
    public static function key(): string
    {
        return 'usdt_ton';
    }

    public static function label(): string
    {
        return 'تتر روی TON';
    }

    public static function fields(): array
    {
        return [Field::secret('api_key', 'کلید toncenter')->help('اختیاری؛ از ربات @tonapibot رایگان گرفته می‌شود.')];
    }

    protected function network(): string
    {
        return 'usdt_ton';
    }

    protected function symbol(): string
    {
        return 'USDT';
    }

    protected function networkLabel(): string
    {
        return 'TON (Jetton)';
    }

    /** قرارداد رسمی USDT روی TON */
    private const MASTER = 'EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs';

    protected function transfers(Payment $payment, string $address): iterable
    {
        $key = $this->config('api_key');
        $response = $this->http()->withHeaders($key !== '' ? ['X-API-Key' => $key] : [])->get('https://toncenter.com/api/v3/jetton/transfers', ['owner_address' => $address, 'direction' => 'in', 'jetton_master' => self::MASTER, 'start_utime' => ($payment->created_at?->getTimestamp() ?? time()) - 120, 'limit' => 100, 'sort' => 'desc']);
        if (! $response->successful()) {
            throw new GatewayException('شبکه TON الان قابل بررسی نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'toncenter '.$response->status());
        }
        foreach ((array) $response->json('jetton_transfers') as $row) {
            if (empty($row['transaction_aborted'])) {
                yield ['txid' => (string) ($row['transaction_hash'] ?? ''), 'amount' => (float) ($row['amount'] ?? 0) / 1e6, 'time' => (int) ($row['transaction_now'] ?? 0), 'memo' => null];
            }
        }
    }
}
