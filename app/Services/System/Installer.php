<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Core\Environment\Environment;
use App\Core\Environment\TrustedProxies;
use App\Core\Settings\Settings;
use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Category;
use App\Models\Role;
use App\Services\Bots\BotManager;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Throwable;

/**
 * نصب سیستم؛ هم صفحه نصب وب و هم دستور panel:install از همین کلاس استفاده می‌کنند.
 * هر مرحله جدا و قابل تکرار است تا روی هاستی با سقف زمان ۳۰ ثانیه هم کامل شود.
 */
final class Installer
{
    public const STEPS = ['env' => 'نوشتن تنظیمات', 'tables' => 'ساخت جدول‌ها', 'data' => 'داده‌های پایه', 'admin' => 'حساب مدیر کل', 'bot' => 'ثبت ربات', 'finish' => 'پایان و قفل کردن نصب‌کننده'];

    /** سقف زمان هر درخواست ساخت جدول‌ها؛ بقیه در درخواست بعدی انجام می‌شود. */
    private const BUDGET = 12.0;

    public function __construct(private readonly EnvFile $env, private readonly BotManager $bots) {}

    public static function installed(): bool
    {
        return config('platform.installed') || is_file((string) config('platform.installed_lock'));
    }

    // ---------- قفل مرورگر

    /** اولین مرورگر صاحب نصب می‌شود. اگر نصب نیمه‌کاره رها شود، بعد از یک روز یا با حذف فایل دوباره باز می‌شود. */
    public function claim(): ?string
    {
        $file = $this->tokenFile();
        if (is_file($file) && (int) filemtime($file) > time() - 86400) {
            return null;
        }
        $token = Str::random(48);

        return @file_put_contents($file, hash('sha256', $token), LOCK_EX) === false ? null : $token;
    }

    public function owns(string $token): bool
    {
        $saved = trim((string) @file_get_contents($this->tokenFile()));

        return $token !== '' && $saved !== '' && hash_equals($saved, hash('sha256', $token));
    }

    public function tokenFile(): string
    {
        return storage_path('app/install.token');
    }

    // ---------- بررسی‌ها

    /**
     * @param  array<string,mixed>  $input
     * @return array{version:string, warning:?string, tables:int, ours:bool}
     */
    public function database(array $input): array
    {
        $db = $this->connect($input);
        $version = (string) ($db->selectOne('select version() as v')->v ?? '');
        $maria = stripos($version, 'mariadb') !== false;
        preg_match('/(\d+)\.(\d+)/', $maria ? (string) preg_replace('/^5\.5\.5-/', '', $version) : $version, $m);
        $number = (float) (($m[1] ?? '0').'.'.str_pad($m[2] ?? '0', 2, '0', STR_PAD_LEFT));
        if ($number < ($maria ? 10.03 : 5.07)) {
            throw new ShopException("نسخه دیتابیس ({$version}) قدیمی است. MySQL 8 یا MariaDB 10.6 لازم است.");
        }
        try {
            // دسترسی واقعی کاربر با ساخت، تغییر و حذف یک جدول آزمایشی معلوم می‌شود
            $name = 'install_check_'.Str::lower(Str::random(6));
            $db->statement("create table `{$name}` (id bigint unsigned primary key auto_increment, payload json null) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");
            $db->statement("alter table `{$name}` add column title varchar(191) null, add index (title)");
            $db->insert("insert into `{$name}` (title) values (?)", ['آزمایش']);
            $db->statement("drop table `{$name}`");
        } catch (Throwable $e) {
            throw new ShopException('کاربر دیتابیس اجازه ساخت جدول ندارد. در cPanel هنگام افزودن کاربر به دیتابیس، ALL PRIVILEGES را بزنید. ('.Str::limit($e->getMessage(), 160).')');
        }
        $tables = array_column(array_map(fn ($row): array => (array) array_values((array) $row), $db->select('show tables')), 0);

        return ['version' => $version, 'warning' => $number < ($maria ? 10.06 : 8.0) ? 'این نسخه کار می‌کند، ولی MySQL 8 یا MariaDB 10.6 توصیه می‌شود.' : null, 'tables' => count($tables), 'ours' => in_array('bot_buttons', $tables, true) && in_array('admins', $tables, true)];
    }

    /**
     * SSL دامنه همان‌طور بررسی می‌شود که تلگرام می‌بیند: با گواهی معتبر و از بیرون.
     *
     * @return array{status:string, message:string}
     */
    public function site(string $url): array
    {
        $url = $this->url($url);
        if (! str_starts_with($url, 'https://')) {
            return ['status' => 'error', 'message' => 'تلگرام فقط به آدرس HTTPS پیام می‌فرستد. اول SSL رایگان دامنه را فعال کنید (در cPanel: بخش SSL/TLS Status، دکمه Run AutoSSL).'];
        }
        try {
            $reply = Http::connectTimeout(6)->timeout(10)->get($url.'/install/ping');
            if ($reply->status() === 200 && trim($reply->body()) === 'pong') {
                return ['status' => 'ok', 'message' => 'SSL دامنه معتبر است.'];
            }

            return ['status' => 'warning', 'message' => 'دامنه باز می‌شود ولی به این برنامه نمی‌رسد (پاسخ '.$reply->status().'). دامنه یا Document Root را بررسی کنید.'];
        } catch (ConnectionException $e) {
            $ssl = str_contains($e->getMessage(), 'SSL') || str_contains($e->getMessage(), 'certificate');

            return ['status' => $ssl ? 'error' : 'warning', 'message' => $ssl ? 'گواهی SSL دامنه معتبر نیست و تلگرام وصل نمی‌شود. SSL را از هاست دوباره صادر کنید.' : 'این هاست نتوانست به دامنه خودش وصل شود. اگر صفحه با https و قفل سبز باز می‌شود، ادامه دهید.'];
        }
    }

    /** @return array{id:int, username:string, name:string} */
    public function bot(string $token, string $apiBase = '', string $proxy = ''): array
    {
        config(['platform.telegram.api_base' => rtrim($apiBase, '/') ?: 'https://api.telegram.org', 'platform.telegram.proxy' => $proxy]);

        return $this->bots->inspect($token);
    }

    // ---------- مراحل نصب

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed> message و در صورت ناتمام بودن: again و percent
     */
    public function run(string $step, array $input): array
    {
        @set_time_limit(120);

        return match ($step) {
            'env' => $this->writeEnv($input), 'tables' => $this->tables(! empty($input['fresh'])), 'data' => $this->data($input), 'admin' => $this->admin($input), 'bot' => $this->connectBot($input), 'finish' => $this->finish(),
            default => throw new ShopException('این مرحله وجود ندارد.'),
        };
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function writeEnv(array $input): array
    {
        $db = (array) ($input['db'] ?? []);
        $info = ($db['driver'] ?? 'mysql') === 'mysql' ? $this->database($db) : ['ours' => false];
        $url = $this->url((string) ($input['url'] ?? ''));
        $path = trim((string) ($input['panel_path'] ?? 'panel'), '/ ');
        if (preg_match('/^[a-z0-9][a-z0-9_-]{2,40}$/i', $path) !== 1 || in_array(strtolower($path), ['api', 'app', 'docs', 'files', 'hooks', 'install', 'media', 'pay', 'sub', 'assets', 'fonts', 'storage', 'up', 'bot'], true)) {
            throw new ShopException('مسیر پنل باید ۳ تا ۴۰ نویسه انگلیسی باشد و با مسیرهای سیستم یکی نباشد.');
        }
        $key = trim((string) ($input['app_key'] ?? ''));
        $current = (string) config('app.key');
        if ($key === '') {
            // کلید قبلی نگه داشته می‌شود تا نصب دوباره روی داده موجود، توکن‌ها و رمزها را از دست ندهد
            $key = $this->validKey($current) ? $current : 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
        } elseif (! $this->validKey($key)) {
            throw new ShopException('کلید APP_KEY درست نیست. مقدار کامل را از فایل .env قبلی کپی کنید؛ با base64: شروع می‌شود.');
        }
        $supervisor = ($input['worker'] ?? '') === 'supervisor';
        $values = [
            'APP_NAME' => trim((string) ($input['brand'] ?? '')) ?: 'فروشگاه', 'APP_ENV' => 'production', 'APP_DEBUG' => false, 'APP_KEY' => $key, 'APP_URL' => $url, 'PANEL_PATH' => $path, 'TRUSTED_PROXIES' => ! empty($input['proxied']) ? TrustedProxies::suggest((string) request()->ip()) : '',
            'SESSION_SECURE_COOKIE' => str_starts_with($url, 'https://'), 'QUEUE_WORKER' => $supervisor ? 'supervisor' : 'cron', 'TELEGRAM_PROCESSING' => $supervisor ? 'queue' : 'sync',
            'TELEGRAM_API_BASE' => rtrim(trim((string) ($input['api_base'] ?? '')), '/') ?: 'https://api.telegram.org', 'TELEGRAM_PROXY' => trim((string) ($input['proxy'] ?? '')),
            'DB_CONNECTION' => (string) ($db['driver'] ?? 'mysql'), 'DB_HOST' => (string) ($db['host'] ?? '127.0.0.1'), 'DB_PORT' => (int) ($db['port'] ?? 3306), 'DB_DATABASE' => (string) ($db['database'] ?? ''), 'DB_USERNAME' => (string) ($db['username'] ?? ''), 'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            ...(isset($input['redis_password']) ? ['REDIS_PASSWORD' => (string) $input['redis_password']] : []),
        ];
        $this->env->set($values);
        $this->apply($values);

        return ['message' => $info['ours'] ? 'تنظیمات نوشته شد. داده‌های نصب قبلی پیدا شد.' : 'تنظیمات نوشته شد.'];
    }

    /**
     * تنظیمات تازه برای ادامه همین اجرا (خط فرمان) هم اعمال می‌شود؛ درخواست بعدی وب خودش فایل .env را می‌خواند.
     *
     * @param  array<string,mixed>  $env
     */
    private function apply(array $env): void
    {
        $connection = (string) $env['DB_CONNECTION'];
        config([
            'app.name' => $env['APP_NAME'], 'app.key' => $env['APP_KEY'], 'app.url' => $env['APP_URL'], 'platform.panel_path' => $env['PANEL_PATH'], 'platform.queue_worker' => $env['QUEUE_WORKER'], 'platform.telegram.api_base' => $env['TELEGRAM_API_BASE'], 'platform.telegram.proxy' => $env['TELEGRAM_PROXY'],
            'database.default' => $connection, "database.connections.{$connection}.database" => $env['DB_DATABASE'],
            ...($connection === 'mysql' ? ['database.connections.mysql.host' => $env['DB_HOST'], 'database.connections.mysql.port' => $env['DB_PORT'], 'database.connections.mysql.username' => $env['DB_USERNAME'], 'database.connections.mysql.password' => $env['DB_PASSWORD'], 'database.connections.mysql.url' => null] : []),
        ]);
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
        DB::purge($connection);
        DB::setDefaultConnection($connection);
        if (app()->runningInConsole()) {
            $this->useUrl((string) $env['APP_URL']);
        }
    }

    /** لینک‌هایی که در ادامه همین اجرا ساخته می‌شوند (مثل آدرس وب‌هوک) با آدرس تازه باشند. */
    public function useUrl(string $url): void
    {
        config(['app.url' => $url]);
        URL::useOrigin($url);
        URL::forceScheme(str_starts_with($url, 'https://') ? 'https' : 'http');
    }

    /** @return array<string,mixed> */
    private function tables(bool $fresh): array
    {
        if ($fresh) {
            Schema::dropAllTables();
        }
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
        $ran = $migrator->getRepository()->getRan();
        $pending = array_diff_key($files, array_flip($ran));
        $started = microtime(true);
        $done = count($files) - count($pending);
        foreach ($pending as $name => $file) {
            try {
                $migrator->requireFiles([$name => $file]);
                $migrator->runPending([$name => $file]);
            } catch (Throwable $e) {
                report($e);
                throw new ShopException('ساخت جدول‌ها متوقف شد: '.Str::limit($e->getMessage(), 220).' اگر این دیتابیس از قبل جدول دارد، دیتابیس خالی بسازید یا گزینه «پاک کردن جدول‌ها» را بزنید.');
            }
            $done++;
            if (microtime(true) - $started > self::BUDGET && $done < count($files)) {
                return ['message' => Fa::digits($done).' از '.Fa::digits(count($files)).' بخش ساخته شد', 'again' => true, 'percent' => (int) round($done / count($files) * 100)];
            }
        }

        return ['message' => Fa::digits(count(Schema::getTables())).' جدول آماده است.'];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function data(array $input): array
    {
        Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);
        $settings = app(Settings::class);
        if (($brand = trim((string) ($input['brand'] ?? ''))) !== '') {
            $settings->set('general.brand', $brand);
        }
        if (Category::query()->withTrashed()->doesntExist()) {
            // یک دسته آماده تا اولین محصول بدون مرحله اضافه ساخته شود؛ وقتی فقط یک دسته هست، ربات از روی آن رد می‌شود
            Category::query()->create(['name' => 'سرویس‌ها', 'emoji' => '📦']);
        }
        foreach (['storage/app/public', 'storage/app/private', 'storage/app/backups', 'storage/app/tmp'] as $folder) {
            File::ensureDirectoryExists(base_path($folder), 0750);
        }

        return ['message' => 'نقش‌ها، دکمه‌های ربات، آموزش‌ها و سؤالات متداول آماده شد.'];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function admin(array $input): array
    {
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $telegram = Fa::en(trim((string) ($input['telegram_id'] ?? '')));
        if (mb_strlen($email) < 3 || preg_match('/\s/u', $email) === 1) {
            throw new ShopException('نام کاربری یا ایمیل مدیر را بنویسید؛ بدون فاصله و حداقل ۳ نویسه.');
        }
        if (mb_strlen($password) < 10) {
            throw new ShopException('رمز مدیر باید حداقل ۱۰ نویسه باشد.');
        }
        if ($telegram !== '' && preg_match('/^\d{4,15}$/', $telegram) !== 1) {
            throw new ShopException('آیدی تلگرام فقط عدد است. آن را از ربات @userinfobot بگیرید.');
        }
        $role = Role::query()->where('slug', 'super')->firstOrFail();
        $admin = Admin::query()->withTrashed()->where('email', $email)->first() ?? new Admin;
        $admin->trashed() && $admin->restore();
        $admin->forceFill([
            'role_id' => $role->id, 'name' => trim((string) ($input['name'] ?? '')) ?: 'مدیر کل', 'email' => $email, 'password' => $password, 'telegram_id' => $telegram !== '' ? (int) $telegram : $admin->telegram_id, 'is_active' => true, 'bot_ids' => null, 'allowed_ips' => null,
            'two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_at' => null, 'two_factor_counter' => 0,
        ])->save();

        return ['message' => 'حساب مدیر کل ساخته شد.'];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function connectBot(array $input): array
    {
        $token = trim((string) ($input['token'] ?? ''));
        if ($token === '') {
            return ['message' => 'ربات بعداً از پنل اضافه می‌شود.', 'skipped' => true];
        }
        $brand = trim((string) ($input['brand'] ?? ''));
        $bot = $this->bots->register($token, 'main', null, $brand !== '' ? ['name' => $brand] : []);
        try {
            $this->bots->setWebhook($bot);
        } catch (ShopException $e) {
            // نصب نباید به خاطر SSL متوقف شود؛ از پنل با یک کلیک دوباره ثبت می‌شود
            return ['message' => 'ربات @'.$bot->username.' اضافه شد، ولی '.$e->getMessage(), 'warning' => true, 'username' => $bot->username];
        }

        return ['message' => 'ربات @'.$bot->username.' وصل شد.', 'username' => $bot->username];
    }

    /** @return array<string,mixed> */
    private function finish(): array
    {
        if (Admin::query()->doesntExist()) {
            throw new ShopException('هنوز مدیری ساخته نشده است.');
        }
        Artisan::call('view:clear');
        $lock = (string) config('platform.installed_lock');
        if (@file_put_contents($lock, (string) json_encode(['version' => config('platform.version'), 'at' => now()->toIso8601String(), 'kind' => Environment::kind()]), LOCK_EX) === false) {
            throw new ShopException('فایل قفل نصب نوشته نشد. دسترسی پوشه storage/app را بررسی کنید.');
        }

        return ['message' => 'نصب کامل شد.', ...$this->summary()];
    }

    /** @return array<string,mixed> آنچه در صفحه پایان نشان داده می‌شود */
    public function summary(): array
    {
        return [
            'panel' => route('panel.login'), 'cron' => Environment::cronCommand(), 'web_cron' => route('hooks.cron', ['token' => self::cronToken()]), 'php' => Environment::phpBinary(), 'kind' => Environment::kind(), 'kind_label' => Environment::LABELS[Environment::kind()],
            'worker' => (string) config('platform.queue_worker'), 'bot' => Bot::query()->where('type', 'main')->orderBy('id')->value('username'),
        ];
    }

    /** آدرس کران وب، برای هاستی که کران‌جاب ندارد. */
    public static function cronToken(): string
    {
        return substr(hash_hmac('sha256', 'web-cron', (string) config('app.key')), 0, 40);
    }

    private function validKey(string $key): bool
    {
        return str_starts_with($key, 'base64:') && strlen((string) base64_decode(substr($key, 7), true)) === 32;
    }

    public function url(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $url = preg_match('#^https?://#i', $url) === 1 ? $url : 'https://'.$url;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (preg_match('/^(?=.{3,253}$)([a-z0-9_-]+\.)*[a-z0-9-]+$/i', $host) !== 1 || trim((string) parse_url($url, PHP_URL_PATH), '/') !== '') {
            throw new ShopException('آدرس سایت درست نیست. فقط دامنه یا ساب‌دامنه را بنویسید؛ مثل https://shop.example.com');
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)).'://'.strtolower($host).(($port = parse_url($url, PHP_URL_PORT)) !== null ? ':'.$port : '');
    }

    /** @param array<string,mixed> $input */
    private function connect(array $input): Connection
    {
        $values = ['host' => trim((string) ($input['host'] ?? '')) ?: 'localhost', 'port' => (int) ($input['port'] ?? 0) ?: 3306, 'database' => trim((string) ($input['database'] ?? '')), 'username' => trim((string) ($input['username'] ?? '')), 'password' => (string) ($input['password'] ?? '')];
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $values['database']) !== 1) {
            throw new ShopException('نام دیتابیس درست نیست. در cPanel معمولاً با نام کاربری هاست شروع می‌شود؛ مثل user_shop');
        }
        $config = [...(array) config('database.connections.mysql'), 'url' => null, 'options' => [PDO::ATTR_TIMEOUT => 6], ...$values];
        config(['database.connections.install' => $config]);
        DB::purge('install');
        try {
            DB::connection('install')->getPdo();
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? $e->getCode()) !== 1049 || ! $this->createDatabase($config)) {
                throw new ShopException($this->explain($e, $values));
            }
        }

        return DB::connection('install');
    }

    /**
     * روی سرور شخصی کاربر معمولاً اجازه ساخت دیتابیس دارد؛ روی هاست باید از پنل هاست ساخته شود.
     *
     * @param  array<string,mixed>  $config
     */
    private function createDatabase(array $config): bool
    {
        try {
            config(['database.connections.install_root' => [...$config, 'database' => '']]);
            DB::purge('install_root');
            DB::connection('install_root')->statement("create database `{$config['database']}` character set utf8mb4 collate utf8mb4_unicode_ci");
            DB::purge('install');
            DB::connection('install')->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            DB::purge('install_root');
        }
    }

    /** @param array<string,mixed> $values */
    private function explain(PDOException $e, array $values): string
    {
        return match ((int) ($e->errorInfo[1] ?? $e->getCode())) {
            1045, 1698 => 'نام کاربری یا رمز دیتابیس اشتباه است.',
            1044 => 'این کاربر به دیتابیس وصل نشده است. در cPanel، بخش MySQL Databases، پایین صفحه Add User To Database را بزنید و ALL PRIVILEGES را انتخاب کنید.',
            1049 => 'دیتابیسی با نام «'.$values['database'].'» وجود ندارد. اول آن را در پنل هاست بسازید.',
            2002, 2003, 2005 => 'به سرور دیتابیس وصل نشد. روی هاست معمولاً آدرس localhost درست است'.($values['host'] === 'localhost' ? '؛ اگر کار نکرد 127.0.0.1 را امتحان کنید.' : '.'),
            default => 'اتصال به دیتابیس ناموفق بود: '.Str::limit($e->getMessage(), 200),
        };
    }
}
