<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Settings\Settings;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ApiKey;
use App\Models\BankCard;
use App\Models\Bot;
use App\Models\Brand;
use App\Models\Broadcast;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ResellerTier;
use App\Models\Server;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Resellers\ResellerService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** داده نمایشی برای دیدن پنل؛ هرگز روی نصب واقعی اجرا نشود: php artisan db:seed --class=DemoSeeder */
final class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') || Bot::query()->exists()) {
            $this->command?->warn('داده نمایشی فقط روی دیتابیس خالی و محیط غیر production ساخته می‌شود.');

            return;
        }
        mt_srand(7);
        $this->call(DatabaseSeeder::class);
        $bot = Bot::query()->create(['name' => 'نت‌آزاد', 'username' => 'netazad_bot', 'token' => '7000000001:'.Str::random(35), 'type' => 'main', 'webhook_set_at' => now(), 'last_update_at' => now()]);
        $branch = Bot::query()->create(['name' => 'سرعت‌نت', 'username' => 'soratnet_bot', 'token' => '7000000002:'.Str::random(35), 'type' => 'branch', 'webhook_set_at' => now(), 'color' => '#0ea5e9']);
        $places = collect([['آلمان', 'DE'], ['هلند', 'NL'], ['فنلاند', 'FI'], ['ترکیه', 'TR']])->map(fn (array $p, int $i): Location => Location::query()->create(['name' => $p[0], 'country' => $p[1], 'sort' => $i]));
        $can = array_fill_keys(['read', 'list', 'create', 'update', 'toggle', 'delete', 'usage', 'reset', 'subscription', 'links', 'revoke', 'on_hold'], true) + ['device_limit' => false];
        $inbounds = [['id' => 'VLESS TCP REALITY', 'name' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'port' => 443], ['id' => 'VMess WS', 'name' => 'VMess WS', 'protocol' => 'vmess', 'port' => 2087], ['id' => 'Trojan gRPC', 'name' => 'Trojan gRPC', 'protocol' => 'trojan', 'port' => 8443]];
        $servers = collect([['آلمان ۱', 0, 'marzban', '0.8.4', 'up', 41, 300], ['هلند ۱', 1, 'threexui', '3.12.0', 'up', 38, 250], ['فنلاند ۱', 2, 'marzneshin', '0.7.4', 'up', 56, null], ['ترکیه ۱', 3, 'marzban', '0.8.4', 'down', null, 120]])
            ->map(fn (array $s, int $i): Server => Server::query()->create(['name' => $s[0], 'location_id' => $places[$s[1]]->id, 'driver' => $s[2], 'driver_version' => $s[3], 'base_url' => 'https://panel'.($i + 1).'.example.com:2053', 'status' => $s[4], 'ping_ms' => $s[5], 'capacity' => $s[6], 'credentials' => ['username' => 'admin', 'password' => 'x'], 'capabilities' => $can, 'structure' => ['label' => 'Inbound', 'inbounds' => $inbounds], 'monthly_cost' => 900000, 'checked_at' => now(), 'last_error' => $s[4] === 'down' ? 'پنل در زمان مقرر پاسخ نداد.' : null]));
        $brand = Brand::query()->create(['name' => 'نت‌آزاد']);
        $categories = collect([['یک‌ماهه', '📅'], ['سه‌ماهه', '🗓'], ['نامحدود', '♾']])->map(fn (array $c, int $i): Category => Category::query()->create(['name' => $c[0], 'emoji' => $c[1], 'brand_id' => $brand->id, 'sort' => $i]));
        $products = collect([['۲۰ گیگ یک‌ماهه', 0, 'volume', 20, 30, 85000], ['۵۰ گیگ یک‌ماهه', 0, 'volume', 50, 30, 165000], ['۱۰۰ گیگ یک‌ماهه', 0, 'volume', 100, 30, 280000], ['۱۰۰ گیگ سه‌ماهه', 1, 'volume', 100, 90, 390000], ['۲۰۰ گیگ سه‌ماهه', 1, 'volume', 200, 90, 640000], ['نامحدود تک‌کاربره', 2, 'unlimited', 0, 30, 320000]])
            ->map(function (array $p, int $i) use ($categories, $servers): Product {
                $product = Product::query()->create(['name' => $p[0], 'category_id' => $categories[$p[1]]->id, 'type' => $p[2], 'volume_bytes' => $p[3] * 1024 ** 3, 'days' => $p[4], 'price' => $p[5], 'cost' => (int) ($p[5] * .35), 'sort' => $i, 'sold_count' => mt_rand(20, 200)]);
                $product->servers()->attach($servers->take(3)->pluck('id'));

                return $product;
            });
        $products[1]->update(['sale_price' => 139000, 'sale_until' => now()->addDays(4)]);
        Product::query()->create(['name' => 'تست رایگان', 'category_id' => $categories[0]->id, 'type' => 'test', 'volume_bytes' => 200 * 1024 ** 2, 'days' => 1, 'price' => 0])->servers()->attach($servers[0]->id);
        $card = BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی رضایی', 'bank' => 'ملی', 'daily_limit' => 50000000]);
        $methods = [PaymentMethod::query()->create(['gateway' => 'card', 'title' => 'کارت به کارت', 'emoji' => '💳', 'config' => ['unique' => true]]), PaymentMethod::query()->create(['gateway' => 'zarinpal', 'title' => 'پرداخت آنلاین', 'emoji' => '🟡', 'config' => ['merchant_id' => (string) Str::uuid()], 'sort' => 1]), PaymentMethod::query()->create(['gateway' => 'usdt_trc20', 'title' => 'تتر (TRC20)', 'emoji' => '🪙', 'config' => [], 'sort' => 2])];
        $names = ['سارا محمدی', 'علی کریمی', 'نگار احمدی', 'رضا حسینی', 'مهدی رحیمی', 'الهام صادقی', 'امیر قاسمی', 'فاطمه نوری', 'حسین موسوی', 'مریم جعفری', 'پویا شریفی', 'نازنین اکبری', 'کیان مرادی', 'یاسمن طاهری', 'آرش بهرامی', 'دنیا کاظمی'];
        $users = collect(range(1, 140))->map(function (int $i) use ($bot, $branch, $names): User {
            [$first, $last] = explode(' ', $names[$i % count($names)]);
            $joined = now()->subDays(mt_rand(0, 60))->subMinutes(mt_rand(0, 1400));
            $user = User::query()->create(['bot_id' => $i % 5 === 0 ? $branch->id : $bot->id, 'telegram_id' => 100000000 + $i * 73313, 'username' => $i % 3 ? 'user_'.$i : null, 'first_name' => $first, 'last_name' => $last, 'balance' => mt_rand(0, 6) > 3 ? mt_rand(1, 40) * 5000 : 0, 'last_seen_at' => now()->subMinutes(mt_rand(1, 20000)), 'phone' => $i % 4 ? null : '+98912'.mt_rand(1000000, 9999999)]);
            $user->forceFill(['created_at' => $joined])->saveQuietly();

            return $user;
        });
        $dates = collect(range(1, 330))->map(fn (): Carbon => now()->subDays((int) (60 * (mt_rand(0, 1000) / 1000) ** 1.5))->subMinutes(mt_rand(0, 1300)))->sort()->values();
        foreach (range(1, 330) as $i) {
            $user = $users[mt_rand(0, 139)];
            $product = $products[mt_rand(0, 5)];
            $at = $dates[$i - 1]->copy();
            $status = $i % 23 === 0 ? OrderStatus::Failed : ($i % 17 === 0 ? OrderStatus::Pending : OrderStatus::Completed);
            $order = Order::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'product_id' => $product->id, 'type' => 'new', 'status' => $status, 'quantity' => 1, 'subtotal' => $product->price, 'discount' => 0, 'total' => $product->price, 'cost' => $product->cost, 'lines' => [['label' => $product->name, 'amount' => $product->price]], 'paid_at' => $status === OrderStatus::Pending ? null : $at, 'completed_at' => $status === OrderStatus::Completed ? $at : null, 'error' => $status === OrderStatus::Failed ? 'پنل پاسخ نداد.' : null]);
            $order->forceFill(['created_at' => $at])->saveQuietly();
            $method = $methods[mt_rand(0, 2)];
            $payment = Payment::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'order_id' => $order->id, 'payment_method_id' => $method->id, 'gateway' => $method->gateway, 'status' => $status === OrderStatus::Pending ? ($i % 2 ? PaymentStatus::Review : PaymentStatus::Pending) : PaymentStatus::Paid, 'amount' => $product->price, 'payable_rial' => $product->price * 10, 'paid_at' => $status === OrderStatus::Pending ? null : $at, 'reference' => (string) mt_rand(100000000, 999999999), 'bank_card_id' => $method->gateway === 'card' ? $card->id : null]);
            $payment->forceFill(['created_at' => $at])->saveQuietly();
            if ($status === OrderStatus::Completed) {
                $ends = $at->copy()->addDays($product->days);
                $used = $product->volume_bytes > 0 ? (int) ($product->volume_bytes * mt_rand(2, 100) / 100) : mt_rand(1, 90) * 1024 ** 3;
                $service = Service::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'product_id' => $product->id, 'order_id' => $order->id, 'server_id' => $servers[mt_rand(0, 3)]->id, 'name' => $product->name, 'panel_username' => 'u'.$order->id.'_'.Str::lower(Str::random(5)), 'panel_id' => 'demo'.$i, 'volume_bytes' => $product->volume_bytes, 'used_bytes' => $used, 'days' => $product->days, 'expires_at' => $ends, 'status' => $ends->isPast() ? 'expired' : ($product->volume_bytes > 0 && $used >= $product->volume_bytes ? 'limited' : 'active'), 'links' => ['vless://demo@example.com:443#demo'], 'price_paid' => $product->price, 'online_at' => now()->subMinutes(mt_rand(1, 4000)), 'synced_at' => now(), 'auto_renew' => $i % 6 === 0]);
                $order->update(['service_id' => $service->id]);
            }
        }
        foreach ([['سرویسم از صبح وصل نمی‌شود', 'open', 'high'], ['رسید کارت به کارت فرستادم', 'waiting', 'normal'], ['تغییر لوکیشن به آلمان', 'answered', 'normal'], ['درخواست فاکتور رسمی', 'closed', 'low']] as $i => [$subject, $status, $priority]) {
            $ticket = Ticket::query()->create(['bot_id' => $bot->id, 'user_id' => $users[$i * 3]->id, 'department_id' => $i % 3 + 1, 'subject' => $subject, 'status' => $status, 'priority' => $priority, 'last_reply_at' => now()->subMinutes(15 + $i * 90)]);
            $ticket->messages()->create(['sender' => 'user', 'sender_name' => $users[$i * 3]->displayName(), 'body' => $subject.".\nلطفاً راهنمایی کنید.", 'created_at' => now()->subMinutes(120 + $i * 90)]);
            $status !== 'open' && $ticket->messages()->create(['sender' => 'admin', 'sender_name' => 'پشتیبانی', 'body' => "سلام، وقت شما بخیر 🌹\nدر حال بررسی هستیم و همین‌جا خبر می‌دهیم.", 'created_at' => now()->subMinutes(60 + $i * 90)]);
        }
        foreach ([['YALDA', 20], ['NOWRUZ', 15]] as [$code, $percent]) {
            Coupon::query()->create(['code' => $code, 'type' => 'percent', 'value' => $percent, 'usage_limit' => 200, 'used_count' => mt_rand(5, 90)]);
        }
        Campaign::query()->create(['type' => 'wheel', 'name' => 'گردونه یلدا', 'budget' => 2000000, 'config' => ['limit' => 'daily', 'prizes' => [['label' => '۱۰ هزار تومان', 'type' => 'balance', 'value' => 10000, 'weight' => 10], ['label' => 'پوچ', 'type' => 'nothing', 'value' => 0, 'weight' => 60]]]]);
        Broadcast::query()->create(['bot_id' => $bot->id, 'title' => 'جشنواره یلدا', 'body' => "🍉 <b>یلدا مبارک!</b>\n\nتا جمعه با کد <code>YALDA</code> ۲۰٪ تخفیف بگیرید.", 'status' => 'done', 'total' => 112, 'sent' => 104, 'failed' => 1, 'blocked' => 7, 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2)]);
        $reseller = app(ResellerService::class)->create($users[2], ['tier_id' => ResellerTier::query()->orderBy('min_sales')->skip(1)->value('id'), 'title' => 'فروشگاه پارسا']);
        $users[2]->update(['balance' => 1450000]);
        Bot::query()->create(['name' => 'پارسا VPN', 'username' => 'parsavpn_bot', 'token' => '7000000003:'.Str::random(35), 'type' => 'reseller', 'reseller_id' => $reseller->id, 'webhook_set_at' => now(), 'color' => '#10b981']);
        app(ResellerService::class)->syncAccess($reseller);
        ApiKey::issue(['name' => 'سایت ووکامرس', 'abilities' => ['*']]);
        setting('general.brand') === 'نت‌آزاد' || app(Settings::class)->set('general.brand', 'نت‌آزاد');
    }
}
