<?php

declare(strict_types=1);

namespace Modules\GatewayCrypto;

use App\Models\Payment;
use App\Panel\Field;
use App\Payments\GatewayException;

/** USDT BEP20؛ کاربر TXID می‌فرستد و رسید تراکنش مستقیم از شبکه بررسی می‌شود. */
final class UsdtBep20 extends ChainGateway
{
    public static function key(): string
    {
        return 'usdt_bep20';
    }

    public static function label(): string
    {
        return 'تتر روی BNB (BEP20)';
    }

    public static function fields(): array
    {
        return [Field::text('rpc', 'آدرس RPC')->ltr()->default('https://bsc-dataseed.binance.org')->rules('url')->help('نود عمومی کافی است.'), Field::number('confirmations', 'تعداد تأیید لازم')->default(12)->rules('min:1', 'max:200')];
    }

    protected function network(): string
    {
        return 'bep20';
    }

    protected function symbol(): string
    {
        return 'USDT';
    }

    protected function networkLabel(): string
    {
        return 'BNB Smart Chain (BEP20)';
    }

    /** قرارداد Binance-Peg USDT */
    private const CONTRACT = '0x55d398326f99059ff775485246999027b3197955';

    /** امضای رویداد Transfer(address,address,uint256) */
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    protected function asksTxid(): bool
    {
        return true;
    }

    public function canPoll(): bool
    {
        return true;
    }

    /** رسید تراکنش از خود شبکه خوانده می‌شود؛ به سایت واسط نیازی نیست. */
    protected function transfers(Payment $payment, string $address): iterable
    {
        $txid = strtolower((string) ($payment->meta['user_txid'] ?? ''));
        if (preg_match('/^(0x)?[0-9a-f]{64}$/', $txid) !== 1) {
            return;
        }
        $txid = str_starts_with($txid, '0x') ? $txid : '0x'.$txid;
        $receipt = (array) $this->rpc('eth_getTransactionReceipt', [$txid]);
        if (($receipt['status'] ?? '') !== '0x1' || empty($receipt['blockNumber'])) {
            return;
        }
        $latest = hexdec((string) $this->rpc('eth_blockNumber', []));
        if ($latest - hexdec((string) $receipt['blockNumber']) < max(1, (int) $this->config('confirmations', '12'))) {
            return;
        }
        $block = (array) $this->rpc('eth_getBlockByNumber', [$receipt['blockNumber'], false]);
        foreach ((array) ($receipt['logs'] ?? []) as $log) {
            $topics = (array) ($log['topics'] ?? []);
            if (strtolower((string) ($log['address'] ?? '')) === self::CONTRACT && ($topics[0] ?? '') === self::TRANSFER && strtolower('0x'.substr((string) ($topics[2] ?? ''), -40)) === strtolower($address)) {
                yield ['txid' => $txid, 'amount' => self::units((string) $log['data']), 'time' => (int) hexdec((string) ($block['timestamp'] ?? '0x0')), 'memo' => null];
            }
        }
    }

    /** عدد ۲۵۶ بیتی با ۱۸ رقم اعشار؛ hexdec دقت لازم را ندارد. */
    private static function units(string $hex): float
    {
        $value = '0';
        foreach (str_split(ltrim(substr($hex, 2), '0') ?: '0') as $digit) {
            $value = bcadd(bcmul($value, '16'), (string) (int) hexdec($digit));
        }

        return (float) bcdiv($value, bcpow('10', '18'), 8);
    }

    /** @param list<mixed> $params */
    private function rpc(string $method, array $params): mixed
    {
        $result = $this->post($this->config('rpc', 'https://bsc-dataseed.binance.org'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        if (isset($result['error'])) {
            throw new GatewayException('شبکه BNB الان قابل بررسی نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'bsc '.json_encode($result['error']));
        }

        return $result['result'] ?? null;
    }
}
