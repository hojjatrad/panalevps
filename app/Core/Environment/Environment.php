<?php

declare(strict_types=1);

namespace App\Core\Environment;

use Illuminate\Contracts\Config\Repository;
use Predis\PredisException;
use RedisException;
use Throwable;

/** تشخیص محیط اجرا (cPanel، DirectAdmin، Plesk، Docker یا VPS) و انتخاب جایگزین برای امکانات ناموجود. */
final class Environment
{
    public const LABELS = ['cpanel' => 'هاست cPanel', 'directadmin' => 'هاست DirectAdmin', 'plesk' => 'هاست Plesk', 'docker' => 'داکر', 'vps' => 'سرور مجازی یا اختصاصی', 'shared' => 'هاست اشتراکی'];

    /** نتیجه بررسی Redis در این پردازه */
    private static ?bool $redis = null;

    public static function kind(): string
    {
        return match (true) {
            @is_file('/.dockerenv') => 'docker',
            @is_dir('/usr/local/cpanel') || @is_dir('/opt/cpanel') => 'cpanel',
            @is_dir('/usr/local/directadmin') => 'directadmin',
            @is_dir('/usr/local/psa') || @is_dir('/opt/psa') => 'plesk',
            str_contains(base_path(), '/public_html') || (string) ini_get('open_basedir') !== '' => 'shared',
            default => 'vps',
        };
    }

    public static function isSharedHost(): bool
    {
        return in_array(self::kind(), ['cpanel', 'directadmin', 'plesk', 'shared'], true);
    }

    public static function canExec(string $function = 'proc_open'): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists($function) && ! in_array($function, $disabled, true);
    }

    /** مسیر PHP خط فرمان؛ روی cPanel با PHP وب فرق دارد و باید در کران‌جاب درست نوشته شود. */
    public static function phpBinary(): string
    {
        $short = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;
        $dotted = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        // PHP_BINDIR پوشه همان PHP وب است؛ فقط در /usr/bin ممکن است php به نسخه دیگری اشاره کند
        $shared = in_array(PHP_BINDIR, ['', '/usr/bin', '/bin'], true);
        $candidates = [
            PHP_BINDIR."/php{$dotted}", ...($shared ? [] : [PHP_BINDIR.'/php']), "/opt/cpanel/ea-php{$short}/root/usr/bin/php", "/usr/local/php{$short}/bin/php", "/opt/plesk/php/{$dotted}/bin/php",
            "/opt/alt/php{$short}/usr/bin/php", "/usr/bin/php{$dotted}", '/usr/local/bin/php', '/usr/bin/php',
        ];
        foreach ($candidates as $path) {
            if (@is_executable($path)) {
                return $path;
            }
        }

        // با open_basedir وجود فایل‌ها دیده نمی‌شود؛ پس به مسیر خود PHP اعتماد می‌شود
        return self::kind() === 'cpanel' ? '/usr/local/bin/php' : ($shared ? 'php' : PHP_BINDIR.'/php');
    }

    public static function cronCommand(): string
    {
        return '* * * * * cd '.escapeshellarg(base_path()).' && '.self::phpBinary().' artisan schedule:run >> /dev/null 2>&1';
    }

    /**
     * مقدارهای auto در env. را با توجه به در دسترس بودن Redis به درایور واقعی تبدیل می‌کند.
     * نام این کلیدها در پیکربندی می‌ماند تا بعد از config:cache هم تصمیم در هر اجرا تازه گرفته شود.
     */
    public static function applyDrivers(Repository $config): void
    {
        $automatic = (array) $config->get('platform.auto_drivers', []);
        if ($config->get('database.redis.client') === 'auto') {
            $config->set('database.redis.client', extension_loaded('redis') ? 'phpredis' : 'predis');
        }
        $map = ['cache.default' => ['redis', 'file'], 'session.driver' => ['redis', 'file'], 'queue.default' => ['redis', 'database']];
        foreach ($map as $key => [$preferred, $fallback]) {
            if ($config->get($key) === 'auto' || in_array($key, $automatic, true)) {
                $automatic[] = $key;
                $config->set($key, self::redisAvailable($config) ? $preferred : $fallback);
            }
        }
        $config->set('platform.auto_drivers', array_values(array_unique($automatic)));
    }

    /** از زمان شروع این پردازه، Redis قطع یا وصل شده است؟ کارگر دائمی صف با این می‌فهمد باید دوباره راه بیفتد. */
    public static function driversChanged(): bool
    {
        if ((array) config('platform.auto_drivers', []) === [] || self::$redis === null) {
            return false;
        }
        $used = self::$redis;
        self::$redis = null;
        $now = self::redisAvailable();
        self::$redis = $used; // تا پایان این پردازه همان درایور قبلی معتبر است

        return $now !== $used;
    }

    /** اگر Redis وسط کار قطع شد، نتیجه بررسی قبلی کنار گذاشته می‌شود تا درخواست بعدی فوراً به فایل و دیتابیس برگردد. */
    public static function noticeFailure(Throwable $e): void
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PredisException || $cause instanceof RedisException) {
                @unlink(self::stateFile());

                return;
            }
        }
    }

    private static function stateFile(): string
    {
        return storage_path('framework/cache/redis-state.json');
    }

    public static function redisAvailable(?Repository $config = null): bool
    {
        if (self::$redis !== null) {
            return self::$redis;
        }
        $config ??= config();
        $state = json_decode((string) @file_get_contents(self::stateFile()), true);
        if (is_array($state) && ($state['at'] ?? 0) > time() - 60) {
            return self::$redis = (bool) $state['ok'];
        }
        self::$redis = self::pingRedis((string) $config->get('database.redis.default.host', '127.0.0.1'), (int) $config->get('database.redis.default.port', 6379), $config->get('database.redis.default.password'));
        @file_put_contents(self::stateFile(), json_encode(['ok' => self::$redis, 'at' => time()]), LOCK_EX);

        return self::$redis;
    }

    public static function pingRedis(string $host, int $port, ?string $password = null): bool
    {
        try {
            $socket = @fsockopen($host, $port, $code, $message, 0.5);
            if (! $socket) {
                return false;
            }
            stream_set_timeout($socket, 1);
            if ($password !== null && $password !== '') {
                fwrite($socket, '*2'."\r\n".'$4'."\r\nAUTH\r\n".'$'.strlen($password)."\r\n{$password}\r\n");
                if (! str_starts_with((string) fgets($socket), '+OK')) {
                    return false;
                }
            }
            fwrite($socket, "PING\r\n");
            $reply = (string) fgets($socket);
            fclose($socket);

            return str_starts_with($reply, '+PONG');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array{key:string,label:string,status:string,value:string,hint:string}> */
    public static function requirements(): array
    {
        $rows = [];
        $add = function (string $key, string $label, string $status, string $value, string $hint = '') use (&$rows): void {
            $rows[] = compact('key', 'label', 'status', 'value', 'hint');
        };
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $add('php', 'نسخه PHP', $phpOk ? 'ok' : 'error', PHP_VERSION, $phpOk ? '' : 'نسخه 8.3 یا بالاتر لازم است. در cPanel از بخش MultiPHP Manager نسخه را عوض کنید.');
        foreach (['pdo_mysql' => 'اتصال دیتابیس', 'curl' => 'ارتباط با تلگرام و پنل‌ها', 'mbstring' => 'متن فارسی', 'openssl' => 'رمزنگاری', 'zip' => 'آپدیت و ماژول‌ها', 'bcmath' => 'محاسبات مالی', 'fileinfo' => 'بررسی فایل‌ها', 'dom' => 'پردازش XML'] as $ext => $use) {
            $ok = extension_loaded($ext);
            $add($ext, "افزونه {$ext}", $ok ? 'ok' : 'error', $ok ? 'فعال' : 'نصب نیست', $ok ? $use : "برای {$use} لازم است. از بخش Select PHP Version هاست فعالش کنید یا روی سرور php-{$ext} را نصب کنید.");
        }
        $gd = extension_loaded('gd') || extension_loaded('imagick');
        $add('gd', 'افزونه gd یا imagick', $gd ? 'ok' : 'error', $gd ? 'فعال' : 'نصب نیست', $gd ? 'QR Code و کارت سرویس' : 'برای ساخت QR Code لازم است.');
        $excel = extension_loaded('xmlreader') && extension_loaded('xmlwriter');
        $add('excel', 'افزونه xmlreader و xmlwriter', $excel ? 'ok' : 'warning', $excel ? 'فعال' : 'نصب نیست', $excel ? 'ورود و خروجی اکسل' : 'بدون آن‌ها خروجی و ورود اکسل کار نمی‌کند؛ JSON کار می‌کند.');
        $add('intl', 'افزونه intl', extension_loaded('intl') ? 'ok' : 'warning', extension_loaded('intl') ? 'فعال' : 'نصب نیست', extension_loaded('intl') ? '' : 'اختیاری است؛ تاریخ شمسی بدون آن هم کار می‌کند.');
        foreach (['storage' => storage_path(), 'bootstrap/cache' => base_path('bootstrap/cache'), 'modules' => base_path('modules'), 'فایل env.' => is_file(app()->environmentFilePath()) ? app()->environmentFilePath() : app()->environmentPath()] as $label => $path) {
            $ok = is_writable($path);
            $add('w:'.$label, "نوشتن در {$label}", $ok ? 'ok' : 'error', $ok ? 'مجاز' : 'غیرمجاز', $ok ? '' : 'دسترسی را روی 755 (پوشه) یا 644 (فایل) بگذارید و مالک فایل را بررسی کنید.');
        }
        foreach (['proc_open', 'exec'] as $fn) {
            $ok = self::canExec($fn);
            $add($fn, "تابع {$fn}", $ok ? 'ok' : 'warning', $ok ? 'فعال' : 'غیرفعال', $ok ? '' : 'مشکلی نیست؛ صف و بکاپ با روش جایگزین PHP اجرا می‌شوند.');
        }
        $redis = self::pingRedis((string) config('database.redis.default.host', '127.0.0.1'), (int) config('database.redis.default.port', 6379), config('database.redis.default.password'));
        $add('redis', 'سرویس Redis', $redis ? 'ok' : 'warning', $redis ? 'در دسترس' : 'در دسترس نیست', $redis ? '' : 'کش فایلی و صف دیتابیسی جایگزین می‌شود.');
        $supervisor = @is_file('/usr/bin/supervisord') || @is_file('/usr/local/bin/supervisord');
        $add('supervisor', 'سرویس Supervisor', $supervisor ? 'ok' : 'warning', $supervisor ? 'نصب است' : 'نصب نیست', $supervisor ? '' : 'صف با کران‌جاب هر دقیقه اجرا می‌شود.');
        $memory = self::bytes((string) ini_get('memory_limit'));
        $add('memory', 'سقف حافظه PHP', $memory < 0 || $memory >= 128 * 1024 * 1024 ? 'ok' : 'warning', (string) ini_get('memory_limit'), 'مقدار پیشنهادی 256M است.');

        return $rows;
    }

    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3, 'm' => $number * 1024 ** 2, 'k' => $number * 1024, default => $number,
        };
    }
}
