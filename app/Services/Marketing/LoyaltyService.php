<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Core\Support\Fa;
use App\Enums\OrderType;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** امتیاز وفاداری: با هر خرید جمع می‌شود و به موجودی کیف پول تبدیل می‌شود. */
final class LoyaltyService
{
    public function __construct(private readonly WalletService $wallet) {}

    public function reward(Order $order): void
    {
        if (! setting('loyalty.enabled', false, $order->bot_id) || $order->total < 1 || $order->type === OrderType::GiftCard) {
            return;
        }
        $points = intdiv($order->total, max(1, (int) setting('loyalty.per', 10000, $order->bot_id)));
        if ($points > 0) {
            User::query()->whereKey($order->user_id)->increment('points', $points);
        }
    }

    /** با بازگشت وجه، امتیاز همان سفارش هم پس گرفته می‌شود. */
    public function reverse(Order $order): void
    {
        if ($order->completed_at === null || $order->total < 1 || $order->type === OrderType::GiftCard || ! setting('loyalty.enabled', false, $order->bot_id)) {
            return;
        }
        $points = intdiv($order->total, max(1, (int) setting('loyalty.per', 10000, $order->bot_id)));
        // اگر امتیاز را پیش‌تر خرج کرده باشد، موجودی امتیاز منفی نمی‌شود
        User::query()->whereKey($order->user_id)->where('points', '>=', $points)->decrement('points', $points) > 0 || User::query()->whereKey($order->user_id)->update(['points' => 0]);
    }

    public function value(int $points): int
    {
        return $points * max(0, (int) setting('loyalty.value', 200));
    }

    public function convert(User $user): int
    {
        $min = max(1, (int) setting('loyalty.min', 100));

        return DB::transaction(function () use ($user, $min): int {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $amount = $this->value($locked->points);
            if (! setting('loyalty.enabled', false) || $locked->points < $min || $amount < 1) {
                throw new ShopException('برای تبدیل حداقل '.Fa::digits($min).' امتیاز لازم است.');
            }
            $points = $locked->points;
            $locked->forceFill(['points' => 0])->saveQuietly();
            $this->wallet->apply($user, TxType::Gift, $amount, 'تبدیل '.Fa::digits($points).' امتیاز', 'points:'.$user->id.':'.Str::uuid());
            $user->points = 0;
            $user->syncOriginalAttribute('points');

            return $amount;
        });
    }
}
