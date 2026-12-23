<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Core\Environment\Environment;
use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Models\Bot;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** وضعیت سلامت سیستم برای صفحه وضعیت پنل و دستور doctor. */
final class HealthService
{
    public static function beat(string $name): void
    {
        Cache::put('heartbeat:'.$name, time(), 86400);
    }

    /** هر دقیقه یک کار آزمایشی به صف می‌رود؛ اگر چند دقیقه اجرا نشده باشد، کارگرها از کار افتاده‌اند. */
    public static function queueStalled(): bool
    {
        return (int) Cache::get('heartbeat:queue') < time() - 180;
    }

    /** @return list<array{key:string,label:string,status:string,value:string,hint:string}> */
    public function checks(): array
    {
        $out = [];
        $add = function (string $key, string $label, string $status, string $value, string $hint = '') use (&$out): void {
            $out[] = compact('key', 'label', 'status', 'value', 'hint');
        };
        $cron = (int) Cache::get('heartbeat:schedule');
        $add('cron', 'کران‌جاب', $cron > time() - 180 ? 'ok' : 'fail', $cron > 0 ? Fa::ago(now()->setTimestamp($cron)) : 'هنوز اجرا نشده', $cron > time() - 180 ? '' : 'این دستور را هر دقیقه اجرا کنید: '.Environment::cronCommand());
        $queue = (int) Cache::get('heartbeat:queue');
        $sync = config('queue.default') === 'sync';
        $add('queue', 'صف کارها', $sync ? 'warn' : ($queue > time() - 300 ? 'ok' : 'fail'), $sync ? 'بدون صف' : config('queue.default').' • '.($queue > 0 ? Fa::ago(now()->setTimestamp($queue)) : 'هنوز اجرا نشده'), $sync || $queue > time() - 300 ? '' : 'کارگر صف اجرا نمی‌شود. روی هاست با کران و روی سرور با Supervisor اجرا می‌شود.');
        try {
            $started = microtime(true);
            DB::select('select 1');
            $add('db', 'دیتابیس', 'ok', DB::getDriverName().' • '.Fa::digits((string) round((microtime(true) - $started) * 1000, 1)).' ms');
        } catch (Throwable $e) {
            $add('db', 'دیتابیس', 'fail', 'قطع', $e->getMessage());
        }
        $redis = Environment::redisAvailable();
        $add('redis', 'Redis', $redis ? 'ok' : 'warn', $redis ? 'وصل' : 'در دسترس نیست', $redis ? '' : 'سیستم با کش فایل و صف دیتابیس کار می‌کند. برای فروش زیاد Redis توصیه می‌شود.');
        $free = (float) @disk_free_space(storage_path());
        $add('disk', 'فضای خالی دیسک', $free > 1024 ** 3 ? 'ok' : ($free > 200 * 1024 ** 2 ? 'warn' : 'fail'), Fa::bytes($free), $free > 1024 ** 3 ? '' : 'بکاپ‌های قدیمی و لاگ‌ها را پاک کنید.');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $add('https', 'SSL دامنه', $https ? 'ok' : 'fail', (string) config('app.url'), $https ? '' : 'تلگرام بدون HTTPS وب‌هوک را قبول نمی‌کند. SSL را فعال و APP_URL را اصلاح کنید.');
        $add('debug', 'حالت اشکال‌زدایی', config('app.debug') ? 'fail' : 'ok', config('app.debug') ? 'روشن' : 'خاموش', config('app.debug') ? 'APP_DEBUG=false بگذارید؛ حالا خطاها جزئیات سیستم را به بازدیدکننده نشان می‌دهند.' : '');
        $bots = Bot::query()->where('is_active', true)->count();
        $silent = Bot::query()->where('is_active', true)->whereNull('webhook_set_at')->count();
        $add('webhook', 'وب‌هوک ربات‌ها', $silent > 0 || $bots === 0 ? 'fail' : 'ok', Fa::digits($bots - $silent).' از '.Fa::digits($bots), $silent > 0 ? 'از بخش ربات‌ها «ثبت وب‌هوک» را بزنید.' : ($bots === 0 ? 'هنوز رباتی اضافه نشده است.' : ''));
        $down = Server::query()->active()->where('status', 'down')->pluck('name')->all();
        $add('servers', 'سرورهای VPN', $down === [] ? 'ok' : 'fail', $down === [] ? 'همه وصل' : Fa::digits(count($down)).' قطع', implode('، ', $down));
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count() : 0;
        $add('failed', 'کارهای ناموفق ۲۴ ساعت', $failed === 0 ? 'ok' : 'warn', Fa::digits($failed), $failed === 0 ? '' : 'جزئیات در لاگ سیستم است.');

        return $out;
    }

    /** @return array<string,string> */
    public function info(): array
    {
        $size = 0;
        try {
            $size = array_sum(array_map(fn (array $t): int => (int) ($t['size'] ?? 0), Schema::getTables(DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName())));
        } catch (Throwable) {
            // بعضی هاست‌ها دسترسی information_schema ندارند
        }

        return [
            'نسخه سیستم' => (string) config('platform.version'), 'محیط' => Environment::LABELS[Environment::kind()] ?? '', 'PHP' => PHP_VERSION, 'لاراول' => app()->version(), 'دیتابیس' => DB::getDriverName().' '.preg_replace('/-.*$/', '', DB::connection()->getServerVersion()), 'حجم دیتابیس' => Fa::bytes($size),
            'کش' => (string) config('cache.default'), 'نشست' => (string) config('session.driver'), 'صف' => (string) config('queue.default'), 'پردازش ربات' => config('platform.telegram.processing') === 'queue' ? 'در صف' : 'همان لحظه', 'سقف آپلود' => (string) ini_get('upload_max_filesize'), 'حافظه PHP' => (string) ini_get('memory_limit'),
        ];
    }

    /**
     * آخرین خط‌های لاگ، بدون توکن ربات‌ها.
     *
     * @return list<array{level:string,date:string,text:string}>
     */
    public function log(int $limit = 60): array
    {
        $files = glob(storage_path('logs/*.log')) ?: [];
        usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        if ($files === []) {
            return [];
        }
        $handle = fopen($files[0], 'rb');
        if ($handle === false) {
            return [];
        }
        fseek($handle, -min(262144, (int) filesize($files[0])), SEEK_END);
        $text = (string) stream_get_contents($handle);
        fclose($handle);
        preg_match_all('/^\[(\d{4}-\d\d-\d\d[ T][\d:]{8})[^\]]*\] \w+\.(\w+): (.*)$/m', $text, $m, PREG_SET_ORDER);
        $rows = array_map(fn (array $r): array => ['level' => strtolower($r[2]), 'date' => Jalali::format(CarbonImmutable::parse($r[1], 'UTC')), 'text' => mb_substr((string) preg_replace('/\b\d{6,12}:[A-Za-z0-9_-]{30,}\b/', '***', $r[3]), 0, 600)], array_slice(array_reverse($m), 0, $limit));

        return array_values($rows);
    }
}
