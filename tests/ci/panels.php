<?php

declare(strict_types=1);

/*
 * همه کارهای یک درایور روی نرم‌افزار واقعی: تشخیص، ساخت، تمدید، خاموش و روشن، تعویض لینک، فهرست و حذف.
 *
 *   php tests/ci/panels.php '{"url":"http://127.0.0.1:8000","username":"admin","password":"…"}' marzban
 *
 * متغیر CONNECT یک دستور است که باید با کانفیگ کاربر واقعاً وصل شود؛ {file} جای مسیر فایل کانفیگ است.
 */

use App\Models\Server;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\SmartConnector;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;

foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'APP_INSTALLED' => 'true', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$in = json_decode($argv[1], true, 16, JSON_THROW_ON_ERROR);
$expected = $argv[2];
const GB = 1024 ** 3;
$failed = 0;
$check = function (string $label, bool $ok, mixed $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    $text = is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($ok ? '✔ ' : '✘ ').$label.($text !== '' && $text !== 'null' ? '  → '.mb_strimwidth(str_replace("\n", '⏎', $text), 0, 330, '…') : '')."\n";
};
$try = function (string $label, callable $work) use ($check): mixed {
    try {
        return $work();
    } catch (Throwable $e) {
        $check($label, false, $e::class.': '.$e->getMessage().($e instanceof PanelException ? " [{$e->kind}] {$e->hint}" : ' @'.basename($e->getFile()).':'.$e->getLine()));

        return null;
    }
};
$http = function (?string $url): array {
    if ($url === null) {
        return [0, ''];
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true, 'header' => 'User-Agent: v2rayNG/1.8'], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));

    return [(int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0), (string) $body];
};

$connector = app(SmartConnector::class);
$found = $connector->connect(isset($in['ssh_host']) ? $in + ['driver' => $expected] : $in);
if (! $found['ok']) {
    $check('اتصال', false, "{$found['kind']}: {$found['message']} {$found['hint']}");
    exit(1);
}
$check('نوع پنل خودکار پیدا شد', $found['driver'] === $expected, "{$found['driver']} {$found['version']}، اطمینان {$found['confidence']}٪");
$inbounds = array_column($found['structure']['inbounds'] ?? [], 'id');
if ($inbounds !== []) {
    $check('ساختار خوانده شد', true, array_column($found['structure']['inbounds'], 'name'));
}
if (isset($in['password']) || isset($in['ssh_password'])) {
    $bad = $connector->connect([...$in, isset($in['password']) ? 'password' : 'ssh_password' => 'wrong', 'driver' => $expected]);
    $check('رمز اشتباه درست تشخیص داده شد', ! $bad['ok'] && $bad['kind'] === 'auth', ($bad['kind'] ?? '').': '.($bad['message'] ?? ''));
}
$server = new Server(['name' => 'ci', 'driver' => $found['driver'], 'base_url' => $found['url'], 'options' => ['insecure_tls' => $found['insecure_tls']] + ($in['options'] ?? []), 'credentials' => array_diff_key($in, ['url' => 1, 'options' => 1])]);
$server->id = 1;
$server->capabilities = $found['capabilities'];
$server->structure = $found['structure'];
$driver = app(PanelRegistry::class)->for($server);
$can = fn (string $c): bool => $server->can($c);
$limits = $driver->enforcesLimits();

$name = 'pv'.random_int(10000, 99999);
$until = CarbonImmutable::now()->addDays(30)->startOfMinute();
$near = fn (?PanelUser $u, int $volume, CarbonImmutable $end): bool => $u !== null && abs($u->volumeBytes - $volume) < GB / 100 && $u->expiresAt !== null && abs($u->expiresAt->getTimestamp() - $end->getTimestamp()) <= 86400;
$user = $try('ساخت کاربر', fn (): PanelUser => $driver->createUser(new UserSpec($name, 30 * GB, $until, 30, false, 2, $inbounds, true, 12345, 'تست خودکار')));
if ($user === null) {
    exit(1);
}
$id = $user->id;
$made = $user;
$user = $try('خواندن کاربر', fn (): PanelUser => $driver->getUser($id));
$check('کاربر ساخته و خوانده شد', $user?->status === 'active' && (! $limits || $near($user, 30 * GB, $until)), ['حجم' => $user?->volumeBytes, 'انقضا' => $user?->expiresAt?->toDateTimeString(), 'وضعیت' => $user?->status]);
if ($can('links')) {
    $check('کانفیگ دارد', ($made->links ?: $user?->links ?? []) !== [], ($made->links ?: $user?->links ?? [])[0] ?? '');
}
if ($can('subscription')) {
    [$status, $body] = $http($user?->subscriptionUrl);
    $check('لینک اشتراک باز می‌شود', $status === 200 && (strlen($body) > 20 || getenv('EMPTY_SUB') !== false), $user?->subscriptionUrl.' → '.$status.'، '.strlen($body).' بایت');
}

$connect = (string) getenv('CONNECT');
$connects = function (PanelUser $u) use ($connect): bool {
    file_put_contents($file = sys_get_temp_dir().'/client.conf', ($u->links[0] ?? '')."\n");
    exec('timeout 45 bash -c '.escapeshellarg(str_replace('{file}', $file, $connect)).' 2>&1', $out, $code);
    $GLOBALS['connect_log'] = implode(' / ', array_slice($out, -4));

    return $code === 0;
};
if ($connect !== '') {
    $check('کلاینت واقعی با این کانفیگ وصل شد', $connects($made), $GLOBALS['connect_log']);
}

$later = $until->addDays(15);
if ($can('update')) {
    $try('تمدید', fn (): PanelUser => $driver->updateUser($id, new UserSpec($name, 50 * GB, $later, 45, inbounds: $inbounds, deviceLimit: 3)));
    $user = $try('خواندن بعد از تمدید', fn (): PanelUser => $driver->getUser($id));
    $check('تمدید حجم و زمان', ! $limits || $near($user, 50 * GB, $later), ['حجم' => $user?->volumeBytes, 'انقضا' => $user?->expiresAt?->toDateTimeString()]);
}
if ($can('toggle')) {
    $try('خاموش کردن', function () use ($driver, $id): bool {
        $driver->setEnabled($id, false);

        return true;
    });
    $off = $try('خواندن', fn (): PanelUser => $driver->getUser($id));
    if ($connect !== '') {
        $check('کاربر خاموش واقعاً وصل نمی‌شود', ! $connects($made), $GLOBALS['connect_log']);
    }
    $try('روشن کردن', function () use ($driver, $id): bool {
        $driver->setEnabled($id, true);

        return true;
    });
    $on = $try('خواندن', fn (): PanelUser => $driver->getUser($id));
    $check('خاموش و روشن', $off?->status === 'disabled' && $on?->status === 'active', [$off?->status, $on?->status]);
    if ($connect !== '') {
        $check('بعد از روشن شدن دوباره وصل می‌شود', $connects($made), $GLOBALS['connect_log']);
    }
}
if ($can('reset')) {
    $try('صفر کردن مصرف', function () use ($driver, $id): bool {
        $driver->resetUsage($id);

        return true;
    });
    $check('مصرف صفر شد', $driver->getUser($id)->usedBytes === 0);
}
if ($can('revoke')) {
    $old = $driver->getUser($id);
    sleep(2);
    $new = $try('تعویض لینک', fn (): PanelUser => $driver->revoke($id));
    if ($new !== null) {
        $id = $new->id;
        $check('لینک یا رمز عوض شد', $new->subscriptionUrl !== $old->subscriptionUrl || $new->links !== ($old->links ?: $made->links), [mb_substr((string) $old->subscriptionUrl, -18), mb_substr((string) $new->subscriptionUrl, -18)]);
        if ($can('subscription')) {
            sleep(1);
            $check('لینک قبلی از کار افتاد و لینک تازه کار می‌کند', $http($old->subscriptionUrl)[0] !== 200 && $http($driver->getUser($id)->subscriptionUrl)[0] === 200);
        }
        if ($connect !== '') {
            $check('رمز قبلی دیگر وصل نمی‌شود و رمز تازه وصل می‌شود', ! $connects($made) && $connects($new), $GLOBALS['connect_log']);
        }
    }
}
if ($can('list')) {
    $all = $try('فهرست کاربران', fn (): array => iterator_to_array($driver->listUsers(), false)) ?? [];
    $check('در فهرست کاربران هست', count(array_filter($all, fn (PanelUser $u): bool => $u->id === $id)) === 1, count($all).' کاربر');
}
if ($can('on_hold')) {
    $hold = $try('شروع از اولین اتصال', fn (): PanelUser => $driver->createUser(new UserSpec($name.'h', 5 * GB, null, 30, true, 0, $inbounds)));
    if ($hold !== null) {
        $hold = $driver->getUser($hold->id);
        $check('زمان با اولین اتصال شروع می‌شود', $hold->status === 'on_hold' && $hold->expiresAt === null, $hold->status);
        $driver->deleteUser($hold->id);
    }
}
$free = $try('نامحدود', fn (): PanelUser => $driver->createUser(new UserSpec($name.'u', 0, null, 0, false, 0, $inbounds)));
if ($free !== null) {
    $free = $driver->getUser($free->id);
    $check('حجم و زمان نامحدود', $free->volumeBytes === 0 && ($free->expiresAt === null || $free->expiresAt->year >= 2090) && $free->status === 'active', ['حجم' => $free->volumeBytes, 'انقضا' => $free->expiresAt?->toDateString(), 'وضعیت' => $free->status]);
    $driver->deleteUser($free->id);
}
$try('حذف', function () use ($driver, $id): bool {
    $driver->deleteUser($id);

    return true;
});
$kind = null;
try {
    $driver->getUser($id);
} catch (PanelException $e) {
    $kind = $e->kind;
}
$check('کاربر حذف شد', $kind === 'not_found', (string) $kind);
if ($connect !== '') {
    $check('کاربر حذف‌شده وصل نمی‌شود', ! $connects($made), $GLOBALS['connect_log']);
}
$steps = $connector->selfTest($server);
$check('تست خودکار پنل مدیریت', ! in_array(false, array_column($steps, 'ok'), true), array_map(fn (array $s): string => $s['step'].': '.$s['message'], $steps));
echo $failed === 0 ? "✔ {$expected}: همه موارد موفق\n" : "✘ {$expected}: {$failed} خطا\n";
exit($failed === 0 ? 0 : 1);
