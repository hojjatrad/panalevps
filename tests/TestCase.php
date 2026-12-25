<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Settings\Settings;
use App\Models\Bot;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\Server;
use App\Models\User;
use App\Telegram\Api\Transport;
use App\Vpn\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePanel;
use Tests\Support\FakeTransport;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected FakeTransport $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        $this->telegram = new FakeTransport;
        $this->app->instance(Transport::class, $this->telegram);
        FakePanel::reset();
        $this->app->make(PanelRegistry::class)->register(FakePanel::class, 'tests');
        Http::preventStrayRequests(); // هیچ تستی اجازه تماس واقعی با شبکه ندارد
    }

    /** @param array<string,mixed> $values */
    protected function settings(array $values, ?int $botId = null): void
    {
        foreach ($values as $key => $value) {
            app(Settings::class)->set($key, $value, $botId ?? 0);
        }
    }

    /** @param array<string,mixed> $attributes */
    protected function bot(array $attributes = []): Bot
    {
        return Bot::query()->create([...['name' => 'ربات تست', 'username' => 'shop'.random_int(1, 999999).'_bot', 'token' => random_int(1000000, 9999999).':'.bin2hex(random_bytes(16)), 'type' => 'main'], ...$attributes])->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function user(?Bot $bot = null, array $attributes = []): User
    {
        return User::query()->create([...['bot_id' => ($bot ?? Bot::query()->first() ?? $this->bot())->id, 'telegram_id' => random_int(100000, 999999999), 'first_name' => 'علی'], ...$attributes])->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function server(array $attributes = []): Server
    {
        $server = new Server([...['name' => 'آلمان ۱', 'driver' => 'fake', 'base_url' => 'https://panel.test', 'status' => 'up'], ...$attributes]);
        $server->capabilities ??= (new FakePanel($server))->capabilities();
        $server->save();

        return $server->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function product(array $attributes = [], ?Server $server = null): Product
    {
        $category = Category::query()->first() ?? Category::query()->create(['name' => 'یک‌ماهه', 'brand_id' => Brand::query()->create(['name' => 'برند اصلی'])->id]);
        $product = Product::query()->create([...['category_id' => $category->id, 'name' => '۳۰ گیگ یک‌ماهه', 'type' => 'volume', 'volume_bytes' => 30 * 1024 ** 3, 'days' => 30, 'price' => 100000], ...$attributes])->refresh();
        $product->servers()->attach($server ?? Server::query()->first() ?? $this->server());

        return $product;
    }

    protected function location(string $name = 'آلمان', string $country = 'DE'): Location
    {
        return Location::query()->create(['name' => $name, 'country' => $country])->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function method(string $gateway = 'card', array $attributes = []): PaymentMethod
    {
        return PaymentMethod::query()->create([...['gateway' => $gateway, 'title' => $gateway, 'config' => []], ...$attributes])->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function reseller(User $user, float $discount = 20, array $attributes = []): Reseller
    {
        $tier = ResellerTier::query()->create(['name' => 'نقره‌ای', 'discount_percent' => $discount]);

        return Reseller::query()->create([...['user_id' => $user->id, 'tier_id' => $tier->id, 'title' => 'نماینده'], ...$attributes])->refresh();
    }
}
