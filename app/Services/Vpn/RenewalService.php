<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Service;
use App\Services\Notify\Notifier;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Database\Eloquent\Builder;

/** تمدید خودکار از کیف پول: یک روز مانده به پایان یا وقتی حجم تمام شده است. */
final class RenewalService
{
    public function __construct(private readonly OrderService $orders, private readonly PricingService $pricing, private readonly Notifier $notify) {}

    public function run(): int
    {
        $done = 0;
        $query = Service::query()->with('user.bot', 'product', 'server')->where('auto_renew', true)->where('is_test', false)->where('disabled_by', null)
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('status', ServiceStatus::Active)->where('expires_at', '<=', now()->addDay()))->orWhere('status', ServiceStatus::Limited)->orWhere(fn (Builder $q) => $q->where('status', ServiceStatus::Expired)->where('expires_at', '>', now()->subDays(2))));
        foreach ($query->lazyById(100) as $service) {
            if ($service->user->trashed() || $service->user->bot->trashed() || ! $service->user->is_active || ! setting('services.auto_renew', true, $service->bot_id)) {
                continue;
            }
            // تلاش ناموفق تا شش ساعت تکرار نمی‌شود تا پول کاربر مدام جابه‌جا نشود
            if ((int) ($service->meta['auto_try'] ?? 0) > time() - 21600) {
                continue;
            }
            $service->update(['meta' => [...($service->meta ?? []), 'auto_try' => time()]]);
            $done += $this->renew($service) ? 1 : 0;
        }

        return $done;
    }

    private function renew(Service $service): bool
    {
        $user = $service->user;
        try {
            if ($service->product === null) {
                throw new ShopException('پلن این سرویس دیگر وجود ندارد.');
            }
            // پیش از ساخت سفارش موجودی بررسی می‌شود تا فاکتور بی‌استفاده ساخته نشود
            $input = $service->product->type === 'custom' ? ['gb' => max(1, round($service->volume_bytes / 1024 ** 3)), 'days' => max(1, $service->days)] : [];
            $total = $this->pricing->product($user, $service->product, $input)->total;
            if ($user->spendable() < $total) {
                throw new ShopException('موجودی کیف پول کافی نیست (کسری '.Fa::money($total - $user->spendable()).').');
            }
            $order = $this->notify->quietly($user, fn () => $this->orders->pay($this->orders->renew($user, $service)->load('user.bot')))->refresh();
            if (in_array($order->status, [OrderStatus::Failed, OrderStatus::Refunded], true)) {
                return false; // پیام شکست و بازگشت پول را خود سفارش فرستاده است
            }
            $this->notify->user($user, fn (): Screen => Screen::make(bt('notice.auto_renewed', ['name' => $service->name, 'amount' => Fa::money($order->total), 'balance' => Fa::money((int) $user->fresh()?->balance)]))->row(Btn::cb(bt('delivery.manage'), 'sv:'.$service->id)));

            return true;
        } catch (ShopException $e) {
            if (! in_array('auto_failed', $service->notices ?? [], true)) {
                $service->update(['notices' => [...($service->notices ?? []), 'auto_failed']]);
                $this->notify->user($user, fn (): Screen => Screen::make(bt('notice.auto_failed', ['name' => $service->name, 'reason' => $e->getMessage()]))->row(Btn::cb(bt('wallet.top_up'), 'wt', 'success'), Btn::cb(bt('service.renew'), 'sr:'.$service->id)));
            }

            return false;
        }
    }
}
