<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Exceptions\InsufficientBalance;
use App\Exceptions\ShopException;
use App\Jobs\FulfilOrder;
use App\Models\AppAccount;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Vpn\ServiceManager;
use App\Services\WalletService;
use App\Vpn\PanelException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePanel;
use Tests\TestCase;

final class OrderFlowTest extends TestCase
{
    private const GB = 1024 ** 3;

    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    private function buy(User $user, mixed ...$args): Order
    {
        return $this->orders()->pay($this->orders()->buy($user, ...$args))->refresh();
    }

    public function test_purchase_from_wallet_creates_service_and_credentials(): void
    {
        $user = $this->user(null, ['balance' => 150000]);
        $server = $this->server();
        $order = $this->buy($user, $this->product());

        $this->assertSame([OrderStatus::Completed, 1], [$order->status, $order->attempts], 'خرید باید در اولین تلاش انجام شود');
        $this->assertSame(50000, $user->fresh()->balance);
        $service = $order->service;
        $this->assertSame([ServiceStatus::Active, 30 * self::GB, $server->id], [$service->status, $service->volume_bytes, $service->server_id]);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $service->expires_at->timestamp, 5);
        $this->assertNotEmpty($service->links);
        $this->assertStringContainsString('/sub/', (string) $service->upstream_url);

        $account = AppAccount::query()->where('service_id', $service->id)->sole();
        $this->assertMatchesRegularExpression('/^vpn\d{6}$/', $account->username);
        $this->assertTrue(Hash::check((string) $account->password_encrypted, $account->password), 'رمز نمایشی باید همان رمز ورود باشد');
        $this->assertStringNotContainsString((string) $account->password_encrypted, (string) $account->getRawOriginal('password_encrypted'), 'رمز نباید به شکل خام در دیتابیس باشد');
    }

    public function test_paying_twice_builds_one_service(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $order = $this->orders()->buy($user, $this->product());
        $this->orders()->pay($order);
        $this->orders()->pay($order);
        (new FulfilOrder($order->id))->handle($this->orders());
        $this->assertSame([1, 1, 400000], [Service::query()->count(), FakePanel::$creates, $user->fresh()->balance]);
    }

    public function test_insufficient_balance_changes_nothing(): void
    {
        $user = $this->user(null, ['balance' => 10000]);
        $product = $this->product(['stock' => 3]);
        $order = $this->orders()->buy($user, $product);
        $this->assertSame(90000, $this->orders()->due($order));
        try {
            $this->orders()->pay($order);
            $this->fail();
        } catch (InsufficientBalance $e) {
            $this->assertSame(90000, $e->missing);
        }
        $this->assertSame([OrderStatus::Pending, 3, 10000], [$order->fresh()->status, $product->fresh()->stock, $user->fresh()->balance]);
    }

    public function test_failed_provisioning_refunds_the_user(): void
    {
        $user = $this->user(null, ['balance' => 100000]);
        $server = $this->server();
        FakePanel::$failCreate[$server->id] = new PanelException('refused', 'پنل خاموش است.');
        $order = $this->buy($user, $this->product(['stock' => 5]));
        $this->assertSame([OrderStatus::Refunded, 3], [$order->status, $order->attempts]);
        $this->assertSame([100000, 5, 0], [$user->fresh()->balance, Order::query()->sole()->product->stock, Service::query()->withTrashed()->count()]);
    }

    public function test_unknown_result_leaves_no_free_service_after_refund(): void
    {
        $user = $this->user(null, ['balance' => 100000]);
        $server = $this->server();
        $order = $this->orders()->buy($user, $this->product());
        Queue::fake();
        $this->orders()->pay($order);
        FakePanel::$loseResponse[$server->id] = true;
        try {
            $this->orders()->fulfil($order->refresh());
            $this->fail('قطع شبکه باید خطا بدهد');
        } catch (PanelException) {
            $this->assertCount(1, FakePanel::$users[$server->id], 'کاربر روی پنل ساخته شده ولی ربات خبر ندارد');
        }
        $this->orders()->fail($order, 'timeout');
        $this->assertSame([100000, 0], [$user->fresh()->balance, count(FakePanel::$users[$server->id])]);
    }

    public function test_failover_uses_the_next_healthy_server(): void
    {
        $user = $this->user(null, ['balance' => 100000]);
        [$a, $b] = [$this->server(), $this->server(['name' => 'هلند'])];
        $product = $this->product([], $a);
        $product->servers()->attach($b);
        FakePanel::$failCreate[$a->id] = new PanelException('refused', 'پنل خاموش است.');
        $this->assertSame($b->id, $this->buy($user, $product)->service->server_id);
    }

    public function test_lost_response_does_not_create_a_second_user(): void
    {
        $user = $this->user(null, ['balance' => 100000]);
        [$a, $b] = [$this->server(), $this->server(['name' => 'هلند'])];
        $product = $this->product([], $a);
        $product->servers()->attach($b);
        FakePanel::$loseResponse[$a->id] = true;
        $order = $this->buy($user, $product);
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame([1, 1, 0], [FakePanel::$creates, count(FakePanel::$users[$a->id] ?? []), count(FakePanel::$users[$b->id] ?? [])]);
        $this->assertSame($a->id, $order->service->server_id);
    }

    public function test_capacity_stops_sales(): void
    {
        $this->server(['capacity' => 1]);
        $product = $this->product();
        $user = $this->user(null, ['balance' => 200000]);
        $this->assertSame(OrderStatus::Completed, $this->buy($user, $product)->status);
        $this->assertSame(OrderStatus::Refunded, $this->buy($user->fresh(), $product)->status);
        $this->assertSame(100000, $user->fresh()->balance);
    }

    public function test_quantity_builds_separate_services(): void
    {
        $order = $this->buy($this->user(null, ['balance' => 300000]), $this->product(), ['quantity' => 3]);
        $this->assertSame(1, $order->attempts);
        $this->assertSame([3, 3, 3], [Service::query()->where('order_id', $order->id)->count(), FakePanel::$creates, AppAccount::query()->count()]);
        $this->assertCount(3, Service::query()->pluck('panel_username')->unique());
    }

    public function test_coupon_is_counted_once_and_last_use_is_enforced(): void
    {
        $coupon = Coupon::query()->create(['code' => 'ONE', 'type' => 'percent', 'value' => 100, 'usage_limit' => 1]);
        $product = $this->product();
        $first = $this->orders()->buy($this->user(), $product, ['coupon' => 'ONE']);
        $second = $this->orders()->buy($this->user(), $product, ['coupon' => 'ONE']);
        $this->assertSame(OrderStatus::Completed, $this->orders()->pay($first)->refresh()->status);
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->expectException(ShopException::class);
        $this->orders()->pay($second);
    }

    public function test_test_service_is_given_once_per_user_and_phone(): void
    {
        $bot = $this->bot();
        $product = $this->product(['type' => 'test', 'price' => 0, 'volume_bytes' => self::GB, 'days' => 1]);
        $user = $this->user($bot, ['phone' => '989121234567']);
        $this->assertTrue($this->buy($user, $product)->service->is_test);
        foreach ([$user->fresh(), $this->user($bot, ['phone' => '989121234567'])] as $again) {
            try {
                $this->orders()->buy($again, $product);
                $this->fail('تست دوم داده شد');
            } catch (ShopException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_renew_resets_usage_by_default(): void
    {
        $user = $this->user(null, ['balance' => 200000]);
        $service = $this->buy($user, $this->product())->service;
        FakePanel::use($service->server_id, $service->panel_id, 25 * self::GB);
        app(ServiceManager::class)->sync($service);
        $this->assertSame(25 * self::GB, $service->fresh()->used_bytes);
        $this->travel(20)->days();
        $order = $this->orders()->pay($this->orders()->renew($user->fresh(), $service->fresh()))->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $service->refresh();
        $this->assertSame([30 * self::GB, 0], [$service->volume_bytes, $service->used_bytes]);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $service->expires_at->timestamp, 5);
    }

    public function test_renew_can_add_to_the_remaining_amount(): void
    {
        $this->settings(['services.renew_mode' => 'add']);
        $user = $this->user(null, ['balance' => 200000]);
        $service = $this->buy($user, $this->product())->service;
        FakePanel::use($service->server_id, $service->panel_id, 10 * self::GB);
        $this->travel(20)->days();
        app(ServiceManager::class)->sync($service);
        $this->orders()->pay($this->orders()->renew($user->fresh(), $service->fresh()));
        $service->refresh();
        $this->assertSame([50 * self::GB, 0], [$service->volume_bytes, $service->used_bytes]);
        $this->assertEqualsWithDelta(now()->addDays(40)->timestamp, $service->expires_at->timestamp, 5);
    }

    public function test_renew_works_on_panels_that_cannot_reset_usage(): void
    {
        $this->server(['options' => ['no_reset' => true]]);
        $user = $this->user(null, ['balance' => 200000]);
        $service = $this->buy($user, $this->product())->service;
        FakePanel::use($service->server_id, $service->panel_id, 28 * self::GB);
        app(ServiceManager::class)->sync($service);
        $this->orders()->pay($this->orders()->renew($user->fresh(), $service->fresh()));
        $this->assertSame(58 * self::GB, FakePanel::$users[$service->server_id][$service->panel_id]['spec']->volumeBytes, 'سقف پنل باید مصرف قبلی را هم پوشش دهد');
        FakePanel::use($service->server_id, $service->panel_id, 33 * self::GB);
        $this->assertSame(5 * self::GB, app(ServiceManager::class)->sync($service->fresh())->used_bytes);
    }

    public function test_repeating_a_finished_renew_does_not_double_it(): void
    {
        $this->settings(['services.renew_mode' => 'add']);
        $user = $this->user(null, ['balance' => 200000]);
        $service = $this->buy($user, $this->product())->service;
        $order = $this->orders()->pay($this->orders()->renew($user->fresh(), $service->fresh()))->refresh();
        $volume = $service->fresh()->volume_bytes;
        $order->update(['status' => OrderStatus::Processing]); // شبیه‌سازی کرش کارگر درست بعد از اعمال تمدید
        (new FulfilOrder($order->id))->handle($this->orders());
        $this->assertSame([$volume, OrderStatus::Completed], [$service->fresh()->volume_bytes, $order->fresh()->status]);
    }

    public function test_extra_volume_reopens_a_limited_service(): void
    {
        $this->settings(['services.gb_price' => 1000, 'services.day_price' => 500]);
        $user = $this->user(null, ['balance' => 200000]);
        $service = $this->buy($user, $this->product())->service;
        FakePanel::use($service->server_id, $service->panel_id, 30 * self::GB);
        $this->assertSame(ServiceStatus::Limited, app(ServiceManager::class)->sync($service)->status);
        $this->orders()->pay($this->orders()->addon($user->fresh(), $service->fresh(), 'volume', 10));
        $this->assertSame([ServiceStatus::Active, 40 * self::GB, 90000], [$service->fresh()->status, $service->fresh()->volume_bytes, $user->fresh()->balance]);
        $before = $service->fresh()->expires_at;
        $this->orders()->pay($this->orders()->addon($user->fresh(), $service->fresh(), 'days', 7));
        $this->assertEqualsWithDelta($before->addDays(7)->timestamp, $service->fresh()->expires_at->timestamp, 5);
    }

    public function test_usage_survives_migration_between_servers(): void
    {
        [$a, $b] = [$this->server(), $this->server(['name' => 'هلند'])];
        $user = $this->user(null, ['balance' => 100000]);
        $service = $this->buy($user, $this->product([], $a))->service;
        $token = $service->sub_token;
        FakePanel::use($a->id, $service->panel_id, 12 * self::GB);
        $manager = app(ServiceManager::class);
        $service = $manager->migrate($service, $b)->fresh();
        $this->assertSame([$b->id, 12 * self::GB, $token], [$service->server_id, $service->used_bytes, $service->sub_token]);
        $this->assertSame([], FakePanel::$users[$a->id], 'کاربر سرور قبلی باید حذف شود');
        $this->assertSame(18 * self::GB, FakePanel::$users[$b->id][$service->panel_id]['spec']->volumeBytes);
        FakePanel::use($b->id, $service->panel_id, 3 * self::GB);
        $this->assertSame(15 * self::GB, $manager->sync($service)->used_bytes);
    }

    public function test_bot_cuts_the_user_when_panel_does_not_enforce_limits(): void
    {
        $server = $this->server(['options' => ['no_enforce' => true, 'counter' => true]]);
        $service = $this->buy($this->user(null, ['balance' => 100000]), $this->product())->service;
        $manager = app(ServiceManager::class);
        FakePanel::use($server->id, $service->panel_id, 20 * self::GB);
        $manager->sync($service);
        FakePanel::use($server->id, $service->panel_id, 1 * self::GB); // سرور ری‌استارت شد و شمارنده از صفر شروع کرد
        $this->assertSame(21 * self::GB, $manager->sync($service->fresh())->used_bytes);
        FakePanel::use($server->id, $service->panel_id, 11 * self::GB);
        $this->assertSame(ServiceStatus::Limited, $manager->sync($service->fresh())->status);
        $this->assertFalse(FakePanel::$users[$server->id][$service->panel_id]['spec']->enabled);
    }

    public function test_reseller_bot_order_waits_until_reseller_has_balance(): void
    {
        $owner = $this->user(null, ['balance' => 0]);
        $reseller = $this->reseller($owner, 40);
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $customer = $this->user($bot, ['balance' => 100000]);
        $order = $this->buy($customer, $this->product());
        $this->assertSame([OrderStatus::Paid, 'reseller_balance', 0], [$order->status, $order->error, FakePanel::$creates]);
        app(WalletService::class)->apply($owner, TxType::Deposit, 100000, 'شارژ');
        (new FulfilOrder($order->id))->handle($this->orders());
        $this->assertSame([OrderStatus::Completed, 40000], [$order->fresh()->status, $owner->fresh()->balance]);
    }

    public function test_referral_commission_is_paid_once_and_reversed_on_refund(): void
    {
        $bot = $this->bot();
        $referrer = $this->user($bot);
        $user = $this->user($bot, ['balance' => 100000, 'referrer_id' => $referrer->id]);
        $this->settings(['referral.percent' => 15, 'referral.join_bonus' => 5000]);
        $order = $this->buy($user, $this->product());
        $this->assertSame(20000, $referrer->fresh()->balance);
        $this->orders()->refund($order, 'درخواست کاربر');
        $this->assertSame([5000, 100000], [$referrer->fresh()->balance, $user->fresh()->balance]);
        $this->expectException(ShopException::class);
        $this->orders()->refund($order->fresh(), 'دوباره');
    }
}
