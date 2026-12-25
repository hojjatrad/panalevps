<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Core\Support\Fa;
use App\Enums\TxType;
use App\Models\Brand;
use App\Models\Broadcast;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CryptoWallet;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Vpn\InboundService;
use App\Services\WalletService;
use App\Vpn\Data\UserSpec;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\BotTestCase;
use Tests\Support\Chatter;
use Tests\Support\FakePanel;

/** کارهایی که در ربات با نوشتن متن انجام می‌شود: پنل مدیر داخل ربات، وارد کردن سرویس قدیمی و ثبت TXID. */
final class AdminTest extends BotTestCase
{
    private function boss(): Chatter
    {
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);

        return $boss;
    }

    public function test_admin_finds_a_user_and_changes_the_balance(): void
    {
        $sara = $this->chatter('سارا')->start();
        $this->chatter('سارینا')->start();
        $boss = $this->boss();

        $boss->press('a')->tap('جستجوی کاربر')->send('سار');
        $this->assertStringContainsString('سارا', implode(' ', $boss->buttons()));
        $this->assertStringContainsString('سارینا', implode(' ', $boss->buttons()));

        $boss->press('a')->tap('جستجوی کاربر')->send((string) $sara->id);
        $this->assertStringContainsString((string) $sara->id, $boss->screen());
        $boss->press('a.ra:users:'.$sara->user()->id.':balance')->tap('افزایش')->send('۲۵۰٬۰۰۰ تومان')->send('هدیه نوروز')->tap('بله');
        $this->assertStringContainsString(Fa::money(250000), $boss->screen(), 'خلاصه فرم باید مبلغ واقعی را نشان دهد');
        $boss->press('a.fy');
        $this->assertSame(250000, $sara->user()->refresh()->balance);
        $this->assertSame('هدیه نوروز', WalletTransaction::query()->latest('id')->value('description'));
        $this->assertStringContainsString('هدیه نوروز', $sara->history(), 'کاربر باید از شارژ باخبر شود');

        $boss->press('a')->tap('جستجوی کاربر')->send('کسی که نیست');
        $this->assertStringContainsString('پیدا نشد', $boss->screen());
    }

    public function test_wrong_amount_is_refused_at_once_and_does_not_break_the_form(): void
    {
        $sara = $this->chatter()->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, 5000, 'شارژ');
        $boss = $this->boss();
        $boss->press('a.ra:users:'.$sara->user()->id.':balance')->tap('کاهش')->send('صفر تومان');
        $this->assertStringContainsString('⚠️', $boss->screen());
        $boss->send('3000')->press('a.fs')->press('a.fs')->press('a.fy');
        $this->assertSame(2000, $sara->user()->refresh()->balance);
    }

    public function test_a_limited_role_cannot_use_admin_forms(): void
    {
        $sara = $this->chatter()->start();
        $support = $this->chatter('پشتیبان')->start();
        $this->admin('support', $support->id);
        $support->press('a.ra:users:'.$sara->user()->id.':balance');
        $this->assertNotSame('', $support->toast);
        $support->press('a.fy');
        $this->assertSame(0, $sara->user()->refresh()->balance);
        $sara->press('a.uv:'.$sara->user()->id);
        $this->assertStringNotContainsString((string) $sara->id, $sara->screen(), 'کاربر عادی نباید پنل مدیر را ببیند');
    }

    public function test_broadcast_is_typed_previewed_and_sent(): void
    {
        $sara = $this->chatter('سارا')->start();
        $ali = $this->chatter('علی')->start();
        $server = $this->server();
        Service::query()->create(['bot_id' => $this->shop->id, 'user_id' => $ali->user()->id, 'server_id' => $server->id, 'name' => 's', 'panel_username' => 'u1', 'status' => 'active', 'volume_bytes' => 1, 'days' => 1]);
        $boss = $this->boss();

        $boss->press('a.bc')->send('سلام {name} جان', ['entities' => [['type' => 'bold', 'offset' => 0, 'length' => 4]]]);
        $broadcast = Broadcast::query()->sole();
        $this->assertStringContainsString('<b>سلام</b>', (string) $broadcast->body);
        $boss->press('a.bs:'.$broadcast->id.':active');
        $boss->tap('ارسال');
        $this->assertStringContainsString('علی', $ali->screen());
        $this->assertStringNotContainsString('جان', $sara->history(), 'سارا سرویس فعال ندارد و نباید پیام بگیرد');
        $this->assertSame('done', $broadcast->refresh()->status);
        $this->assertSame(1, $broadcast->sent);
    }

    public function test_product_is_created_and_linked_to_servers_inside_the_bot(): void
    {
        $server = $this->server(['name' => 'هلند']);
        $second = $this->server(['name' => 'ترکیه']);
        Category::query()->create(['name' => 'یک‌ماهه', 'brand_id' => Brand::query()->create(['name' => 'ویژه'])->id]);
        $boss = $this->boss();
        $boss->press('a.rn:products');
        for ($i = 0; $i < 12 && ! str_contains($boss->screen(), 'همه چیز درست است'); $i++) {
            $question = $boss->screen();
            match (true) {
                str_contains($question, 'نام') => $boss->send('طلایی'),
                str_contains($question, 'دسته') => $boss->tap('یک‌ماهه'),
                str_contains($question, 'نوع') => $boss->tap('حجمی'),
                str_contains($question, 'حجم') => $boss->send('۵۰'),
                str_contains($question, 'مدت') => $boss->send('30'),
                str_contains($question, 'قیمت') => $boss->send('120000'),
                default => $boss->press('a.fs'),
            };
        }
        $boss->press('a.fy');
        $product = Product::query()->sole();
        $this->assertSame([50 * 1024 ** 3, 30, 120000], [$product->volume_bytes, $product->days, $product->price]);

        $this->assertStringContainsString('کدام سرورها', $boss->screen(), 'بعد از ساخت محصول، انتخاب سرور باز می‌شود');
        $boss->tap('▫️ هلند')->tap('▫️ ترکیه');
        $this->assertEqualsCanonicalizing([$server->id, $second->id], $product->servers()->pluck('servers.id')->all());
        $boss->tap('✅ هلند');
        $this->assertSame([$second->id], $product->servers()->pluck('servers.id')->all());

        $boss->press('a.re:products:'.$product->id)->tap('سرورها');
        $this->assertStringContainsString('✅ ترکیه', implode(' ', $boss->buttons()));

        // انتخاب اینباند برای همان سرور
        $second->update(['structure' => ['inbounds' => [['id' => 7, 'name' => 'Reality'], ['id' => 8, 'name' => 'WebSocket']]]]);
        app(InboundService::class)->sync($second);
        $boss->press('a.re:products:'.$product->id)->tap('سرورها')->tap('اینباندها')->tap('▫️ WebSocket');
        $this->assertSame('[8]', $product->servers()->first()?->getRelationValue('pivot')->getAttribute('inbounds'));
        $boss->tap('✅ WebSocket')->tap('▫️ Reality');
        $this->assertSame('[7]', $product->servers()->first()?->getRelationValue('pivot')->getAttribute('inbounds'));
        $boss->tap('بازگشت');
        $this->assertStringContainsString('کدام سرورها', $boss->screen());

        $boss->press('a.re:products:'.$product->id)->tap('قیمت')->send('99000');
        $this->assertSame(99000, $product->refresh()->price);
    }

    public function test_old_service_is_claimed_by_its_link(): void
    {
        $server = $this->server();
        $panel = new FakePanel($server);
        $old = $panel->createUser(new UserSpec(username: 'old_user', volumeBytes: 20 * 1024 ** 3, expiresAt: CarbonImmutable::now()->addDays(12), days: 30));
        FakePanel::use($server->id, 'old_user', 5 * 1024 ** 3);
        $sara = $this->chatter()->start();

        $sara->press('scl')->send('https://example.com/sub/not-a-real-one');
        $this->assertStringContainsString('⚠️', $sara->screen());
        $this->travel(21)->seconds();
        $sara->send((string) $old->subscriptionUrl);
        $service = Service::query()->sole();
        $this->assertSame($sara->user()->id, $service->user_id);
        $this->assertSame([20 * 1024 ** 3, 5 * 1024 ** 3], [$service->volume_bytes, $service->used_bytes]);

        $this->travel(21)->seconds();
        $ali = $this->chatter('علی')->start();
        $ali->press('scl')->send((string) $old->subscriptionUrl);
        $this->assertSame(1, Service::query()->count(), 'سرویسی که صاحب دارد به نفر دوم نمی‌رسد');
        $this->assertStringContainsString('⚠️', $ali->screen());
    }

    public function test_txid_is_typed_for_a_bep20_payment(): void
    {
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
        CryptoWallet::query()->create(['network' => 'bep20', 'label' => 'x', 'address' => '0x1111111111111111111111111111111111111111']);
        $method = $this->method('usdt_bep20', ['title' => 'تتر BEP20']);
        $txid = '0x'.str_repeat('ab', 32);
        $amount = '0';
        Http::fake(['bsc-dataseed.binance.org*' => function ($request) use (&$amount) {
            return Http::response(['result' => match ($request->data()['method']) {
                'eth_getTransactionReceipt' => ['status' => '0x1', 'blockNumber' => '0x10', 'logs' => [['address' => '0x55d398326f99059ff775485246999027b3197955', 'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', '0x0', '0x000000000000000000000000'.str_repeat('1', 40)], 'data' => $amount]]],
                'eth_blockNumber' => '0x40', default => ['timestamp' => '0x'.dechex(time())],
            }]);
        }]);
        $sara = $this->chatter()->start();
        $sara->press('wt')->send('200000')->press('tm:'.$method->id.':200000');
        $payment = $sara->user()->payments()->sole();
        for ($amount = '', $wei = bcmul((string) $payment->crypto_amount, bcpow('10', '18'), 0); bccomp($wei, '0') > 0; $wei = bcdiv($wei, '16', 0)) {
            $amount = dechex((int) bcmod($wei, '16')).$amount;
        }
        $amount = '0x'.str_pad($amount, 64, '0', STR_PAD_LEFT);

        $sara->send('سلام پول دادم');
        $this->assertStringContainsString('⚠️', $sara->screen(), 'متن بی‌ربط TXID نیست');
        $sara->send('https://bscscan.com/tx/'.$txid);
        $this->assertSame('paid', $payment->refresh()->status->value, $sara->screen());
        $this->assertSame(200000, $sara->user()->refresh()->balance);

        $ali = $this->chatter('علی')->start();
        $ali->press('wt')->send('200000')->press('tm:'.$method->id.':200000')->send($txid);
        $this->assertSame(0, $ali->user()->refresh()->balance, 'یک تراکنش دو بار قابل استفاده نیست');
    }

    public function test_brands_open_their_own_categories_and_a_coupon_can_be_removed(): void
    {
        $server = $this->server();
        $first = $this->product(['name' => 'پلن ایرانسل'], $server);
        $brand = Brand::query()->create(['name' => 'همراه اول']);
        $category = Category::query()->create(['name' => 'سه‌ماهه', 'brand_id' => $brand->id]);
        $this->product(['name' => 'پلن همراه', 'category_id' => $category->id], $server);
        Coupon::query()->create(['code' => 'NOWRUZ', 'type' => 'percent', 'value' => 20]);
        $sara = $this->chatter()->start();

        $sara->press('shop')->tap('همراه اول');
        $this->assertStringContainsString('پلن همراه', implode(' ', $sara->buttons()));
        $this->assertStringNotContainsString('پلن ایرانسل', implode(' ', $sara->buttons()));

        $sara->press('buy:'.$first->id);
        $order = Order::query()->sole();
        $sara->press('cpn:'.$order->id)->send('nowruz');
        $this->assertSame(80000, $order->refresh()->total);
        $sara->press('cpx:'.$order->id);
        $this->assertSame([100000, null], [$order->refresh()->total, $order->coupon_id]);
    }

    public function test_group_buttons_ignore_strangers(): void
    {
        $sara = $this->chatter()->start();
        $stranger = $this->chatter('غریبه');
        $stranger->press('a.uv:'.$sara->user()->id, ['id' => 5, 'text' => 'x', 'media' => null], '-100200');
        $this->assertNotSame('', $stranger->toast);
        $this->assertSame(0, User::query()->where('telegram_id', $stranger->id)->count());
    }
}
