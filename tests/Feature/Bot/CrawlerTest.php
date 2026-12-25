<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Enums\TxType;
use App\Models\BankCard;
use App\Models\Campaign;
use App\Models\Coupon;
use App\Models\CryptoWallet;
use App\Models\GiftCard;
use App\Models\Product;
use App\Models\RequiredChannel;
use App\Models\Reseller;
use App\Models\Server;
use App\Models\Service;
use App\Models\StockItem;
use App\Models\TrackingLink;
use App\Panel\ResourceRegistry;
use App\Services\Orders\OrderService;
use App\Services\Resellers\ResellerService;
use App\Services\Support\TicketService;
use App\Services\Vpn\InboundService;
use App\Services\WalletService;
use App\Telegram\BotRouter;
use Illuminate\Support\Facades\Http;
use Tests\BotTestCase;
use Tests\Support\Chatter;
use Tests\Support\FakePanel;

/**
 * خزنده: هر دکمه‌ای را که دیده می‌شود می‌زند و دکمه‌های صفحه بعد را هم به صف اضافه می‌کند.
 * اگر حتی یک صفحه خطا بدهد، بی‌پاسخ بماند یا تلگرام آن را رد کند، تست می‌افتد.
 */
final class CrawlerTest extends BotTestCase
{
    /** داده‌ای که همه بخش‌ها چیزی برای نشان دادن داشته باشند. */
    private function world(): Chatter
    {
        $this->settings(['services.gb_price' => 1000, 'services.day_price' => 500, 'services.user_transfer' => true, 'services.user_location' => true, 'wallet.transfer' => true, 'loyalty.enabled' => true, 'bot.terms' => 'قوانین <b>ما</b> & شما', 'general.support' => '@help']);
        $server = $this->server(['location_id' => $this->location()->id]);
        $second = $this->server(['name' => 'فنلاند <۱>', 'location_id' => $this->location('فنلاند', 'FI')->id]);
        $product = $this->product(['description' => 'سرعت بالا & پایدار <تست>', 'quantity_discounts' => [['min' => 3, 'percent' => 10]]], $server);
        $product->servers()->attach($second);
        $this->product(['name' => 'دلخواه', 'type' => 'custom', 'price' => 0, 'volume_bytes' => 0, 'days' => 0, 'custom' => ['gb_price' => 2000, 'day_price' => 0, 'min_gb' => 10, 'max_gb' => 100, 'min_days' => 30, 'max_days' => 90]], $server);
        $this->product(['name' => 'تست', 'type' => 'test', 'price' => 0, 'volume_bytes' => 100 * 1024 ** 2, 'days' => 1], $server);
        $this->method('card', ['title' => 'کارت به کارت']);
        $this->method('stars', ['title' => 'ستاره', 'config' => ['toman_per_star' => 1500]]);
        $this->method('usdt_trc20', ['title' => 'تتر']);
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
        Http::fake(['api.trongrid.io/*' => Http::response(['data' => []])]);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        CryptoWallet::query()->create(['network' => 'trc20', 'label' => 'تتر', 'address' => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE']);
        Coupon::query()->create(['code' => 'NOWRUZ', 'type' => 'percent', 'value' => 20]);
        GiftCard::query()->create(['code' => 'GIFT12345', 'amount' => 5000]);
        TrackingLink::query()->create(['bot_id' => $this->shop->id, 'code' => 'ads1', 'name' => 'تبلیغ کانال']);
        RequiredChannel::query()->create(['title' => 'کانال', 'chat_id' => '@channel']);
        StockItem::query()->create(['product_id' => $product->id, 'content' => 'vless://x']);
        Campaign::query()->create(['type' => 'wheel', 'name' => 'گردونه', 'budget' => 100000, 'config' => ['limit' => 'daily', 'prizes' => [['label' => 'پوچ', 'type' => 'nothing', 'value' => 0, 'weight' => 1]]]]);
        Campaign::query()->create(['type' => 'join_reward', 'name' => 'عضویت', 'budget' => 1000, 'config' => ['chat_id' => '@ourchannel', 'amount' => 300]]);
        Campaign::query()->create(['type' => 'lottery', 'name' => 'قرعه‌کشی', 'config' => ['min_order' => 1000, 'winners' => 1, 'amount' => 300]]);

        FakePanel::$inbounds = [['id' => 1, 'name' => 'Reality <b>', 'protocol' => 'vless', 'port' => 443], ['id' => 2, 'name' => 'WS & CDN', 'protocol' => 'vmess', 'port' => 80]];
        Server::query()->get()->each(fn (Server $s): int => app(InboundService::class)->refresh($s));
        $sara = $this->chatter('سارا <b>&')->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, 5000000, 'شارژ');
        $orders = app(OrderService::class);
        foreach (['active', 'limited', 'expired'] as $status) {
            $orders->pay($orders->buy($sara->user(), Product::query()->findOrFail($product->id), [])->load('user.bot'));
            $status !== 'active' && Service::query()->latest('id')->firstOrFail()->update(['status' => $status]);
        }
        app(TicketService::class)->open($sara->user(), null, 'سلام <b>مشکل</b> دارم');
        app(ResellerService::class)->create($this->chatter('نماینده')->start()->user(), ['can_have_sub' => true]);

        return $sara;
    }

    /** @return array<string,int> فعل‌های زده‌شده */
    private function crawl(Chatter $who, string $first, int $limit): array
    {
        $queue = [[$first, null]];
        $seen = [];
        $visited = [];
        $presses = 0;
        while ($queue !== [] && $presses < $limit) {
            [$data, $message] = array_shift($queue);
            $presses++;
            // پیامی که حذف شده دیگر دکمه‌ای برای زدن ندارد
            $who->press($data, $message !== null && isset($who->messages()[$message['id']]) ? $who->messages()[$message['id']] : null);
            $visited[explode(':', $data)[0]] = ($visited[explode(':', $data)[0]] ?? 0) + 1;
            foreach (array_slice($who->messages(), -2) as $screen) {
                foreach ($screen['keyboard']['inline_keyboard'] ?? [] as $row) {
                    foreach ($row as $button) {
                        $next = $button['callback_data'] ?? null;
                        // نمونه‌های هم‌نوع (مثلاً ده تمدید) یک بار کافی است؛ برای بخش‌های مدیریت نوع بخش هم مهم است
                        // ولی هر دکمه منو، محصول، سرویس، کمپین و روش پرداخت رفتار خودش را دارد و جدا زده می‌شود
                        $shape = $next === null ? '' : (preg_match('/^(b|p|buy|sv|sr|st|cpv|cps|cpj|pm|tm|os|ho):/', $next) === 1 ? $next : (string) preg_replace('/:\d+(?=:|$)/', ':#', $next));
                        if ($next !== null && ! isset($seen[$shape])) {
                            $seen[$shape] = true;
                            $queue[] = [$next, $screen];
                        }
                    }
                }
            }
        }

        return $visited;
    }

    public function test_every_customer_button_works(): void
    {
        $visited = $this->crawl($this->world(), 'menu', 900);
        // کاربر بی‌پول به‌جای پرداخت از کیف پول، روش‌های پرداخت را می‌بیند
        $visited += $this->crawl($this->chatter('علی')->start(), 'menu', 900);
        $customer = array_filter(app(BotRouter::class)->verbs(), fn (string $v): bool => $v !== 'a' && ! str_starts_with($v, 'a.'));
        // دکمه‌هایی که فقط بعد از یک پیام متنی یا پرداخت دیده می‌شوند تست جدا دارند؛ ZzCoverageTest همه را با هم می‌شمارد
        $this->assertGreaterThan(50, count(array_intersect($customer, array_keys($visited))));
    }

    public function test_every_reseller_button_works(): void
    {
        $this->world();
        $reseller = Reseller::query()->with('user')->sole();
        $visited = $this->crawl($this->chatter('نماینده', null, $reseller->user->telegram_id), 'rs', 400);
        $this->assertArrayHasKey('rsb', $visited);
        $this->assertArrayHasKey('rss', $visited);
    }

    public function test_every_admin_button_works(): void
    {
        $this->world();
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $visited = $this->crawl($boss, 'a', 4000);
        $admin = array_filter(app(BotRouter::class)->verbs(), fn (string $v): bool => str_starts_with($v, 'a.'));
        $missing = array_diff($admin, array_keys($visited));
        // این فعل‌ها فقط بعد از یک مرحله متنی یا از پیام اعلان دیده می‌شوند و تست جدا دارند
        $this->assertEmpty(array_diff($missing, ['a.pv', 'a.pa', 'a.pr', 'a.prc', 'a.prx', 'a.bs', 'a.bt', 'a.bg', 'a.sv', 'a.qa', 'a.qr', 'a.tq', 'a.fo', 'a.fs', 'a.fy', 'a.ov', 'a.uv', 'a.ri']), 'نرسید: '.implode(' ', $missing));
        $this->assertGreaterThan(20, count(array_filter(app(ResourceRegistry::class)->all(), fn (string $r): bool => $r::inBot())));
    }
}
