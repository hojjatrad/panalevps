<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Services\Resellers\ResellerService;
use App\Services\WalletService;
use Tests\TestCase;

/** محصول نماینده: با قیمت خودش فروخته می‌شود و از کیف پول نماینده به قیمت پایه‌ای که مدیر تعیین می‌کند کم می‌شود. */
final class ResellerProductTest extends TestCase
{
    /** @return array{0: User, 1: Bot, 2: Bot, 3: Reseller} */
    private function resellerShop(): array
    {
        $main = $this->bot();
        $owner = $this->user($main);
        $reseller = app(ResellerService::class)->create($owner);
        $shop = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        app(WalletService::class)->apply($owner->fresh(), TxType::Deposit, 150000, 'شارژ');

        return [$owner->fresh(), $main, $shop, $reseller];
    }

    public function test_reseller_product_sells_at_its_price_and_charges_the_base_cost(): void
    {
        [$owner, , $shop, $reseller] = $this->resellerShop();
        $product = $this->product(['bot_id' => $shop->id, 'owner_reseller_id' => $reseller->id, 'price' => 200000, 'cost' => 100000]);
        $buyer = $this->user($shop, ['balance' => 500000]);

        $quote = app(PricingService::class)->product($buyer, $product);
        $this->assertSame([200000, 100000], [$quote->total, $quote->cost], 'قیمت فروش نماینده و هزینه پایه باید جدا باشند');

        $orders = app(OrderService::class);
        $order = $orders->pay($orders->buy($buyer, $product))->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(300000, $buyer->fresh()->balance);
        $this->assertSame(50000, $owner->fresh()->balance, 'از کیف پول نماینده فقط قیمت پایه کم می‌شود');
    }

    public function test_product_without_base_price_cannot_be_sold(): void
    {
        [, , $shop, $reseller] = $this->resellerShop();
        $product = $this->product(['bot_id' => $shop->id, 'owner_reseller_id' => $reseller->id, 'price' => 200000, 'cost' => 0]);
        $buyer = $this->user($shop, ['balance' => 500000]);

        $this->expectException(ShopException::class);
        app(OrderService::class)->buy($buyer, $product);
    }

    public function test_reseller_product_is_not_sold_in_another_shop(): void
    {
        [, $main, $shop, $reseller] = $this->resellerShop();
        $product = $this->product(['bot_id' => $shop->id, 'owner_reseller_id' => $reseller->id, 'price' => 200000, 'cost' => 100000]);
        $stranger = $this->user($main, ['balance' => 500000]);

        $this->expectException(ShopException::class);
        app(OrderService::class)->buy($stranger, $product);
    }
}
