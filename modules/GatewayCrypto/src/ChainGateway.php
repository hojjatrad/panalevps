<?php

declare(strict_types=1);

namespace Modules\GatewayCrypto;

use App\Models\CryptoWallet;
use App\Models\Payment;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use App\Services\RateService;
use Illuminate\Http\Request;

/**
 * پایه واریز مستقیم رمزارز. هر فاکتور مبلغ یکتا دارد، پس واریز بدون دخالت کاربر شناخته می‌شود.
 * تراکنش‌های بلاک‌چین برای همه قابل دیدن است؛ به همین خاطر TXID با مبلغ متفاوت خودکار پذیرفته نمی‌شود و به بررسی مدیر می‌رود.
 */
abstract class ChainGateway extends Gateway
{
    public static function group(): string
    {
        return 'رمزارز';
    }

    public static function emoji(): string
    {
        return '🪙';
    }

    /** شبکه در جدول کیف پول‌ها */
    abstract protected function network(): string;

    /** نماد برای نرخ و نمایش */
    abstract protected function symbol(): string;

    abstract protected function networkLabel(): string;

    /**
     * واریزهای تازه به این آدرس.
     *
     * @return iterable<array{txid:string, amount:float, time:int, memo:?string}>
     */
    abstract protected function transfers(Payment $payment, string $address): iterable;

    protected function usesMemo(): bool
    {
        return false;
    }

    protected function asksTxid(): bool
    {
        return false;
    }

    public function start(Payment $payment): PaymentStart
    {
        $wallets = CryptoWallet::query()->active()->where('network', $this->network())->orderBy('sort');
        $payment->user->bot->isReseller() ? $wallets->where('bot_id', $payment->user->bot_id) : $wallets->forBot($payment->user->bot_id);
        $wallet = $wallets->get()->shuffle()->first() ?? throw new GatewayException('کیف پول این شبکه هنوز تنظیم نشده است.', 'no wallet for '.$this->network());
        $rate = app(RateService::class)->toman($this->symbol()) ?? throw new GatewayException('نرخ ارز در دسترس نیست. چند دقیقه دیگر دوباره تلاش کنید.', 'no rate '.$this->symbol());
        $amount = $this->uniqueAmount($payment, $payment->payableToman() / $rate, $wallet->address);
        $memo = $this->usesMemo() ? 'P'.strtoupper(base_convert((string) $payment->id, 10, 36)).strtoupper(bin2hex(random_bytes(2))) : null;
        $payment->update(['currency' => $this->symbol(), 'crypto_amount' => $amount, 'rate' => $rate]);
        $payment->remember(['address' => $wallet->address, 'memo' => $memo]);

        return PaymentStart::crypto(['address' => $wallet->address, 'amount' => self::format($amount), 'currency' => $this->symbol(), 'network' => $this->networkLabel(), 'memo' => $memo, 'ask_txid' => $this->asksTxid(), 'qr' => $wallet->address]);
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        $address = (string) ($payment->meta['address'] ?? '');
        $memo = $payment->meta['memo'] ?? null;
        $claimed = self::hash((string) ($payment->meta['user_txid'] ?? ''));
        $expected = (float) $payment->crypto_amount;
        $since = ($payment->created_at?->getTimestamp() ?? time()) - 120;
        if ($address === '' || $expected <= 0) {
            return PaymentResult::pending();
        }
        foreach ($this->transfers($payment, $address) as $transfer) {
            if ($transfer['time'] < $since) {
                continue; // تراکنش قدیمی نمی‌تواند برای این فاکتور باشد
            }
            $isClaimed = $claimed !== '' && self::hash($transfer['txid']) === $claimed;
            $exact = abs($transfer['amount'] - $expected) < 0.0000015;
            $byMemo = $memo !== null && $transfer['memo'] !== null && strcasecmp(trim($transfer['memo']), $memo) === 0;
            if (($memo === null && $exact) || ($byMemo && $transfer['amount'] >= $expected - 0.0000015)) {
                return PaymentResult::paid($transfer['txid'], $transfer['txid']);
            }
            if ($isClaimed || $byMemo) {
                $payment->remember(['received' => $transfer['amount'], 'received_txid' => $transfer['txid']]);

                return PaymentResult::review('مبلغ دریافت‌شده ('.self::format($transfer['amount']).' '.$this->symbol().') با فاکتور یکی نیست. پرداخت برای بررسی پشتیبانی فرستاده شد.');
            }
        }

        return PaymentResult::pending($claimed !== '' ? 'تراکنش هنوز در شبکه تأیید نشده است. چند دقیقه دیگر دوباره بررسی کنید.' : 'واریز شما هنوز در شبکه دیده نشده است.');
    }

    /** مبلغ با رقم‌های آخر یکتا، تا دو فاکتور باز یک مبلغ نداشته باشند. */
    private function uniqueAmount(Payment $payment, float $base, string $address): float
    {
        $base = ceil($base * 100) / 100;
        for ($i = 0; $i < 80; $i++) {
            $amount = round($base + random_int(1, 99) / 10000 + ($i > 40 ? 0.01 : 0), 4);
            $busy = Payment::query()->where('gateway', static::key())->where('crypto_amount', $amount)->where('created_at', '>', now()->subDays(2))->whereKeyNot($payment->id)->where('meta->address', $address)->exists();
            if (! $busy) {
                return $amount;
            }
        }
        throw new GatewayException('پرداخت‌های همزمان زیاد است. چند دقیقه دیگر دوباره تلاش کنید.', 'no unique amount');
    }

    public static function format(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.');
    }

    private static function hash(string $txid): string
    {
        $txid = trim($txid);

        // هش TON هم به شکل hex و هم base64 نوشته می‌شود
        return preg_match('/^(0x)?[0-9a-f]{64}$/i', $txid) === 1 ? strtolower(preg_replace('/^0x/i', '', $txid) ?? '') : (strlen($raw = (string) base64_decode(strtr($txid, '-_', '+/'), true)) === 32 ? bin2hex($raw) : $txid);
    }
}
