<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TxType;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\WalletTransaction;

/** پورسانت معرف و نماینده بالادست؛ فقط بعد از تحویل موفق سفارش پرداخت می‌شود. */
final class ReferralService
{
    public function __construct(private readonly WalletService $wallet) {}

    public function reward(Order $order): void
    {
        $this->rewardParentReseller($order);
        $user = $order->user;
        $referrer = $user->referrer;
        if ($order->total < 1 || $order->type === OrderType::GiftCard || $referrer === null || ! $referrer->is_active || ! setting('referral.enabled', true, $order->bot_id)) {
            return;
        }
        $previous = Order::query()->where('user_id', $user->id)->where('status', OrderStatus::Completed)->where('total', '>', 0)->where('id', '<', $order->id)->exists();
        if (! $previous && ($bonus = (int) setting('referral.join_bonus', 0, $order->bot_id)) > 0) {
            $this->wallet->apply($referrer, TxType::Commission, $bonus, 'هدیه دعوت '.$user->displayName(), "ref-join:{$user->id}", $user);
        }
        if ($previous && setting('referral.first_only', false, $order->bot_id)) {
            return;
        }
        $commission = intdiv($order->total * min(100, max(0, (int) setting('referral.percent', 10, $order->bot_id))), 100);
        if ($commission > 0) {
            $this->wallet->apply($referrer, TxType::Commission, $commission, 'پورسانت خرید '.$user->displayName(), "ref:{$order->id}", $order);
        }
    }

    public function reverse(Order $order): void
    {
        foreach (["ref:{$order->id}", "ref-parent:{$order->id}"] as $key) {
            $given = WalletTransaction::query()->with('user')->where('idempotency_key', $key)->first();
            if ($given !== null && $given->user !== null && $given->user->balance >= $given->amount) {
                $this->wallet->apply($given->user, TxType::Commission, -$given->amount, "برگشت پورسانت سفارش {$order->code}", $key.':reverse', $order);
            }
        }
    }

    private function rewardParentReseller(Order $order): void
    {
        if ($order->reseller_id === null) {
            return;
        }
        $parent = Reseller::query()->with('parent.tier', 'parent.user')->find($order->reseller_id)?->parent;
        $percent = (float) $parent?->tier?->commission_percent;
        $amount = (int) floor($order->cost * $percent / 100);
        if ($parent !== null && $parent->is_active && $amount > 0) {
            $this->wallet->apply($parent->user, TxType::Commission, $amount, "پورسانت فروش زیرنماینده، سفارش {$order->code}", "ref-parent:{$order->id}", $order);
        }
    }
}
