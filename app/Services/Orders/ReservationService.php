<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use App\Services\Notify\Notifier;
use App\Services\Notify\ServiceDelivery;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Support\Screen;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * رزرو سرویس بعد از پایان سرویس دیگر همان مشتری.
 *
 * مشتری همان لحظه پول را می‌دهد. تا وقتی سرویس قبلی تمام نشده، هیچ سرویسی ساخته نمی‌شود و
 * اگر تا آن زمان لغو کند، مبلغ کامل برمی‌گردد. اگر در زمان فعال شدن سرور آماده نبود،
 * سرویس بعدی هر دقیقه دوباره تلاش می‌شود و مشتری حداکثر دو بار یادآوری می‌گیرد.
 */
final class ReservationService
{
    /** حداقل فاصله بین دو یادآوری به یک مشتری */
    private const REMIND_EVERY_HOURS = 12;

    private const MAX_REMINDERS = 2;

    /** ثبت سفارش رزرو. سرویس‌ها با app() گرفته می‌شوند چون OrderService خودش به این سرویس وابسته است. */
    public function book(User $user, Product $product, Service $after): Order
    {
        if ($after->user_id !== $user->id || $after->status === ServiceStatus::Deleted) {
            throw new ShopException('رزرو فقط برای سرویس‌های خود شما ممکن است.');
        }
        if ($product->type === 'test') {
            throw new ShopException('سرویس تست قابل رزرو نیست.');
        }

        return app(OrderService::class)->buy($user, $product, ['reserve_after' => $after->id]);
    }

    /** وقتی سفارش رزرو پرداخت و انجام شد، فقط رکورد رزرو ساخته می‌شود؛ سرویس بعداً ساخته می‌شود. */
    public function create(Order $order): Reservation
    {
        return Reservation::query()->create([
            'bot_id' => $order->bot_id, 'user_id' => $order->user_id, 'order_id' => $order->id,
            'product_id' => $order->product_id, 'after_service_id' => (int) $order->input('reserve_after'),
            'status' => Reservation::WAITING,
        ]);
    }

    /** رزرو دستی ادمین از پنل وب؛ بدون هزینه. */
    public function reserveForAdmin(Service $after, Product $product): Reservation
    {
        $user = $after->user;
        $order = Order::query()->create([
            'bot_id' => $user->bot_id, 'user_id' => $user->id, 'product_id' => $product->id, 'service_id' => null,
            'reseller_id' => $user->bot->reseller_id, 'type' => OrderType::New, 'status' => OrderStatus::Completed,
            'quantity' => 1, 'subtotal' => 0, 'discount' => 0, 'total' => 0, 'cost' => 0, 'coupon_id' => null,
            'payload' => ['reserve_after' => $after->id, 'by_admin' => true], 'lines' => [],
            'paid_at' => now(), 'completed_at' => now(), 'expires_at' => null,
        ]);

        return $this->create($order);
    }

    /** سفارش‌های رزروی که وقتشان رسیده را فعال می‌کند؛ عدد یعنی چند سرویس فعال شد. */
    public function run(): int
    {
        $done = 0;
        Reservation::query()->where('status', Reservation::WAITING)->orderBy('id')->limit(100)->get()
            ->each(function (Reservation $r) use (&$done): void {
                if ($this->due($r) && $this->activate($r)) {
                    $done++;
                }
            });

        return $done;
    }

    /** لغو رزرو و بازگشت کامل مبلغ؛ فقط قبل از ساخته شدن سرویس. */
    public function cancel(Reservation $reservation): void
    {
        DB::transaction(function () use ($reservation): void {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Reservation::WAITING) {
                throw new ShopException('این رزرو دیگر قابل لغو نیست.');
            }
            app(OrderService::class)->refund($locked->order ?? throw new ShopException('سفارش این رزرو وجود ندارد.'), 'لغو رزرو');
            $locked->update(['status' => Reservation::CANCELLED]);
        });
        $reservation->refresh();
    }

    private function due(Reservation $r): bool
    {
        $after = $r->afterService;
        if ($after === null || $after->trashed() || $after->status === ServiceStatus::Deleted) {
            return true;
        }

        return $after->status === ServiceStatus::Expired || ($after->expires_at !== null && $after->expires_at->lte(now()));
    }

    private function activate(Reservation $r): bool
    {
        $order = $r->order ?? throw new ShopException('سفارش این رزرو وجود ندارد.');
        try {
            $services = app(ServiceManager::class)->provision($order);
        } catch (Throwable $e) {
            $this->failed($r, $e);

            return false;
        }

        $first = $services[0] ?? throw new ShopException('سرویسی برای این رزرو ساخته نشد.');
        $r->update(['status' => Reservation::ACTIVE, 'service_id' => $first->id, 'activated_at' => now(), 'last_error' => null]);
        $order->update(['service_id' => $first->id]);

        $user = $this->owner($r);
        app(Notifier::class)->user($user, fn (): Screen => Screen::make(bt('reservation.activated', ['name' => $first->name])));
        app(ServiceDelivery::class)->deliver($user, $services);

        return true;
    }

    private function owner(Reservation $r): User
    {
        $user = $r->user ?? throw new ShopException('کاربر این رزرو وجود ندارد.');

        return $user->loadMissing('bot');
    }

    private function failed(Reservation $r, Throwable $e): void
    {
        $r->update(['attempts' => $r->attempts + 1, 'last_error' => Str::limit($e->getMessage(), 480)]);
        $recently = $r->last_reminded_at !== null && $r->last_reminded_at->gt(now()->subHours(self::REMIND_EVERY_HOURS));
        if ($r->reminders >= self::MAX_REMINDERS || $recently) {
            return;
        }
        $name = $r->product !== null ? $r->product->name : '';
        app(Notifier::class)->user($this->owner($r), fn (): Screen => Screen::make(bt('reservation.waiting', ['name' => $name])));
        $r->update(['reminders' => $r->reminders + 1, 'last_reminded_at' => now()]);
    }
}
