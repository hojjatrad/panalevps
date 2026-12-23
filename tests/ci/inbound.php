<?php

declare(strict_types=1);

/* اینباند Reality روی پنل تازه‌نصب X-UI می‌سازد تا کاربر جایی برای ساخته شدن داشته باشد؛ خود همین ساخت هم آزموده می‌شود. */

use App\Models\Server;
use App\Services\Vpn\InboundService;
use App\Vpn\Detect\SmartConnector;
use App\Vpn\PanelException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'APP_INSTALLED' => 'true', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Artisan::call('migrate', ['--force' => true]);
$found = app(SmartConnector::class)->connect(['url' => $argv[1], 'username' => $argv[2], 'password' => $argv[3]]);
if (! $found['ok']) {
    echo "✘ اتصال: {$found['message']} {$found['hint']}\n";
    exit(1);
}
echo "✔ تشخیص: {$found['driver']} {$found['version']}\n";
$server = Server::query()->create(['name' => 'ci', 'driver' => $found['driver'], 'base_url' => $found['url'], 'credentials' => ['username' => $argv[2], 'password' => $argv[3]], 'capabilities' => $found['capabilities'], 'structure' => $found['structure']]);
$inbounds = app(InboundService::class);
// روی X-UI اصلی با Xray قدیمی، Reality باید رد شود؛ وگرنه Xray دیگر بالا نمی‌آید
$old = preg_match('/^Xray 1\.[0-7]\./', (string) $found['version']) === 1;
foreach (['vless_reality', 'vmess_ws'] as $preset) {
    try {
        $made = $inbounds->create($server, ['preset' => $preset, 'name' => 'ci-'.$preset]);
        echo ($old && $preset === 'vless_reality' ? '✘' : '✔')." اینباند {$preset} ساخته شد: شناسه {$made->remote_id} پورت {$made->port}\n";
        if ($old && $preset === 'vless_reality') {
            exit(1);
        }
    } catch (PanelException $e) {
        echo ($old && $e->kind === 'unsupported' ? '✔' : '✘')." {$preset} رد شد: {$e->getMessage()}\n";
        if (! $old || $e->kind !== 'unsupported') {
            exit(1);
        }
    }
}
