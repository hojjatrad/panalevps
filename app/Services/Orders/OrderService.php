<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Exceptions\InsufficientBalance;
use App\Exceptions\ShopException;
use App\Jobs\FulfilOrder;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Service;
use App\Models\User;
use App\Services\Marketing\GiftCardService;
use App\Services\ReferralService;
use App\Services\Vpn\ServiceManager;
use App\Services\WalletService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class OrderService
{
    public function __construct(private readonly WalletService $wallet, private readonly PricingService $pricing, private readonly ServiceManager $services, private readonly ReferralService $referral, private readonly GiftCardService $giftCards, private readonly Hooks $hooks) {}

    /** @param array<string,mixed> $input gb، days، quantity، coupon، location_id، server_id، name */
    public function buy(User $user, Product $product, array $input = []): Order
    {
        $this->assertCanBuy($user, $product, (int) ($input['quantity'] ?? 1));
        $quote = $this->pricing->product($user, $product, $input);

        return $this->create($user, OrderType::New, $quote, $input, $product);
    }

    /** @param array<string,mixed> $input */
    public function renew(User $user, Service $service, ?Product $product = null, array $input = []): Order
    {
        $product ??= $service->product;
        if ($product === null || $service->is_test || ! $product->isLive()) {
            throw new ShopException('برای تمدید این سرویس یک پلن فعال انتخاب کنید.');
        }
        if ($service->server?->driver === 'manual') {
            throw new ShopException('این سرویس قابل تمدید نیست؛ لطفاً سرویس جدید بخرید.');
        }
        if ($product->type === 'custom') {
            $input += ['gb' => max(1, round($service->volume_bytes / 1024 ** 3)), 'days' => max(1, $service->days)];
        }

        return $this->create($user, OrderType::Renew, $this->pricing->product($user, $product, ['quantity' => 1] + $input), $input, $product, $service);
    }

    public function addon(User $user, Service $service, string $kind, int $units, ?string $coupon = null): Order
    {
        if (($kind === 'volume' && $service->volume_bytes === 0) || ($kind === 'days' && $service->expires_at === null && $service->status->value !== 'on_hold')) {
            throw new ShopException('این سرویس نامحدود است و نیازی به افزایش ندارد.');
        }

        return $this->create($user, $kind === 'volume' ? OrderType::Volume : OrderType::Days, $this->pricing->addon($user, $kind, $units, $service->product, $coupon), ['units' => $units], $service->product, $service);
    }

    /** @param array<string,mixed> $input */
    public function create(User $user, OrderType $type, Quote $quote, array $input = [], ?Product $product = null, ?Service $service = null): Order
    {
        return Order::query()->create([
            'bot_id' => $user->bot_id, 'user_id' => $user->id, 'product_id' => $product?->id, 'service_id' => $service?->id, 'reseller_id' => $user->bot->reseller_id, 'type' => $type, 'status' => OrderStatus::Pending,
            'quantity' => max(1, (int) ($input['quantity'] ?? 1)), 'subtotal' => $quote->subtotal, 'discount' => $quote->discount, 'total' => $quote->total, 'cost' => $quote->cost, 'coupon_id' => $quote->coupon?->id,
            'payload' => $input, 'lines' => $quote->lines, 'expires_at' => now()->addMinutes(max(5, (int) setting('shop.order_ttl', 60, $user->bot_id))),
        ]);
    }

    /** کوپن را روی سفارش پرداخت‌نشده اعمال یا حذف می‌کند. */
    public function applyCoupon(Order $order, ?string $code): Order
    {
        $this->assertPending($order);
        if (! $order->type->acceptsCoupon()) {
            throw new ShopException('روی این سفارش کد تخفیف اعمال نمی‌شود.');
        }
        $input = [...($order->payload ?? []), 'coupon' => $code];
        $quote = match ($order->type) {
            OrderType::Volume, OrderType::Days => $this->pricing->addon($order->user, $order->type->value, (int) $order->input('units'), $order->product, $code),
            default => $this->pricing->product($order->user, $order->product ?? throw new ShopException('محصول این سفارش حذف شده است.'), $input),
        };
        $order->update(['subtotal' => $quote->subtotal, 'discount' => $quote->discount, 'total' => $quote->total, 'cost' => $quote->cost, 'coupon_id' => $quote->coupon?->id, 'lines' => $quote->lines, 'payload' => $input]);

        return $order;
    }

    /** مبلغی که پس از کم کردن موجودی کیف پول باید از درگاه پرداخت شود. */
    public function due(Order $order): int
    {
        return max(0, $order->total - $order->user->spendable());
    }

    /** پرداخت کامل از کیف پول و سپردن ساخت سرویس به صف. چند بار صدا زدن آن بی‌خطر است. */
    public function pay(Order $order): Order
    {
        $paid = DB::transaction(function () use ($order): bool {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== OrderStatus::Pending) {
                return false;
            }
            if ($locked->coupon_id !== null) {
                $coupon = Coupon::query()->withTrashed()->whereKey($locked->coupon_id)->lockForUpdate()->first();
                if ($coupon !== null && $coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
                    throw new ShopException('ظرفیت کد تخفیف تمام شده است. سفارش را بدون کد ثبت کنید.');
                }
                $coupon?->increment('used_count');
                CouponUsage::query()->create(['coupon_id' => $locked->coupon_id, 'user_id' => $locked->user_id, 'order_id' => $locked->id, 'amount' => $locked->discount, 'created_at' => now()]);
            }
            // سرویسی که بعد از ساخت فاکتور حذف شده، قابل تمدید نیست؛ پیش از کم کردن پول رد می‌شود
            if (! in_array($locked->type, [OrderType::New, OrderType::GiftCard], true) && Service::query()->whereKey($locked->service_id)->where('status', '!=', ServiceStatus::Deleted)->doesntExist()) {
                throw new ShopException('سرویس این سفارش دیگر وجود ندارد. لطفاً سرویس تازه بخرید.');
            }
            if ($locked->type === OrderType::New) {
                $product = Product::query()->withTrashed()->whereKey($locked->product_id)->lockForUpdate()->first();
                if ($product?->stock !== null && $product->stock < $locked->quantity) {
                    throw new ShopException('موجودی این محصول تمام شده است.');
                }
                if ($product?->stock !== null) {
                    $product->decrement('stock', $locked->quantity);
                }
                $product?->increment('sold_count', $locked->quantity);
            }
            if ($locked->total > 0) {
                $this->wallet->apply($locked->user, TxType::Purchase, -$locked->total, $locked->title(), "order:{$locked->id}", $locked);
            }
            $locked->update(['status' => OrderStatus::Paid, 'paid_at' => now(), 'expires_at' => null]);

            return true;
        });
        $order->refresh();
        if ($paid) {
            $this->hooks->fire('order.paid', $order);
            FulfilOrder::dispatch($order->id)->afterCommit();
        }

        return $order;
    }

    /** ساخت یا تمدید واقعی سرویس. قفل باعث می‌شود اجرای همزمان دو کارگر صف، دو سرویس نسازد. */
    public function fulfil(Order $order): void
    {
        $lock = Cache::lock("fulfil:{$order->id}", 300);
        if (! $lock->get()) {
            return;
        }
        try {
            $order->refresh();
            if (! in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
                return;
            }
            $order->update(['status' => OrderStatus::Processing, 'attempts' => $order->attempts + 1]);
            if (! $this->chargeReseller($order)) {
                return;
            }
            if ($order->type === OrderType::New && $order->input('reserve_after') !== null) {
                app(ReservationService::class)->create($order); // سرویس بعداً، بعد از پایان سرویس قبلی ساخته می‌شود
                $services = [];
            } else {
                $services = match ($order->type) {
                    OrderType::New => $this->services->provision($order),
                    OrderType::Renew => [$this->services->renew($this->target($order), $order->product ?? throw new ShopException('محصول این سفارش حذف شده است.'), $order)],
                    OrderType::Volume => [$this->services->addVolume($this->target($order), (int) $order->input('units') * 1024 ** 3)],
                    OrderType::Days => [$this->services->addDays($this->target($order), (int) $order->input('units'))],
                    OrderType::Location => [$this->services->migrate($this->target($order), $this->services->serverFor($this->target($order), (int) $order->input('server_id')))],
                    OrderType::GiftCard => $this->issueGiftCard($order),
                };
            }
            $order->update(['status' => OrderStatus::Completed, 'completed_at' => now(), 'error' => null, 'service_id' => $order->service_id ?? ($services[0]->id ?? null)]);
        } catch (Throwable $e) {
            $order->update(['error' => Str::limit($e->getMessage(), 480)]);
            $this->hooks->fire('order.attempt_failed', $order, $e);
            throw $e;
        } finally {
            $lock->release();
        }
        $this->referral->reward($order);
        $this->hooks->fire('order.completed', $order, $services);
    }

    /** سرویسی که سفارش تمدید یا افزایش روی آن اعمال می‌شود. */
    private function target(Order $order): Service
    {
        return $order->service ?? throw new ShopException('سرویس این سفارش دیگر وجود ندارد.');
    }

    /** @return array{} */
    private function issueGiftCard(Order $order): array
    {
        $this->giftCards->issue($order);

        return [];
    }

    /** خرید کارت هدیه برای دیگران؛ مبلغ کارت همان مبلغ پرداختی است و تخفیف نمی‌گیرد. */
    public function giftCard(User $user, int $amount): Order
    {
        $min = max(1000, (int) setting('wallet.min', 10000, $user->bot_id));
        $max = (int) setting('wallet.max', 50000000, $user->bot_id);
        if ($amount < $min || $amount > $max) {
            throw new ShopException('مبلغ کارت هدیه باید بین '.Fa::money($min).' و '.Fa::money($max).' باشد.');
        }

        return $this->create($user, OrderType::GiftCard, new Quote($amount, 0, $amount, [['label' => 'کارت هدیه', 'amount' => $amount]]), ['amount' => $amount]);
    }

    /** بعد از آخرین تلاش ناموفق. */
    public function fail(Order $order, string $reason): void
    {
        $order->refresh();
        if (! in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
            return;
        }
        $order->update(['status' => OrderStatus::Failed, 'error' => Str::limit($reason, 480)]);
        if ($order->type === OrderType::New) {
            $this->services->discardUnbuilt($order);
        }
        $refunded = false;
        // اگر بخشی از سفارش چندتایی ساخته شده باشد، تصمیم با مدیر است
        if (setting('shop.auto_refund', true, $order->bot_id) && ! Service::query()->where('order_id', $order->id)->exists()) {
            $this->refund($order, 'ساخت سرویس ناموفق بود');
            $refunded = true;
        }
        $this->hooks->fire('order.failed', $order, $refunded);
    }

    public function refund(Order $order, string $reason, ?int $amount = null): void
    {
        DB::transaction(function () use ($order, $reason, $amount): void {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->paid_at === null || $locked->status === OrderStatus::Refunded) {
                throw new ShopException('این سفارش قابل بازگشت وجه نیست.');
            }
            $amount = min($locked->total, $amount ?? $locked->total);
            if ($amount > 0) {
                $this->wallet->apply($locked->user, TxType::Refund, $amount, "بازگشت وجه سفارش {$locked->code}: {$reason}", "refund:{$locked->id}", $locked);
            }
            if (($wholesale = (int) $locked->input('wholesale_charged', 0)) > 0 && ($reseller = Reseller::query()->find($locked->reseller_id)) !== null) {
                $this->wallet->apply($reseller->user, TxType::Refund, $wholesale, "بازگشت هزینه عمده سفارش {$locked->code}", "wholesale-refund:{$locked->id}", $locked);
            }
            $this->referral->reverse($locked);
            if ($locked->type === OrderType::New && $locked->product?->stock !== null && ! Service::query()->where('order_id', $locked->id)->exists()) {
                $locked->product->increment('stock', $locked->quantity);
            }
            $locked->update(['status' => OrderStatus::Refunded]);
        });
        $order->refresh();
        $this->hooks->fire('order.refunded', $order);
    }

    public function cancel(Order $order): void
    {
        $this->assertPending($order);
        $order->update(['status' => OrderStatus::Cancelled]);
    }

    public function assertCanBuy(User $user, Product $product, int $quantity = 1): void
    {
        if (! $product->isLive() || ($product->bot_id !== null && $product->bot_id !== $user->bot_id)) {
            throw new ShopException('این محصول در حال حاضر فروخته نمی‌شود.');
        }
        if ($product->stock !== null && $product->stock < $quantity) {
            throw new ShopException('موجودی این محصول تمام شده است.');
        }
        if ($product->owner_reseller_id !== null) {
            if (! Reseller::query()->whereKey($product->owner_reseller_id)->active()->exists()) {
                throw new ShopException('این محصول در حال حاضر فروخته نمی‌شود.');
            }
            if ((int) $product->cost < 1) {
                throw new ShopException('قیمت پایه این محصول هنوز توسط مدیر تعیین نشده است.');
            }
        }
        $reseller = $this->pricing->resellerOf($user);
        if ($product->audience === 'reseller' && $reseller === null) {
            throw new ShopException('این محصول مخصوص نمایندگان است.');
        }
        if ($product->max_per_user !== null && Service::query()->where('user_id', $user->id)->where('product_id', $product->id)->count() + $quantity > $product->max_per_user) {
            throw new ShopException('شما به سقف خرید این محصول رسیده‌اید.');
        }
        $limit = $reseller?->serviceLimit();
        if ($limit !== null && Service::query()->where('user_id', $user->id)->count() + $quantity > $limit) {
            throw new ShopException('به سقف تعداد سرویس نمایندگی خود رسیده‌اید.');
        }
        if ($product->type === 'test') {
            $this->assertCanTest($user);
        }
        $this->hooks->fire('order.checking', $user, $product);
    }

    private function assertCanTest(User $user): void
    {
        if ($user->test_used_at !== null) {
            throw new ShopException('شما قبلاً سرویس تست گرفته‌اید.');
        }
        if (setting('test.phone', false, $user->bot_id) && $user->phone_verified_at === null) {
            throw new ShopException('برای گرفتن تست، ابتدا شماره تلفن خود را از بخش پروفایل ثبت کنید.');
        }
        $hours = (int) setting('test.min_age_hours', 0, $user->bot_id);
        if ($hours > 0 && $user->created_at?->gt(now()->subHours($hours))) {
            throw new ShopException('سرویس تست '.Fa::digits($hours).' ساعت پس از عضویت فعال می‌شود.');
        }
        // یک شماره تلفن با چند اکانت تلگرام فقط یک تست می‌گیرد
        if ($user->phone !== null && User::query()->where('phone', $user->phone)->where('bot_id', $user->bot_id)->whereNotNull('test_used_at')->exists()) {
            throw new ShopException('با این شماره قبلاً سرویس تست گرفته شده است.');
        }
    }

    /** فروش ربات نمایندگی: هزینه عمده از کیف پول نماینده کم می‌شود؛ اگر موجودی نداشته باشد سفارش منتظر می‌ماند. */
    private function chargeReseller(Order $order): bool
    {
        if ($order->reseller_id === null || $order->cost < 1 || (int) $order->input('wholesale_charged', 0) > 0) {
            return true;
        }
        $reseller = Reseller::query()->with('user')->find($order->reseller_id);
        if ($reseller === null) {
            return true;
        }
        try {
            $this->wallet->apply($reseller->user, TxType::Wholesale, -$order->cost, 'فروش '.$order->title().' • '.$order->code, "wholesale:{$order->id}", $order);
            $order->update(['payload' => [...($order->payload ?? []), 'wholesale_charged' => $order->cost]]);

            return true;
        } catch (InsufficientBalance $e) {
            $first = $order->error !== 'reseller_balance';
            $order->update(['status' => OrderStatus::Paid, 'error' => 'reseller_balance']);
            if ($first) {
                $this->hooks->fire('reseller.low_balance', $reseller, $order, $e->missing);
            }

            return false;
        }
    }

    private function assertPending(Order $order): void
    {
        if ($order->status !== OrderStatus::Pending) {
            throw new ShopException('این سفارش دیگر قابل تغییر نیست.');
        }
    }
}
