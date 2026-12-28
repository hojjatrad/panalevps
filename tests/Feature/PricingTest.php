<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Exceptions\ShopException;
use App\Models\Coupon;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Services\Orders\PricingService;
use Tests\TestCase;

final class PricingTest extends TestCase
{
    private function total(mixed ...$args): int
    {
        return app(PricingService::class)->product(...$args)->total;
    }

    public function test_sale_price_respects_its_time_window(): void
    {
        $user = $this->user();
        $this->assertSame(80000, $this->total($user, $this->product(['sale_price' => 80000, 'sale_until' => now()->addDay()])));
        $this->assertSame(100000, $this->total($user, $this->product(['sale_price' => 80000, 'sale_until' => now()->subMinute()])));
        $this->assertSame(100000, $this->total($user, $this->product(['sale_price' => 80000, 'sale_from' => now()->addDay()])));
    }

    public function test_reseller_discount_and_tier_price(): void
    {
        $user = $this->user();
        $reseller = $this->reseller($user, 20);
        $product = $this->product();
        $this->assertSame(80000, $this->total($user, $product));
        // قیمت اختصاصی سطح جایگزین درصد تخفیف می‌شود، نه اینکه روی هم اعمال شوند
        $product->prices()->create(['tier_id' => $reseller->tier_id, 'price' => 70000]);
        $this->assertSame(70000, app()->make(PricingService::class)->product($user, $product)->total);
    }

    public function test_price_override_per_bot(): void
    {
        [$a, $b] = [$this->bot(), $this->bot()];
        $product = $this->product();
        $product->prices()->create(['bot_id' => $a->id, 'price' => 90000]);
        $this->assertSame([90000, 100000], [$this->total($this->user($a), $product), $this->total($this->user($b), $product)]);
    }

    public function test_custom_plan_uses_gb_and_day_price_and_limits(): void
    {
        $user = $this->user();
        $product = $this->product(['type' => 'custom', 'price' => 0, 'custom' => ['gb_price' => 2000, 'day_price' => 500, 'min_gb' => 5, 'max_gb' => 100, 'min_days' => 10, 'max_days' => 90]]);
        $this->assertSame(20 * 2000 + 30 * 500, $this->total($user, $product, ['gb' => 20, 'days' => 30]));
        foreach ([['gb' => 4, 'days' => 30], ['gb' => 101, 'days' => 30], ['gb' => 20, 'days' => 9], ['gb' => -5, 'days' => 30]] as $input) {
            try {
                $this->total($user, $product, $input);
                $this->fail('ورودی خارج از محدوده پذیرفته شد: '.json_encode($input));
            } catch (ShopException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_quantity_discount_takes_the_best_step(): void
    {
        $product = $this->product(['quantity_discounts' => [['min' => 5, 'percent' => 10], ['min' => 10, 'percent' => 20]]]);
        $user = $this->user();
        $this->assertSame(4 * 100000, $this->total($user, $product, ['quantity' => 4]));
        $this->assertSame((int) (5 * 100000 * 0.9), $this->total($user, $product, ['quantity' => 5]));
        $this->assertSame((int) (10 * 100000 * 0.8), $this->total($user, $product, ['quantity' => 10]));
    }

    public function test_coupon_rules(): void
    {
        $user = $this->user();
        $product = $this->product();
        Coupon::query()->create(['code' => 'off50', 'type' => 'percent', 'value' => 50, 'max_discount' => 30000]);
        $this->assertSame(70000, $this->total($user, $product, ['coupon' => ' OFF50 ']));

        Coupon::query()->create(['code' => 'BIG', 'type' => 'fixed', 'value' => 900000]);
        $this->assertSame(0, $this->total($user, $product, ['coupon' => 'big']), 'مبلغ نهایی منفی نمی‌شود');

        Coupon::query()->create(['code' => 'OTHER', 'type' => 'percent', 'value' => 10, 'user_id' => $this->user($user->bot)->id]);
        Coupon::query()->create(['code' => 'FULL', 'type' => 'percent', 'value' => 10, 'usage_limit' => 1, 'used_count' => 1]);
        Coupon::query()->create(['code' => 'OLD', 'type' => 'percent', 'value' => 10, 'active_until' => now()->subDay()]);
        Coupon::query()->create(['code' => 'MIN', 'type' => 'percent', 'value' => 10, 'min_order' => 200000]);
        Coupon::query()->create(['code' => 'PROD', 'type' => 'percent', 'value' => 10, 'product_ids' => [999]]);
        Coupon::query()->create(['code' => 'RES', 'type' => 'percent', 'value' => 10, 'audience' => 'reseller']);
        Coupon::query()->create(['code' => 'FIRST', 'type' => 'percent', 'value' => 10, 'first_purchase_only' => true]);
        $this->assertSame(90000, $this->total($user, $product, ['coupon' => 'FIRST']));
        Order::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'type' => OrderType::New, 'status' => OrderStatus::Completed, 'subtotal' => 1, 'total' => 1]);
        foreach (['OTHER', 'FULL', 'OLD', 'MIN', 'PROD', 'RES', 'FIRST', 'NOPE'] as $code) {
            try {
                $this->total($user, $product, ['coupon' => $code]);
                $this->fail("کد {$code} نباید پذیرفته می‌شد");
            } catch (ShopException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_dollar_price_needs_a_fresh_rate(): void
    {
        $user = $this->user();
        $product = $this->product(['price_usd' => 2.5]);
        ExchangeRate::query()->create(['symbol' => 'USDT', 'toman' => 100000, 'source' => 't', 'fetched_at' => now()]);
        $this->settings(['rates.margin' => 10]);
        $this->assertSame(275000, $this->total($user, $product));
        ExchangeRate::query()->update(['fetched_at' => now()->subHours(7)]);
        $this->expectException(ShopException::class);
        $this->total($user, $product);
    }

    public function test_wholesale_cost_for_reseller_bot(): void
    {
        $owner = $this->user();
        $reseller = $this->reseller($owner, 30);
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $product = $this->product();
        $product->prices()->create(['bot_id' => $bot->id, 'price' => 150000]); // قیمت خرده‌فروشی نماینده
        $quote = app(PricingService::class)->product($this->user($bot), $product);
        $this->assertSame([150000, 100000], [$quote->total, $quote->cost], 'کیف پول نماینده با قیمت پایه کم می‌شود، نه با تخفیف سطح');
    }
}
