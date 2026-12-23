<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Settings\Settings;
use App\Models\ExchangeRate;
use Illuminate\Support\Facades\Http;
use Throwable;

/** نرخ لحظه‌ای ارزها به تومان با چند منبع جایگزین. */
final class RateService
{
    /** نرخ با حاشیه سود. نرخ کهنه‌تر از ۶ ساعت استفاده نمی‌شود تا فروش با قیمت اشتباه انجام نشود. */
    public function toman(string $symbol): ?float
    {
        $symbol = strtoupper($symbol);
        // نرخ ارز همیشه سراسری است؛ اگر هر ربات نرخ خودش را داشت، نماینده می‌توانست هزینه عمده را با نرخ ساختگی کم کند
        $settings = app(Settings::class);
        $manual = (float) $settings->global('rates.usdt', 0);
        $margin = 1 + (float) $settings->global('rates.margin', 0) / 100;
        $rate = null;
        if ($settings->global('rates.mode', 'auto') === 'auto') {
            $row = ExchangeRate::query()->where('symbol', $symbol)->where('fetched_at', '>', now()->subHours(6))->first();
            $rate = $row !== null ? (float) $row->toman : null;
        }
        if ($rate === null && $symbol === 'USDT' && $manual > 0) {
            $rate = $manual;
        }
        if ($rate === null && $symbol !== 'USDT' && $manual > 0 && ($usd = $this->usdPrice($symbol)) !== null) {
            $rate = $usd * $manual;
        }

        return $rate !== null ? $rate * $margin : null;
    }

    /** @return array<string,float> نرخ‌های تازه دریافت‌شده */
    public function refresh(): array
    {
        $rates = [];
        $sources = [
            'nobitex' => function (): array {
                $out = [];
                foreach (['USDT', 'TRX', 'TON'] as $symbol) {
                    $json = Http::timeout(10)->get("https://api.nobitex.ir/v3/orderbook/{$symbol}IRT")->json();
                    if (($json['status'] ?? '') === 'ok' && (float) $json['lastTradePrice'] > 0) {
                        $out[$symbol] = (float) $json['lastTradePrice'] / 10; // ریال به تومان
                    }
                }

                return $out;
            },
            'wallex' => function (): array {
                $symbols = Http::timeout(10)->get('https://api.wallex.ir/v1/markets')->json('result.symbols') ?? [];
                $out = [];
                foreach (['USDT', 'TRX', 'TON'] as $symbol) {
                    $price = (float) ($symbols[$symbol.'TMN']['stats']['lastPrice'] ?? 0);
                    if ($price > 0) {
                        $out[$symbol] = $price;
                    }
                }

                return $out;
            },
        ];
        foreach ($sources as $name => $fetch) {
            try {
                foreach ($fetch() as $symbol => $toman) {
                    if (! isset($rates[$symbol]) && $this->plausible($symbol, $toman)) {
                        $rates[$symbol] = $toman;
                        ExchangeRate::query()->updateOrCreate(['symbol' => $symbol], ['toman' => $toman, 'source' => $name, 'fetched_at' => now()]);
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $rates;
    }

    /** جهش بیش از ۳۰٪ نسبت به آخرین نرخ مشکوک است و پذیرفته نمی‌شود، مگر نرخ قبلی کهنه باشد. */
    private function plausible(string $symbol, float $toman): bool
    {
        $last = ExchangeRate::query()->where('symbol', $symbol)->where('fetched_at', '>', now()->subHours(6))->first();

        return $last === null || abs($toman - $last->toman) / $last->toman < 0.3;
    }

    private function usdPrice(string $symbol): ?float
    {
        $usdt = ExchangeRate::query()->where('symbol', 'USDT')->first();
        $coin = ExchangeRate::query()->where('symbol', $symbol)->first();

        return $usdt !== null && $coin !== null && $usdt->toman > 0 ? $coin->toman / $usdt->toman : null;
    }
}
