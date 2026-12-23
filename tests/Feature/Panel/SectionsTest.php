<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use App\Models\Admin;
use App\Models\ApiKey;
use App\Models\BankCard;
use App\Models\Bot;
use App\Models\BotButton;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Panel\ResourceRegistry;
use App\Services\Orders\OrderService;
use App\Services\Resellers\ResellerService;
use App\Telegram\Api\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\PanelTestCase;
use Tests\Support\FakePanel;
use Tests\Support\TelegramSimulator;

final class SectionsTest extends PanelTestCase
{
    public function test_every_section_opens_empty_and_filled(): void
    {
        $server = $this->server(['location_id' => $this->location()->id]);
        $product = $this->product([], $server);
        $user = $this->user($this->shop, ['balance' => 500000]);
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($user->load('bot'), $product, [])->load('user.bot'));
        app(ResellerService::class)->create($this->user($this->shop));
        $this->method('card', ['title' => 'کارت']);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        Coupon::query()->create(['code' => 'X10', 'type' => 'percent', 'value' => 10]);
        $this->acting();
        foreach (app(ResourceRegistry::class)->all() as $key => $class) {
            $this->get('/panel/r/'.$key)->assertOk();
            $this->get('/panel/r/'.$key.'?search=علی&filters[_active]=1&sort=id&dir=asc&trashed=1')->assertOk();
            if ($class::creatable()) {
                $this->get("/panel/r/{$key}/create")->assertOk();
            }
            $first = $class::model()::query()->first();
            if ($first !== null) {
                $this->get("/panel/r/{$key}/{$first->getKey()}/edit")->assertOk();
                $this->getJson("/panel/r/{$key}/{$first->getKey()}/history")->assertOk();
            }
        }
        foreach (['', '/reports', '/reports?period=custom&from=1405/09/01&to=1405/10/01', '/tickets', '/menu', '/texts', '/settings', '/prices', '/modules', '/backups', '/health', '/profile', '/servers/connect', '/servers/'.$server->id, '/users/'.$user->id] as $path) {
            $this->get('/panel'.$path)->assertOk();
        }
        $this->get('/panel/xyz')->assertNotFound()->assertInertia(fn ($page) => $page->component('Error'));
    }

    /** @return array<string, array{0:string, 1:array<string,mixed>}> */
    public static function records(): array
    {
        return [
            'برند' => ['brands', ['name' => 'برند تازه', 'is_active' => true]],
            'دسته' => ['categories', ['name' => 'یک‌ماهه', 'emoji' => '📅', 'is_active' => true]],
            'لوکیشن' => ['locations', ['name' => 'آلمان', 'country' => 'DE', 'is_active' => true]],
            'کارت' => ['bank-cards', ['number' => '6037-9912-3456-7893', 'holder' => 'علی رضایی', 'bank' => 'ملی', 'is_active' => true]],
            'کیف پول' => ['crypto-wallets', ['network' => 'trc20', 'label' => 'اصلی', 'address' => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE', 'is_active' => true]],
            'کد تخفیف' => ['coupons', ['code' => 'YALDA', 'type' => 'percent', 'value' => '۲۰', 'is_active' => true]],
            'کارت هدیه' => ['gift-cards', ['amount' => '۵۰٬۰۰۰', 'is_active' => true]],
            'سطح نمایندگی' => ['reseller-tiers', ['name' => 'الماس', 'color' => '#06b6d4', 'discount_percent' => 25, 'commission_percent' => 5, 'min_sales' => 100000000, 'is_active' => true]],
            'کانال' => ['channels', ['title' => 'کانال ما', 'chat_id' => '@ourchannel', 'is_active' => true]],
            'آموزش' => ['tutorials', ['title' => 'اتصال', 'os' => 'android', 'body' => '<b>گام اول</b>', 'media_type' => '', 'links' => [['title' => 'دانلود', 'url' => 'https://example.com/a']], 'is_active' => true]],
            'سؤال' => ['faqs', ['question' => 'چطور؟', 'answer' => 'این‌طور', 'is_active' => true]],
            'اعلان' => ['notices', ['title' => 'خبر', 'body' => 'متن', 'is_active' => true]],
            'دپارتمان' => ['departments', ['name' => 'فنی', 'emoji' => '🛠', 'is_active' => true]],
            'پاسخ آماده' => ['canned-replies', ['title' => 'سلام', 'body' => 'سلام {name}', 'is_active' => true]],
            'نقش' => ['roles', ['name' => 'فروشنده شب', 'permissions' => ['orders.view', 'orders.edit'], 'is_active' => true]],
            'کلید API' => ['api-keys', ['name' => 'سایت', 'abilities' => ['shop.sell', 'catalog.*'], 'rate_limit' => 60, 'is_active' => true]],
            'وب‌هوک' => ['webhooks', ['name' => 'سایت', 'url' => 'https://example.com/hook', 'events' => ['order.completed'], 'is_active' => true]],
            'دکمه' => ['buttons', ['text' => 'کانال ما', 'keyboard' => 'inline', 'action' => 'url', 'payload.url' => 'https://t.me/x', 'style' => '', 'row' => 9, 'sort' => 0, 'is_active' => true]],
            'کمپین' => ['campaigns', ['type' => 'wheel', 'name' => 'گردونه', 'budget' => 100000, 'config.limit' => 'daily', 'config.prizes' => [['label' => 'پوچ', 'type' => 'nothing', 'value' => 0, 'weight' => 1]], 'is_active' => true]],
        ];
    }

    /** @param array<string,mixed> $values */
    #[DataProvider('records')]
    public function test_full_life_of_a_record(string $section, array $values): void
    {
        $this->acting();
        $model = app(ResourceRegistry::class)->all()[$section]::model();
        $class = app(ResourceRegistry::class)->all()[$section];
        $before = $model::query()->count();
        $this->save($section, $values)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($before + 1, $model::query()->count());
        $record = $model::query()->latest('id')->firstOrFail();
        $id = (int) $record->getKey();
        // فرم ویرایش همان مقدارها را برمی‌گرداند و ذخیره دوباره چیزی را خراب نمی‌کند
        $form = $this->get("/panel/r/{$section}/{$id}/edit")->assertOk()->viewData('page')['props'];
        if ($class::editable()) {
            $this->save($section, (array) $form['values'], $id)->assertSessionHasNoErrors()->assertRedirect();
        }
        if ($class::toggleable()) {
            $this->post("/panel/r/{$section}/{$id}/toggle", ['active' => false])->assertRedirect();
            $this->assertFalse((bool) $record->refresh()->getAttribute('is_active'));
        }
        if ($class::duplicable()) {
            $this->post("/panel/r/{$section}/{$id}/duplicate")->assertRedirect();
            $this->assertSame($before + 2, $model::query()->count());
        }
        if ($class::sortable()) {
            $this->post("/panel/r/{$section}/reorder", ['ids' => $model::query()->pluck('id')->reverse()->values()->all()])->assertRedirect();
            $this->assertNotNull(session('message'));
        }
        if ($class::deletable()) {
            $this->delete("/panel/r/{$section}/{$id}")->assertRedirect();
            $this->assertNull($model::query()->find($id));
            if ($class::trashable()) {
                $this->get("/panel/r/{$section}?trashed=1")->assertOk();
                $this->post("/panel/r/{$section}/{$id}/restore")->assertRedirect();
                $this->assertNotNull($model::query()->find($id));
                $this->delete("/panel/r/{$section}/{$id}");
                $this->delete("/panel/r/{$section}/{$id}/force")->assertRedirect();
                $this->assertNull($model::query()->withTrashed()->find($id));
            }
        }
    }

    public function test_product_with_servers_and_history_revert(): void
    {
        $server = $this->server(['structure' => ['inbounds' => [['id' => 'A', 'name' => 'A'], ['id' => 'B', 'name' => 'B']]]]);
        $category = Category::query()->create(['name' => 'ماهانه']);
        $this->acting()->save('products', ['name' => '۳۰ گیگ', 'type' => 'volume', 'category_id' => $category->id, 'volume_bytes' => '۳۰', 'days' => 30, 'price' => '۱۲۰٬۰۰۰', 'device_limit' => 0, 'cost' => 0, 'audience' => 'all', 'servers' => [['id' => $server->id, 'inbounds' => ['B']]], 'is_active' => true])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $this->assertSame([30 * 1024 ** 3, 120000], [$product->volume_bytes, $product->price]);
        $this->assertSame('["B"]', $product->servers()->first()?->pivot->inbounds);
        $values = (array) $this->get("/panel/r/products/{$product->id}/edit")->viewData('page')['props']['values'];
        $this->save('products', [...$values, 'price' => 150000], $product->id)->assertSessionHasNoErrors();
        $this->assertSame(150000, $product->refresh()->price);
        $history = $this->getJson("/panel/r/products/{$product->id}/history")->json();
        $change = collect($history)->firstWhere('revertable', true);
        $this->post("/panel/r/products/{$product->id}/revert/{$change['id']}")->assertRedirect();
        $this->assertSame(120000, $product->refresh()->price);
        $this->assertSame(1, $product->servers()->count());
        $this->save('products', [...$values, 'name' => ''], $product->id)->assertSessionHasErrors(['name' => '«نام محصول» را وارد کنید.']);
    }

    public function test_dependent_record_offers_moving_instead_of_failing(): void
    {
        $product = $this->product();
        $target = Category::query()->create(['name' => 'دسته دوم']);
        $this->acting()->delete('/panel/r/categories/'.$product->category_id)->assertSessionHas('dependency');
        $this->assertNotNull(Category::query()->find($product->category_id));
        $old = $product->category_id;
        $this->delete('/panel/r/categories/'.$old, ['move_to' => $target->id])->assertSessionMissing('dependency');
        $this->assertNull(Category::query()->find($old));
        $this->assertSame($target->id, $product->refresh()->category_id);
    }

    public function test_gateway_secrets_never_reach_the_browser_and_survive_editing(): void
    {
        $this->acting()->save('payment-methods', ['gateway' => 'nowpayments', 'title' => 'رمزارز', 'emoji' => '🪙', 'config.api_key' => 'NP-SECRET-KEY', 'config.ipn_secret' => 'NP-IPN', 'min_amount' => 0, 'fee_percent' => 0, 'fee_fixed' => 0, 'audience' => 'all', 'is_active' => true])->assertSessionHasNoErrors();
        $method = PaymentMethod::query()->sole();
        $response = $this->get("/panel/r/payment-methods/{$method->id}/edit")->assertOk();
        $this->assertStringNotContainsString('NP-SECRET-KEY', (string) $response->getContent());
        $values = (array) $response->viewData('page')['props']['values'];
        $this->assertSame('••••••••', $values['config.api_key']);
        $this->save('payment-methods', [...$values, 'title' => 'کریپتو'], $method->id)->assertSessionHasNoErrors();
        $this->assertSame(['کریپتو', 'NP-SECRET-KEY'], [$method->refresh()->title, $method->setting('api_key')]);
        $this->assertStringNotContainsString('NP-SECRET-KEY', (string) $method->getRawOriginal('config'));
    }

    public function test_bot_is_registered_with_its_webhook(): void
    {
        $sim = new TelegramSimulator;
        $this->app->instance(Transport::class, $sim);
        $token = '1234567890:'.str_repeat('B', 35);
        $this->acting()->save('bots', ['token' => $token, 'type' => 'branch', 'color' => '#0ea5e9', 'is_active' => true])->assertSessionHasNoErrors();
        $bot = Bot::query()->where('type', 'branch')->sole();
        $this->assertNotNull($bot->webhook_set_at);
        $this->assertSame([], $sim->violations);
        $this->get("/panel/r/bots/{$bot->id}/edit")->assertDontSee($token);
        $this->save('bots', ['token' => 'bad', 'type' => 'branch', 'color' => '#0ea5e9'])->assertSessionHas('error');
    }

    public function test_api_key_is_shown_once(): void
    {
        $this->acting()->save('api-keys', ['name' => 'سایت', 'abilities' => ['shop.sell', 'catalog.*'], 'rate_limit' => 60, 'is_active' => true])->assertSessionHas('copy');
        $plain = (string) session('copy')['کلید API'];
        $this->assertNotNull(ApiKey::resolve($plain));
        $this->get('/panel/r/api-keys')->assertSee($plain);
        $this->get('/panel/r/api-keys')->assertDontSee($plain);
    }

    public function test_service_actions_reach_the_vpn_panel(): void
    {
        $product = $this->product();
        $user = $this->user($this->shop, ['balance' => 500000]);
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($user->load('bot'), $product, [])->load('user.bot'));
        $service = Service::query()->sole();
        $this->acting()->post("/panel/r/services/{$service->id}/action/add_volume", ['input' => ['gb' => 5]])->assertSessionHas('message');
        $this->assertSame(35 * 1024 ** 3, FakePanel::$users[$service->server_id][$service->panel_username]['spec']->volumeBytes);
        $this->post('/panel/r/services/bulk', ['action' => 'disable', 'ids' => [$service->id]])->assertSessionHas('message');
        $this->assertSame('disabled', $service->refresh()->status->value);
        $this->post("/panel/r/services/{$service->id}/action/add_days", ['input' => ['days' => 0]])->assertSessionHasErrors('days');
    }

    public function test_last_super_admin_cannot_lock_himself_out(): void
    {
        $this->acting()->delete('/panel/r/admins/'.$this->boss->id)->assertSessionHas('error');
        $this->post('/panel/r/admins/'.$this->boss->id.'/toggle', ['active' => false])->assertSessionHas('error');
        $role = Role::query()->where('slug', 'super')->sole();
        $this->save('roles', ['name' => 'مدیر کل', 'permissions' => [], 'is_active' => false], $role->id);
        $this->assertSame(['*'], $role->refresh()->permissions);
        $this->assertTrue($role->is_active);
        $this->assertTrue(Admin::query()->findOrFail($this->boss->id)->isSuper());
    }

    public function test_system_button_can_be_hidden_but_not_deleted(): void
    {
        $button = BotButton::query()->where('key', 'faq')->sole();
        $this->acting()->delete('/panel/r/buttons/'.$button->id)->assertSessionHas('error');
        $this->assertNotNull($button->fresh());
        $this->post("/panel/r/buttons/{$button->id}/toggle", ['active' => false]);
        $this->assertFalse($button->refresh()->is_active);
    }
}
