<?php

declare(strict_types=1);

namespace Modules\GatewayCrypto;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;

/** TON با توضیح (Memo) یکتا. */
final class Ton extends ChainGateway
{
    public static function key(): string
    {
        return 'ton';
    }

    public static function label(): string
    {
        return 'تون (TON)';
    }

    public static function fields(): array
    {
        return [Field::secret('api_key', 'کلید toncenter')->help('اختیاری؛ از ربات @tonapibot رایگان گرفته می‌شود.')];
    }

    protected function network(): string
    {
        return 'ton';
    }

    protected function symbol(): string
    {
        return 'TON';
    }

    protected function networkLabel(): string
    {
        return 'TON';
    }

    protected function usesMemo(): bool
    {
        return true;
    }

    protected function transfers(Payment $payment, string $address): iterable
    {
        $key = $this->config('api_key');
        $response = $this->http()->withHeaders($key !== '' ? ['X-API-Key' => $key] : [])->get('https://toncenter.com/api/v2/getTransactions', ['address' => $address, 'limit' => 60]);
        if (! $response->successful() || $response->json('ok') !== true) {
            throw new GatewayException('شبکه TON الان قابل بررسی نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'toncenter '.$response->status());
        }
        foreach ((array) $response->json('result') as $row) {
            $in = (array) ($row['in_msg'] ?? []);
            if ((int) ($in['value'] ?? 0) > 0) {
                yield ['txid' => (string) ($row['transaction_id']['hash'] ?? ''), 'amount' => (float) $in['value'] / 1e9, 'time' => (int) ($row['utime'] ?? 0), 'memo' => isset($in['message']) ? (string) $in['message'] : null];
            }
        }
    }
}
