<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Core\Security\Permissions;
use App\Enums\TxType;
use App\Http\OpenApi\RestSpec;
use App\Models\ActivityLog;
use App\Models\ApiKey;
use App\Models\Bot;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Service;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Panel\ResourceRegistry;
use App\Services\Orders\OrderService;
use App\Services\WalletService;
use App\Vpn\PanelException;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;
use Tests\Support\FakePanel;
use Tests\Support\OpenApi;

/** REST API با کلید: فروش سایت و نماینده، بخش‌های پنل، محدودیت‌ها و درستی مستندات. */
final class RestApiTest extends ApiTestCase
{
    private const API = '/api/v1/';

    protected const PREFIX = '/api/v1';

    private Bot $shop;

    protected function build(): array
    {
        return RestSpec::document();
    }

    protected function path(RoutingRoute $route): string
    {
        return str_replace('{section}', $route->hasParameters() ? (string) $route->parameter('section', '{section}') : '{section}', parent::path($route));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->bot(['name' => 'فروشگاه', 'username' => 'myshop_bot']);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<string,mixed>  $more
     */
    private function key(array $abilities, array $more = []): string
    {
        return ApiKey::issue(['name' => 'تست', 'abilities' => $abilities, 'rate_limit' => 5000, ...$more])[1];
    }

    private function with(string $key): self
    {
        $this->defaultHeaders = [];

        return $this->withHeaders(['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json']);
    }

    private function buy(string $key, array $body): TestResponse
    {
        return $this->with($key)->postJson(self::API.'shop/orders', $body);
    }

    public function test_key_is_checked_on_every_request(): void
    {
        $key = $this->key(['products.view', 'catalog.view']);
        $this->getJson(self::API.'me')->assertStatus(401)->assertJsonPath('error', 'unauthenticated');
        $this->with('pvk_'.str_repeat('x', 44))->getJson(self::API.'products')->assertStatus(401);
        $this->with($key)->getJson(self::API.'me')->assertOk()->assertJsonPath('name', 'تست')->assertHeader('X-RateLimit-Limit', '5000');
        $this->defaultHeaders = [];
        $this->withHeaders(['X-Api-Key' => $key])->getJson(self::API.'products')->assertOk();
        $row = ApiKey::query()->sole();
        $this->assertNotNull($row->last_used_at);
        $this->assertStringNotContainsString($key, (string) json_encode($row->getAttributes()), 'خود کلید نباید در دیتابیس بماند');

        $row->update(['allowed_ips' => ['10.0.0.0/8']]);
        $this->with($key)->getJson(self::API.'me')->assertStatus(403)->assertJsonPath('error', 'ip_not_allowed');
        $row->update(['allowed_ips' => ['127.0.0.0/8']]);
        $this->with($key)->getJson(self::API.'me')->assertOk();
        $row->update(['is_active' => false]);
        $this->with($key)->getJson(self::API.'me')->assertStatus(401);
        $row->update(['is_active' => true, 'expires_at' => now()->subMinute()]);
        $this->with($key)->getJson(self::API.'me')->assertStatus(401);
        $row->update(['expires_at' => null, 'rate_limit' => 1]);
        $this->travel(2)->minutes();
        $this->with($key)->getJson(self::API.'me')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $this->with($key)->getJson(self::API.'me')->assertStatus(429)->assertJsonPath('error', 'too_many_requests')->assertHeader('Retry-After');
    }

    public function test_guessing_keys_is_stopped(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->with('pvk_'.$i)->getJson(self::API.'me')->assertStatus(401);
        }
        $this->with('pvk_x')->getJson(self::API.'me')->assertStatus(429);
    }

    public function test_store_sells_and_gets_the_link_in_the_same_answer(): void
    {
        $product = $this->product();
        $hidden = $this->product(['audience' => 'reseller', 'name' => 'عمده']);
        $key = $this->key(['shop.sell']);
        $list = $this->with($key)->getJson(self::API.'shop/products')->assertOk()->json('products');
        $this->assertSame([[$product->id, 100000]], array_map(fn (array $p): array => [$p['id'], $p['price']], $list));

        $body = ['ref' => 'wc-1001', 'product_id' => $product->id, 'customer' => ['id' => 'wp-7', 'name' => 'مینا', 'phone' => '۰۹۱۲۱۲۳۴۵۶۷']];
        $order = $this->buy($key, $body)->assertCreated()->json('order');
        $this->assertSame(['completed', 'wc-1001', 100000, 'wp-7'], [$order['status'], $order['ref'], $order['total'], $order['customer']['id']]);
        $service = $order['services'][0];
        $this->assertStringContainsString('/sub/', $service['subscription_url']);
        $this->assertStringStartsWith('vless://', $service['configs'][0]['config']);
        $this->assertNotEmpty($service['account']['password']);
        $this->assertStringStartsWith('https://t.me/myshop_bot?start=web_', $order['customer']['bot_link']);

        // پاسخ به سایت نرسیده و دوباره فرستاده است
        $again = $this->buy($key, $body)->assertOk()->json('order');
        $this->assertSame([$order['id'], $service['id']], [$again['id'], $again['services'][0]['id']]);
        $this->assertSame([1, 1], [Service::query()->count(), Payment::query()->count()]);
        $user = User::query()->where('external_id', 'wp-7')->sole();
        $this->assertSame([0, '09121234567', 'مینا'], [$user->balance, $user->phone, $user->first_name]);
        $this->assertSame([100000, -100000], WalletTransaction::query()->orderBy('id')->pluck('amount')->all(), 'پول سایت باید در دفتر کل دیده شود');
        $this->assertSame(['api', 'wc-1001'], [Payment::query()->sole()->gateway, Payment::query()->sole()->reference]);
        $this->assertSame([], $this->telegram->sent('sendPhoto'), 'مشتری سایت پیام تلگرام نمی‌گیرد');

        $this->buy($key, ['ref' => 'wc-1002', 'product_id' => $hidden->id, 'customer' => ['id' => 'wp-7']])->assertStatus(422);
        $this->buy($key, ['ref' => 'wc-1003', 'product_id' => $product->id])->assertStatus(422)->assertJsonPath('error', 'customer_required');
        $this->buy($key, ['ref' => 'u5:1', 'product_id' => $product->id, 'customer' => ['id' => 'wp-7']])->assertStatus(422)->assertJsonValidationErrors('ref');
        $this->with($key)->getJson(self::API.'shop/orders/wc-1001')->assertOk()->assertJsonPath('order.id', $order['id']);
        $this->with($key)->getJson(self::API.'shop/orders/none')->assertNotFound();
        $this->assertStringStartsWith('%PDF', (string) $this->with($key)->get(self::API.'shop/orders/wc-1001/invoice')->assertOk()->getContent());
        $this->with($key)->getJson(self::API.'shop/orders/none/invoice')->assertNotFound();
        $this->with($this->key(['catalog.view']))->getJson(self::API.'shop/products')->assertStatus(403);
    }

    public function test_store_renews_and_adds_volume_at_its_own_price(): void
    {
        $this->settings(['services.gb_price' => 2000, 'services.day_price' => 1000]);
        $product = $this->product();
        $key = $this->key(['shop.sell']);
        $id = $this->buy($key, ['ref' => 'a1', 'product_id' => $product->id, 'customer' => ['id' => 'c1'], 'amount' => 80000])->assertCreated()->json('order.services.0.id');
        $order = Order::query()->sole();
        $this->assertSame([80000, 20000, 100000], [$order->total, $order->discount, $order->subtotal]);

        $this->buy($key, ['ref' => 'a2', 'type' => 'volume', 'service_id' => $id, 'units' => 10])->assertCreated()->assertJsonPath('order.total', 20000)->assertJsonPath('order.services.0.usage.total', 40 * 1024 ** 3);
        $this->buy($key, ['ref' => 'a3', 'type' => 'days', 'service_id' => $id, 'units' => 5])->assertCreated();
        $row = Service::query()->find($id);
        FakePanel::use($row->server_id, (string) $row->panel_id, 5 * 1024 ** 3);
        $this->travel(5)->minutes();
        $this->with($key)->getJson(self::API."shop/services/{$id}")->assertOk()->assertJsonPath('service.usage.used', 5 * 1024 ** 3)->assertJsonPath('stale', false);
        $this->buy($key, ['ref' => 'a4', 'type' => 'renew', 'service_id' => $id, 'customer' => ['id' => 'c1']])->assertCreated()->assertJsonPath('order.services.0.usage.used', 0);
        $this->buy($key, ['ref' => 'a5', 'type' => 'renew', 'service_id' => $id, 'customer' => ['id' => 'other']])->assertNotFound();
        $this->buy($key, ['ref' => 'a6', 'type' => 'volume', 'service_id' => $id])->assertStatus(422)->assertJsonValidationErrors('units');
        $this->assertSame(0, User::query()->where('external_id', 'c1')->value('balance'));
        $this->assertSame(0, Order::query()->where('external_ref', 'a5')->count());

        $rows = $this->with($key)->getJson(self::API.'shop/services?customer=c1')->assertOk()->json();
        $this->assertSame([1, 'c1'], [$rows['total'], $rows['services'][0]['customer']]);
        $this->with($key)->postJson(self::API."shop/services/{$id}", ['action' => 'disable'])->assertOk()->assertJsonPath('service.is_active', false);
        $this->with($key)->postJson(self::API."shop/services/{$id}", ['action' => 'enable'])->assertOk();
        $old = Service::query()->find($id)->sub_token;
        $this->with($key)->postJson(self::API."shop/services/{$id}", ['action' => 'revoke'])->assertOk();
        $this->assertNotSame($old, Service::query()->find($id)->sub_token);
        $this->with($key)->postJson(self::API."shop/services/{$id}", ['action' => 'rename', 'name' => 'گوشی'])->assertOk()->assertJsonPath('service.name', 'گوشی');
    }

    public function test_store_never_reaches_telegram_customers(): void
    {
        $orders = app(OrderService::class);
        $user = $this->user($this->shop, ['balance' => 100000]);
        $service = $orders->pay($orders->buy($user, $this->product()))->refresh()->service;
        $key = $this->key(['shop.sell']);
        $this->with($key)->getJson(self::API."shop/services/{$service->id}")->assertNotFound();
        $this->with($key)->getJson(self::API.'shop/services')->assertOk()->assertJsonPath('total', 0);
        $this->buy($key, ['ref' => 'x1', 'type' => 'volume', 'service_id' => $service->id, 'units' => 5])->assertNotFound();
    }

    public function test_failed_delivery_is_refunded_and_the_same_number_can_be_tried_again(): void
    {
        $this->settings(['shop.provision_retries' => 1]);
        $product = $this->product();
        $key = $this->key(['shop.sell']);
        $server = $product->servers()->sole();
        FakePanel::$failCreate[$server->id] = new PanelException('network', 'پنل قطع است.');
        $body = ['ref' => 'wc-9', 'product_id' => $product->id, 'customer' => ['id' => 'c1'], 'wait' => 0];
        $order = $this->buy($key, $body)->assertCreated()->json('order');
        $this->assertSame(['refunded', []], [$order['status'], $order['services']]);
        $user = User::query()->where('external_id', 'c1')->sole();
        $this->assertSame(100000, $user->balance);
        FakePanel::$failCreate = [];
        $retry = $this->buy($key, $body)->assertCreated()->json('order');
        $this->assertSame(['completed', 'wc-9'], [$retry['status'], $retry['ref']]);
        $this->assertNotSame($order['id'], $retry['id']);
        $this->assertSame([0, 1], [$user->refresh()->balance, Payment::query()->count()], 'پول یک سفارش نباید دو بار دریافت حساب شود');
    }

    public function test_out_of_stock_order_leaves_no_trace_of_money(): void
    {
        $product = $this->product(['stock' => 1]);
        $key = $this->key(['shop.sell']);
        $this->buy($key, ['ref' => 's1', 'product_id' => $product->id, 'customer' => ['id' => 'c1']])->assertCreated();
        $this->buy($key, ['ref' => 's2', 'product_id' => $product->id, 'customer' => ['id' => 'c2']])->assertStatus(422);
        $this->assertSame([1, 0], [Payment::query()->count(), (int) User::query()->sum('balance')]);
    }

    public function test_reseller_key_pays_from_its_own_wallet(): void
    {
        $owner = $this->user($this->shop, ['balance' => 50000]);
        $this->reseller($owner, 20);
        $rival = $this->user($this->shop, ['balance' => 500000]);
        $this->reseller($rival, 10);
        $product = $this->product();
        $key = $this->key(['shop.sell'], ['user_id' => $owner->id, 'bot_id' => $this->shop->id]);
        $other = $this->key(['shop.sell'], ['user_id' => $rival->id, 'bot_id' => $this->shop->id]);
        $this->with($key)->getJson(self::API.'shop/products')->assertOk()->assertJsonPath('products.0.price', 80000);
        $this->with($key)->getJson(self::API.'me')->assertOk()->assertJsonPath('wallet.balance', 50000);

        $this->buy($key, ['ref' => '1001', 'product_id' => $product->id, 'amount' => 1])->assertStatus(422)->assertJsonPath('error', 'not_for_reseller');
        $this->buy($key, ['ref' => '1001', 'product_id' => $product->id])->assertStatus(402)->assertJsonPath('error', 'insufficient_balance')->assertJsonPath('missing', 30000);
        $this->assertSame([0, 50000], [Service::query()->count(), $owner->refresh()->balance]);
        $owner->update(['balance' => 90000]);
        $mine = $this->buy($key, ['ref' => '1001', 'product_id' => $product->id])->assertOk()->json('order');
        $this->assertSame(['completed', 80000, '1001', null], [$mine['status'], $mine['total'], $mine['ref'], $mine['customer']]);
        $this->assertSame([10000, 0], [$owner->refresh()->balance, Payment::query()->count()]);

        // نماینده دیگر با همان شماره سفارش، سفارش خودش را می‌سازد و سرویس اولی را نمی‌بیند
        $theirs = $this->buy($other, ['ref' => '1001', 'product_id' => $product->id])->assertCreated()->json('order');
        $this->assertNotSame($mine['id'], $theirs['id']);
        $this->with($other)->getJson(self::API.'shop/services/'.$mine['services'][0]['id'])->assertNotFound();
        $this->with($key)->getJson(self::API.'users')->assertStatus(403);
        $this->with($key)->postJson(self::API.'shop/customers', ['id' => 'x'])->assertStatus(422);
        $owner->update(['is_active' => false]);
        $this->with($key)->getJson(self::API.'shop/products')->assertStatus(403)->assertJsonPath('error', 'reseller_inactive');
    }

    public function test_white_label_bot_key_charges_the_reseller_for_wholesale(): void
    {
        $owner = $this->user($this->shop, ['balance' => 70000]);
        $reseller = $this->reseller($owner, 20);
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $product = $this->product();
        ProductPrice::query()->create(['product_id' => $product->id, 'bot_id' => $bot->id, 'price' => 150000]);
        $key = $this->key(['shop.sell', 'users.view', 'servers.view', 'catalog.edit'], ['bot_id' => $bot->id]);
        $order = $this->buy($key, ['ref' => 'r1', 'product_id' => $product->id, 'customer' => ['id' => 'c1'], 'wait' => 0])->assertCreated()->json('order');
        $this->assertSame([150000, 'paid', 'منتظر شارژ کیف پول نماینده است.'], [$order['total'], $order['status'], $order['note']]);
        app(WalletService::class)->apply($owner, TxType::Deposit, 50000, 'شارژ');
        $this->with($key)->getJson(self::API.'shop/orders/r1')->assertOk()->assertJsonPath('order.status', 'completed');
        $this->assertSame(40000, $owner->refresh()->balance);

        // کلید ربات نماینده، حتی با اجازه بیشتر، از خود نماینده فراتر نمی‌رود و ربات دیگر را نمی‌بیند
        $this->with($key)->getJson(self::API.'servers')->assertStatus(403);
        $this->with($key)->getJson(self::API.'products')->assertStatus(403);
        $this->assertSame([$bot->id], User::query()->whereIn('id', array_column($this->with($key)->getJson(self::API.'users')->assertOk()->json('data'), 'id'))->distinct()->pluck('bot_id')->all());
        $this->with($key)->getJson(self::API."users/{$owner->id}")->assertNotFound();
    }

    public function test_whole_section_permissions_are_expanded_and_limited(): void
    {
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $this->reseller($this->user($this->shop))->id]);
        $key = ApiKey::issue(['name' => 'x', 'abilities' => ['users.*', 'servers.*', 'shop.*'], 'bot_id' => $bot->id])[0];
        $actor = $key->actor();
        // نماینده users.delete و بخش سرورها را ندارد، ولی بقیه کارهای کاربران را دارد
        $this->assertSame([true, true, false, false], [$actor->allowed('users.view'), $actor->allowed('users.balance'), $actor->allowed('users.delete'), $actor->allowed('servers.view')]);
        $this->assertTrue($key->sells());
        $this->assertContains('users.delete', Permissions::expand(['users.*']));
        $this->assertSame(['shop.sell', 'users.view'], Permissions::expand(['shop.*', 'users.view', 'shop.sell']));
    }

    public function test_docs_pages_open_and_can_be_closed_to_the_public(): void
    {
        foreach (['api' => 'POST', 'client' => 'اختصاصی'] as $name => $text) {
            $this->get('/docs/'.$name)->assertOk()->assertSee($text)->assertSee('curl');
            $this->get("/docs/{$name}/swagger")->assertOk();
            $this->assertSame('3.1.0', $this->get("/docs/{$name}.json")->assertOk()->json('openapi'));
        }
        $this->get('/docs/users')->assertNotFound();
        $this->settings(['api.docs' => false]);
        $this->get('/docs/api')->assertNotFound();
        $this->get('/docs/api.json')->assertNotFound();
    }

    public function test_customer_can_be_saved_first_and_blocked_later(): void
    {
        $key = $this->key(['shop.sell']);
        $this->with($key)->postJson(self::API.'shop/customers', ['id' => 'ali@site.com', 'name' => 'علی'])->assertCreated()->assertJsonPath('customer.name', 'علی');
        $this->with($key)->postJson(self::API.'shop/customers', ['id' => 'ali@site.com', 'name' => 'علی رضایی'])->assertOk()->assertJsonPath('customer.name', 'علی رضایی');
        $this->with($key)->getJson(self::API.'shop/customers/ali@site.com')->assertOk();
        $this->assertSame(1, User::query()->count());
        User::query()->update(['is_active' => false]);
        $this->buy($key, ['ref' => 'b1', 'product_id' => $this->product()->id, 'customer' => ['id' => 'ali@site.com']])->assertStatus(403)->assertJsonPath('error', 'customer_blocked');
    }

    public function test_every_section_answers_as_documented(): void
    {
        Bot::query()->forceDelete();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
        $key = $this->key(['*']);
        $sections = array_column($this->with($key)->getJson(self::API)->assertOk()->json('sections'), 'key');
        $this->assertNotContains('admins', $sections);
        $seen = 0;
        foreach (app(ResourceRegistry::class)->all() as $name => $class) {
            if (! $class::inApi()) {
                foreach (['', '/1', '/schema'] as $path) {
                    $this->with($key)->getJson(self::API.$name.$path)->assertNotFound();
                }

                continue;
            }
            $this->assertContains($name, $sections);
            $this->with($key)->getJson(self::API."{$name}/schema")->assertOk();
            $rows = $this->with($key)->getJson(self::API."{$name}?per_page=5&with=fields")->assertOk()->json('data');
            foreach (array_slice($rows, 0, 3) as $row) {
                $this->with($key)->getJson(self::API."{$name}/{$row['id']}")->assertOk()->assertJsonPath('data.id', $row['id']);
                $seen++;
            }
            $this->with($key)->getJson(self::API."{$name}/999999")->assertNotFound();
        }
        $this->assertGreaterThan(50, $seen, 'داده نمایشی باید تقریباً همه بخش‌ها را پر کند');
        $this->with($key)->getJson(self::API.'reports?period=month')->assertOk();
        $this->with($this->key(['users.view']))->getJson(self::API.'reports')->assertStatus(403);
    }

    public function test_products_are_managed_with_the_panel_rules(): void
    {
        $server = $this->server();
        $category = $this->product()->category_id;
        Category::query()->create(['name' => 'سه‌ماهه']); // وقتی فقط یک دسته باشد، همان خودکار انتخاب می‌شود
        $key = $this->key(['catalog.*']);
        $body = ['name' => 'طلایی', 'type' => 'volume', 'category_id' => $category, 'volume_bytes' => 50, 'days' => 30, 'price' => 150000, 'servers' => [['id' => $server->id, 'inbounds' => []]], 'options' => ['gb_price' => 3000]];
        $made = $this->with($key)->postJson(self::API.'products', $body)->assertCreated()->json('data');
        $product = Product::query()->find($made['id']);
        $this->assertSame([50 * 1024 ** 3, 3000, [$server->id]], [$product->volume_bytes, $product->option('gb_price'), $product->servers()->pluck('servers.id')->all()]);
        $this->assertEquals(50, $made['fields']['volume_bytes']);
        $this->with($key)->postJson(self::API.'products', ['name' => 'ناقص'])->assertStatus(422)->assertJsonPath('error', 'invalid')->assertJsonValidationErrors('category_id');
        $this->with($key)->postJson(self::API.'products', $body + ['prise' => 5])->assertStatus(422)->assertJsonPath('error', 'unknown_field');

        $this->with($key)->patchJson(self::API."products/{$product->id}", ['price' => 99000, 'options.gb_price' => 2500])->assertOk()->assertJsonPath('data.fields.price', 99000);
        $this->assertSame(['طلایی', 99000, 2500, 1], [$product->refresh()->name, $product->price, $product->option('gb_price'), $product->servers()->count()]);
        $this->with($key)->patchJson(self::API."products/{$product->id}", [])->assertStatus(422);
        $this->assertSame('API: تست', ActivityLog::query()->where('subject_id', $product->id)->where('action', 'updated')->value('actor_name'));

        $this->with($key)->postJson(self::API."products/{$product->id}/toggle", ['active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame([$product->id], array_column($this->with($key)->getJson(self::API.'products?active=0&sort=price&dir=asc')->assertOk()->json('data'), 'id'));
        $this->assertSame([$product->id], array_column($this->with($key)->getJson(self::API.'products?search='.urlencode('طلایی'))->assertOk()->json('data'), 'id'));
        $this->with($key)->getJson(self::API.'products?filter[nope]=1')->assertStatus(422)->assertJsonPath('error', 'unknown_filter');
        $this->with($key)->deleteJson(self::API."products/{$product->id}")->assertOk();
        $this->with($key)->getJson(self::API."products/{$product->id}")->assertNotFound();
        $this->assertSame([$product->id], array_column($this->with($key)->getJson(self::API.'products?trashed=1')->assertOk()->json('data'), 'id'));
        $this->with($key)->postJson(self::API."products/{$product->id}/restore")->assertOk();

        $blocked = $this->with($key)->deleteJson(self::API."categories/{$category}")->assertStatus(409)->assertJsonPath('error', 'has_dependents')->json();
        $this->assertNotEmpty($blocked['dependents']);
        $read = $this->key(['catalog.view']);
        $this->with($read)->patchJson(self::API."products/{$product->id}", ['price' => 1])->assertStatus(403)->assertJsonPath('error', 'forbidden');
        $this->with($read)->getJson(self::API.'products?trashed=1')->assertStatus(403);
        $this->assertSame(99000, $product->refresh()->price);
    }

    public function test_actions_and_bot_limits(): void
    {
        $user = $this->user($this->shop);
        $other = $this->user($this->bot());
        $key = $this->key(['users.view', 'users.balance'], ['bot_id' => $this->shop->id]);
        $this->assertSame([$user->id], array_column($this->with($key)->getJson(self::API.'users')->assertOk()->json('data'), 'id'));
        $this->with($key)->postJson(self::API."users/{$user->id}/actions/balance", ['direction' => 'up', 'amount' => 30000, 'reason' => 'هدیه'])->assertOk()->assertJsonPath('data.info.balance', 30000);
        $this->with($key)->postJson(self::API."users/{$user->id}/actions/balance", ['direction' => 'up'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->with($key)->postJson(self::API."users/{$other->id}/actions/balance", ['direction' => 'up', 'amount' => 30000])->assertNotFound();
        $this->with($key)->postJson(self::API."users/{$user->id}/actions/message", ['text' => 'سلام'])->assertStatus(403);
        $this->with($key)->patchJson(self::API."users/{$user->id}", ['note' => 'x'])->assertStatus(403);
        $this->assertSame([30000, 0], [$user->refresh()->balance, $other->refresh()->balance]);
    }

    /** باید آخرین تست این فایل بماند. */
    public function test_zz_documented_paths_are_real(): void
    {
        $sections = array_keys(array_filter(app(ResourceRegistry::class)->all(), fn (string $c): bool => $c::inApi()));
        $real = [];
        foreach ($this->routes('rest.') as $route) {
            foreach (str_contains($route, '{section}') ? $sections : [''] as $section) {
                $real[] = str_replace('{section}', $section, $route);
            }
        }
        $this->assertSame([], array_values(array_diff($this->documented(), $real)), 'در مستندات هست ولی آدرسی ندارد');
        // بخش‌هایی که ساخت یا حذف ندارند، آن مسیرها را مستند نمی‌کنند؛ بقیه مسیرها همه مستندند
        $this->assertSame([], array_values(array_diff(array_filter($real, fn (string $r): bool => ! preg_match('#^(post|patch|delete) /(?!shop)#', $r)), $this->documented())));
        $shop = array_filter($this->documented(), fn (string $r): bool => preg_match('#^\w+ /(shop|me|reports|$)#', $r) === 1);
        if (count(OpenApi::$seen) > 60) {
            $this->assertSame([], array_values(array_diff($shop, array_keys(OpenApi::$seen))));
        }
    }
}
