<?php

declare(strict_types=1);

/*
 * فروشگاه آماده برای تست از بیرون: ربات، مرزبان واقعی (با تشخیص خودکار)، یک محصول، کلید API و وب‌هوک.
 * اجرا: php tests/ci/shop.php <آدرس مرزبان> <کاربر> <رمز> <آدرس وب‌هوک>
 */

use App\Models\ApiKey;
use App\Models\Bot;
use App\Models\Location;
use App\Models\Product;
use App\Models\Server;
use App\Models\WebhookEndpoint;
use App\Services\Vpn\InboundService;
use App\Vpn\Detect\SmartConnector;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $url, $user, $password, $hook] = $argv;
$found = app(SmartConnector::class)->connect(['url' => $url, 'username' => $user, 'password' => $password]);
if (! $found['ok'] || $found['driver'] !== 'marzban') {
    fwrite(STDERR, 'مرزبان تشخیص داده نشد: '.json_encode($found, JSON_UNESCAPED_UNICODE)."\n");
    exit(1);
}
fwrite(STDERR, "پنل: {$found['driver']} {$found['version']}\n");
$bot = Bot::query()->create(['name' => 'فروشگاه آزمایشی', 'username' => 'ci_shop_bot', 'token' => '1234567890:'.str_repeat('A', 35), 'type' => 'main']);
$server = Server::query()->create([
    'name' => 'آلمان ۱', 'location_id' => Location::query()->create(['name' => 'آلمان', 'country' => 'DE'])->id, 'driver' => $found['driver'], 'driver_version' => $found['version'], 'base_url' => $found['url'],
    'credentials' => ['username' => $user, 'password' => $password], 'capabilities' => $found['capabilities'], 'structure' => $found['structure'], 'status' => 'up',
]);
app(InboundService::class)->sync($server);
$product = Product::query()->create(['name' => '۳۰ گیگ یک‌ماهه', 'type' => 'volume', 'volume_bytes' => 30 * 1024 ** 3, 'days' => 30, 'price' => 120000]);
$product->servers()->attach($server);
[, $key] = ApiKey::issue(['name' => 'سایت', 'abilities' => ['shop.sell'], 'bot_id' => $bot->id, 'rate_limit' => 600]);
WebhookEndpoint::query()->create(['name' => 'سایت', 'url' => $hook, 'secret' => 'ci-webhook-secret', 'events' => ['order.completed', 'order.refunded'], 'bot_id' => $bot->id]);
echo json_encode(['key' => $key, 'product' => $product->id]);
