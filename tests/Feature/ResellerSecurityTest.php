<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Settings\SettingsSchema;
use App\Enums\OrderType;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\BotButton;
use App\Models\Service;
use App\Models\User;
use App\Panel\ResourceManager;
use App\Panel\ResourceRegistry;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Services\Resellers\ResellerService;
use App\Services\WalletService;
use App\Telegram\Support\Screen;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** نماینده روی ربات خودش اختیار دارد، ولی هیچ راهی برای گرفتن سرویس رایگان یا دیدن داده دیگران نباید داشته باشد. */
final class ResellerSecurityTest extends TestCase
{
    private Bot $main;

    private Bot $own;

    private User $owner;

    private Admin $login;

    private ResourceManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->main = $this->bot();
        $this->owner = $this->user($this->main);
        $reseller = $this->reseller($this->owner, 20);
        $this->own = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $created = app(ResellerService::class)->create($this->owner);
        $this->login = Admin::query()->with('role')->findOrFail($created->admin_id);
        $this->manager = app(ResourceManager::class);
    }

    private function service(): Service
    {
        $customer = $this->user($this->own);
        app(WalletService::class)->apply($this->owner, TxType::Deposit, 1000000, 'شارژ');
        app(WalletService::class)->apply($customer, TxType::Deposit, 1000000, 'شارژ');
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($customer->load('bot'), $this->product(), [])->load('user.bot'));

        return Service::query()->latest('id')->firstOrFail();
    }

    public function test_reseller_sees_only_his_own_bot(): void
    {
        $this->assertSame([$this->own->id], array_map('intval', $this->login->bot_ids ?? []));
        $foreign = $this->user($this->main);
        $mine = $this->user($this->own);
        $users = $this->manager->open('users', $this->login);
        $this->assertSame([$mine->id], $this->manager->query($users)->pluck('id')->all());
        $this->expectException(ModelNotFoundException::class);
        $this->manager->find($users, $foreign->id);
    }

    public function test_sections_of_the_whole_business_are_closed(): void
    {
        $closed = [];
        foreach (array_keys(app(ResourceRegistry::class)->all()) as $key) {
            try {
                $this->manager->open($key, $this->login);
            } catch (AuthorizationException) {
                $closed[] = $key;
            }
        }
        foreach (['servers', 'locations', 'admins', 'roles', 'activity', 'resellers', 'reseller-tiers', 'reseller-invoices', 'stock', 'products', 'canned-replies'] as $key) {
            $this->assertArrayHasKey($key, app(ResourceRegistry::class)->all());
            $this->assertContains($key, $closed, "نماینده به {$key} دسترسی دارد");
        }
        // هر بخشی که باز است باید رکوردهایش به ربات وصل باشد، وگرنه داده کل مجموعه دیده می‌شود
        foreach (array_diff(array_keys(app(ResourceRegistry::class)->all()), $closed) as $key) {
            $this->assertTrue(app(ResourceRegistry::class)->all()[$key]::scoped(), $key);
        }
    }

    public function test_free_volume_time_and_reset_are_refused(): void
    {
        $service = $this->service();
        $resource = $this->manager->open('services', $this->login, 'edit');
        $this->assertSame([], array_intersect(['volume_bytes', 'expires_at', 'device_limit'], array_map(fn ($f): string => $f->name, $resource->fields($service))));
        $this->manager->save($resource, $service->id, ['name' => 'نام تازه', 'volume_bytes' => 9999, 'user_id' => $service->user_id]);
        $this->assertSame(30 * 1024 ** 3, $service->refresh()->volume_bytes);
        $this->assertSame('نام تازه', $service->name);
        foreach (['add_volume' => ['gb' => 100], 'add_days' => ['days' => 100], 'reset' => [], 'migrate' => ['server_id' => $service->server_id]] as $action => $input) {
            try {
                $this->manager->action($resource, $action, $service->id, $input);
                $this->fail("{$action} برای نماینده باز است");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_granting_a_free_service_costs_the_reseller_the_wholesale_price(): void
    {
        $product = $this->product();
        $customer = $this->user($this->own);
        app(WalletService::class)->apply($this->owner, TxType::Deposit, 100000, 'شارژ');
        $this->manager->action($this->manager->open('users', $this->login, 'edit'), 'grant', $customer->id, ['product_id' => $product->id]);
        $this->assertSame(1, Service::query()->where('user_id', $customer->id)->count());
        $this->assertSame(0, $this->owner->refresh()->balance);
    }

    public function test_addon_wholesale_ignores_the_resellers_own_price(): void
    {
        $this->settings(['services.gb_price' => 1000]);
        $this->settings(['services.gb_price' => 1], $this->own->id);
        $quote = app(PricingService::class)->addon($this->user($this->own)->load('bot'), 'volume', 100);
        $this->assertSame(100, $quote->total);
        $this->assertSame(100000, $quote->cost, 'هزینه عمده باید از قیمت پایه مجموعه اصلی حساب شود');
        $this->settings(['services.gb_price' => 0]);
        $this->expectException(ShopException::class);
        app(PricingService::class)->addon($this->user($this->own)->load('bot'), 'volume', 100);
    }

    public function test_location_change_costs_the_reseller_the_wholesale_price(): void
    {
        $service = $this->service();
        $second = $this->server(['name' => 'فنلاند']);
        $service->product?->servers()->attach($second);
        $this->settings(['services.location_price' => 10000]);
        $this->settings(['services.location_price' => 500], $this->own->id); // نماینده قیمت خودش را پایین آورده است
        $before = $this->owner->refresh()->balance;
        $customer = $service->user->load('bot');
        $quote = app(PricingService::class)->location($customer, 'فنلاند');
        $this->assertSame([500, 10000], [$quote->total, $quote->cost]);
        $order = app(OrderService::class)->create($customer, OrderType::Location, $quote, ['server_id' => $second->id], $service->product, $service);
        app(OrderService::class)->pay($order->load('user.bot'));
        $this->assertSame($second->id, $service->refresh()->server_id);
        $this->assertSame($before - 10000, $this->owner->refresh()->balance, 'کیف پول نماینده با قیمت پایه لوکیشن کم می‌شود');
    }

    public function test_fake_exchange_rate_does_not_lower_the_wholesale_price(): void
    {
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
        $this->settings(['rates.usdt' => 1, 'rates.margin' => 0], $this->own->id);
        $quote = app(PricingService::class)->product($this->user($this->own)->load('bot'), $this->product(['price_usd' => 2]));
        $this->assertSame(200000, $quote->cost, 'قیمت پایه ۲ دلار با نرخ مدیر');
        $this->assertFalse(SettingsSchema::editablePerBot('rates.usdt'));
        $this->assertFalse(SettingsSchema::editablePerBot('security.panel_ips'));
        $this->assertFalse(SettingsSchema::editablePerBot('backup.chat'));
        $this->assertTrue(SettingsSchema::editablePerBot('bot.captcha'));
    }

    public function test_reseller_can_set_his_own_retail_price_but_not_the_wholesale_one(): void
    {
        $product = $this->product();
        $prices = $this->manager->open('product-prices', $this->login, 'edit');
        $this->manager->save($prices, null, ['product_id' => $product->id, 'bot_id' => $this->own->id, 'price' => 150000, 'tier_id' => 1]);
        $quote = app(PricingService::class)->product($this->user($this->own)->load('bot'), $product);
        $this->assertSame([150000, 100000], [$quote->total, $quote->cost]);
        $this->expectException(ValidationException::class); // ربات اصلی اصلاً جزو گزینه‌های او نیست
        $this->manager->save($prices, null, ['product_id' => $product->id, 'bot_id' => $this->main->id, 'price' => 1]);
    }

    public function test_files_outside_uploads_can_never_be_sent(): void
    {
        $buttons = $this->manager->open('buttons', $this->login, 'edit');
        foreach (['uploads/../../../../.env', '/etc/passwd', 'file:///etc/passwd', 'uploads/..%2f..%2f.env/../x'] as $path) {
            try {
                $this->manager->save($buttons, null, ['text' => 'x', 'keyboard' => 'inline', 'action' => 'file', 'payload.media' => $path, 'bot_id' => $this->own->id]);
                $this->fail("مسیر {$path} پذیرفته شد");
            } catch (ValidationException) {
                $this->assertSame(0, BotButton::query()->count());
            }
            $this->assertNull(Screen::make('x')->media('document', $path)->photo);
        }
        $this->assertNotNull(Screen::make('x')->media('photo', 'uploads/menu/a-1.jpg')->photo);
    }

    public function test_customer_of_another_bot_cannot_be_attached(): void
    {
        $service = $this->service();
        $foreign = $this->user($this->main);
        $this->expectException(ShopException::class);
        $this->manager->save($this->manager->open('services', $this->login, 'edit'), $service->id, ['name' => 'x', 'user_id' => $foreign->id]);
    }

    public function test_reseller_cannot_create_a_main_bot(): void
    {
        $bots = $this->manager->open('bots', $this->login, 'edit');
        $this->assertFalse($this->manager->schema($bots)['can']['create']);
        $this->expectException(AuthorizationException::class);
        $this->manager->save($bots, null, ['token' => '1234567890:'.str_repeat('A', 35), 'type' => 'main']);
    }
}
