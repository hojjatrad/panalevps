<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Models\Order;
use App\Models\Service;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Database\Eloquent\Builder;

/** یادآوری حجم، زمان و سبد رهاشده. هر یادآوری در هر دوره سرویس فقط یک بار فرستاده می‌شود. */
final class ReminderService
{
    public function __construct(private readonly Notifier $notify) {}

    /** @return int تعداد پیام */
    public function services(): int
    {
        $sent = 0;
        // شرط دقیق هر ربات در PHP بررسی می‌شود؛ این کوئری فقط سرویس‌های نزدیک به پایان را می‌آورد
        $query = Service::query()->with('user.bot')->where('status', ServiceStatus::Active)->where('is_test', false)
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('volume_bytes', '>', 0)->whereRaw('used_bytes * 2 >= volume_bytes'))->orWhereBetween('expires_at', [now(), now()->addDays(15)]));
        foreach ($query->lazyById(200) as $service) {
            $user = $service->user;
            if ($user->trashed() || $user->bot->trashed()) {
                continue;
            }
            $percent = max(50, min(100, (int) setting('notify.volume_percent', 80, $service->bot_id)));
            $days = max(1, min(15, (int) setting('notify.days_before', 3, $service->bot_id)));
            if ($service->volume_bytes > 0 && $service->usagePercent() >= $percent && $user->wantsNotice('volume') && $this->once($service, 'low_volume')) {
                $sent += (int) $this->notify->user($user, fn (): Screen => $this->buttons($service, Screen::make(bt('notice.low_volume', ['name' => $service->name, 'percent' => Fa::digits((int) $service->usagePercent()), 'left' => Fa::bytes((int) $service->remainingBytes())])), true));
            }
            if ($service->expires_at === null || $service->expires_at->isPast() || ! $user->wantsNotice('expiry')) {
                continue;
            }
            $hours = (int) now()->diffInHours($service->expires_at);
            // یک بار چند روز مانده و یک بار هم در روز آخر
            $kind = $hours <= 24 ? 'expiring_last' : ($hours <= $days * 24 ? 'expiring' : null);
            if ($kind === null || $service->auto_renew || ! $this->once($service, $kind)) {
                continue;
            }
            $sent += (int) $this->notify->user($user, fn (): Screen => $this->buttons($service, Screen::make(bt('notice.expiring', ['name' => $service->name, 'left' => $hours < 24 ? Fa::digits(max(1, $hours)).' ساعت' : Fa::days((int) ceil($hours / 24)), 'expire' => Jalali::format($service->expires_at)])), false));
        }

        return $sent;
    }

    public function abandoned(): int
    {
        $sent = 0;
        $orders = Order::query()->with('user.bot', 'product')->where('status', OrderStatus::Pending)->where('type', OrderType::New)->where('total', '>', 0)->whereBetween('created_at', [now()->subDay(), now()->subMinutes(5)])->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        foreach ($orders->lazyById(100) as $order) {
            $wait = (int) setting('notify.abandoned', 30, $order->bot_id);
            if ($wait < 1 || $order->user->trashed() || $order->input('reminded') || $order->created_at?->gt(now()->subMinutes($wait))) {
                continue;
            }
            // اگر بعد از این فاکتور خرید کرده یا فاکتور تازه‌تری دارد، یادآوری لازم نیست
            $newer = Order::query()->where('user_id', $order->user_id)->where('id', '>', $order->id)->exists();
            $order->update(['payload' => [...($order->payload ?? []), 'reminded' => true]]);
            if ($newer) {
                continue;
            }
            $sent += (int) $this->notify->user($order->user, fn (): Screen => Screen::make(bt('notice.abandoned', ['title' => $order->title(), 'amount' => Fa::money($order->total)]))->row(Btn::cb(bt('order.continue'), 'o:'.$order->id, 'success'))->row(Btn::cb(bt('ticket.open'), 't'), Btn::cb(bt('order.cancel'), 'ocx:'.$order->id)));
        }

        return $sent;
    }

    private function buttons(Service $service, Screen $screen, bool $volume): Screen
    {
        $gb = (int) ($service->product?->option('gb_price') ?: setting('services.gb_price', 0, $service->bot_id));

        return $screen->row(Btn::cb(bt('service.renew'), 'sr:'.$service->id, 'success'), $volume && $gb > 0 ? Btn::cb(bt('service.add_volume'), 'sg:'.$service->id) : null)->row(Btn::cb(bt('delivery.manage'), 'sv:'.$service->id));
    }

    /** ثبت پیش از ارسال؛ اگر کران دو بار همزمان اجرا شود پیام تکراری نمی‌رود. */
    private function once(Service $service, string $kind): bool
    {
        $notices = $service->notices ?? [];
        if (in_array($kind, $notices, true)) {
            return false;
        }
        $service->update(['notices' => [...$notices, $kind]]);

        return true;
    }
}
