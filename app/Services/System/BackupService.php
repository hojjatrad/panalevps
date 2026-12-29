<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Backup;
use App\Models\Bot;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Service;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Notify\Notifier;
use App\Telegram\Api\InputFile;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Support\Screen;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * بکاپ مستقل از mysqldump و نوع دیتابیس: هر جدول به شکل خط‌به‌خط JSON ذخیره می‌شود،
 * پس روی هاست بدون exec هم کار می‌کند و بین هاست و VPS قابل انتقال است.
 */
final class BackupService
{
    private const FORMAT = 1;

    /** داده موقت که در مقصد دوباره ساخته می‌شود */
    private const SKIP = ['cache', 'cache_locks', 'jobs', 'failed_jobs', 'sessions', 'migrations', 'backups', 'webhook_deliveries'];

    /** سقف ارسال فایل ربات ۵۰ مگابایت است */
    private const PART = 45 * 1024 * 1024;

    public function __construct(private readonly Notifier $notify) {}

    public static function directory(): string
    {
        return storage_path('app/backups');
    }

    public function path(Backup $backup): string
    {
        return self::directory().'/'.basename($backup->file);
    }

    public function create(string $type = 'manual', ?string $password = null): Backup
    {
        $password ??= (string) setting('backup.password', '');
        File::ensureDirectoryExists(self::directory(), 0750);
        $work = storage_path('app/tmp/backup-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work.'/tables', 0750);
        $name = 'backup-'.Fa::en(Jalali::format(now(), 'Y-m-d-Hi')).'-'.Str::lower(Str::random(6)).'.zip';
        $target = self::directory().'/'.$name;
        try {
            $counts = $this->dump($work.'/tables');
            $manifest = ['format' => self::FORMAT, 'version' => config('platform.version'), 'created_at' => now()->toIso8601String(), 'driver' => DB::getDriverName(), 'tables' => $counts, 'encrypted' => $password !== '', 'key' => (string) config('app.key'), 'previous_keys' => (array) config('app.previous_keys', []), 'url' => config('app.url')];
            file_put_contents($work.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->zip($target.'.tmp', $work, $password);
            rename($target.'.tmp', $target);
        } finally {
            File::deleteDirectory($work);
            File::delete($target.'.tmp');
        }
        @chmod($target, 0640);
        $backup = Backup::query()->create(['file' => $name, 'type' => $type, 'size' => (int) filesize($target), 'checksum' => hash_file('sha256', $target), 'meta' => ['version' => config('platform.version'), 'encrypted' => $password !== '', 'rows' => array_sum($counts)]]);
        $this->prune();

        return $backup;
    }

    /** @return array<string,int> */
    private function dump(string $folder): array
    {
        $counts = [];
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        // همه جدول‌ها از یک لحظه ثابت خوانده می‌شوند، حتی اگر همزمان فروش انجام شود
        if ($mysql) {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        DB::beginTransaction();
        try {
            foreach (self::tables() as $table) {
                $file = fopen($folder.'/'.$table.'.ndjson', 'wb');
                if ($file === false) {
                    throw new ShopException('نوشتن فایل بکاپ ممکن نیست. فضای خالی و دسترسی پوشه storage را بررسی کنید.');
                }
                $counts[$table] = 0;
                $query = DB::table($table);
                $rows = Schema::hasColumn($table, 'id') ? $query->lazyById(500) : $query->orderBy(Schema::getColumnListing($table)[0])->lazy(500);
                foreach ($rows as $row) {
                    if (fwrite($file, json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
                        throw new ShopException('فضای دیسک پر است و بکاپ کامل نشد.');
                    }
                    $counts[$table]++;
                }
                fclose($file);
            }
        } finally {
            DB::rollBack();
        }

        return $counts;
    }

    /** @return list<string> */
    private static function tables(): array
    {
        $prefix = DB::getTablePrefix();
        $names = array_map(fn (array $t): string => (string) $t['name'], Schema::getTables(DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName()));

        return array_values(array_diff(array_map(fn (string $n): string => $prefix !== '' && str_starts_with($n, $prefix) ? substr($n, strlen($prefix)) : $n, $names), self::SKIP));
    }

    private function zip(string $target, string $work, string $password): void
    {
        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new ShopException('ساخت فایل ZIP ممکن نیست. دسترسی پوشه storage را بررسی کنید.');
        }
        if ($password !== '' && ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) {
            $zip->close();
            throw new ShopException('نسخه zip این هاست رمزگذاری AES را پشتیبانی نمی‌کند. رمز بکاپ را خالی کنید یا از پشتیبانی هاست بخواهید libzip را به‌روز کند.');
        }
        $add = function (string $path, string $name) use ($zip, $password): void {
            $zip->addFile($path, $name);
            if ($password !== '') {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            }
        };
        foreach (File::allFiles($work) as $file) {
            $add($file->getPathname(), str_replace('\\', '/', $file->getRelativePathname()));
        }
        foreach (['uploads' => storage_path('app/public/uploads'), 'receipts' => storage_path('app/private/receipts'), 'tickets' => storage_path('app/private/tickets')] as $name => $folder) {
            if (is_dir($folder)) {
                foreach (File::allFiles($folder) as $file) {
                    $add($file->getPathname(), 'files/'.$name.'/'.str_replace('\\', '/', $file->getRelativePathname()));
                }
            }
        }
        $state = (string) config('platform.modules_state');
        is_file($state) && $add($state, 'modules.json');
        if (! $zip->close()) {
            throw new ShopException('فضای دیسک پر است و بکاپ کامل نشد.');
        }
    }

    public function prune(): void
    {
        $keep = max(1, (int) setting('backup.keep', 7));
        foreach (Backup::query()->where('type', '!=', 'manual')->latest('id')->skip($keep)->take(200)->get() as $old) {
            $this->remove($old);
        }
    }

    public function remove(Backup $backup): void
    {
        File::delete($this->path($backup));
        $backup->delete();
    }

    /** @return array<string,mixed> */
    public function inspect(string $path, string $password = ''): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new ShopException('این فایل ZIP باز نمی‌شود یا خراب است.');
        }
        $zip->setPassword($password);
        $json = $zip->getFromName('manifest.json');
        $exists = $zip->locateName('manifest.json') !== false;
        $zip->close();
        if (! $exists) {
            throw new ShopException('این فایل بکاپ این سیستم نیست.');
        }
        if ($json === false) {
            throw new ShopException($password === '' ? 'این بکاپ رمز دارد. رمز آن را وارد کنید.' : 'رمز بکاپ درست نیست.');
        }
        $manifest = json_decode($json, true);
        if (! is_array($manifest) || ($manifest['format'] ?? 0) !== self::FORMAT) {
            throw new ShopException('ساختار این بکاپ پشتیبانی نمی‌شود.');
        }
        if (version_compare((string) $manifest['version'], (string) config('platform.version'), '>')) {
            throw new ShopException('این بکاپ از نسخه '.$manifest['version'].' است که از نسخه نصب‌شده تازه‌تر است. اول سیستم را به‌روز کنید.');
        }

        return $manifest;
    }

    /** بازگردانی کامل. پیش از شروع از وضعیت فعلی بکاپ گرفته می‌شود و اگر وسط کار خطا رخ دهد، همان برمی‌گردد. */
    public function restore(string $path, string $password = '', bool $safety = true): void
    {
        $manifest = $this->inspect($path, $password);
        $lock = Cache::lock('system-restore', 1800);
        if (! $lock->get()) {
            throw new ShopException('یک بازگردانی دیگر در حال اجراست.');
        }
        $before = $safety && Schema::hasTable('bots') ? $this->create('before_restore', '') : null;
        $work = storage_path('app/tmp/restore-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work, 0750);
        try {
            $this->unzip($path, $work, $password);
            $this->load($work, $manifest);
            $this->files($work);
            $this->rememberKeys(array_values(array_filter(array_map(strval(...), [$manifest['key'] ?? '', ...(array) ($manifest['previous_keys'] ?? [])]))));
        } catch (Throwable $e) {
            if ($before !== null) {
                $this->rollback($this->path($before));
            }
            throw $e instanceof ShopException ? $e : new ShopException('بازگردانی کامل نشد'.($before !== null ? ' و اطلاعات قبلی برگشت' : '').'. خطا: '.Str::limit($e->getMessage(), 200), 0, $e);
        } finally {
            File::deleteDirectory($work);
            Artisan::call('cache:clear');
            $lock->forceRelease();
        }
    }

    private function rollback(string $path): void
    {
        $work = storage_path('app/tmp/rollback-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work, 0750);
        try {
            $this->unzip($path, $work, '');
            $this->load($work, $this->inspect($path));
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function unzip(string $path, string $work, string $password): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setPassword($password);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('#^(manifest\.json|modules\.json|tables/[a-z0-9_]+\.ndjson|files/(uploads|receipts|tickets)/[\w./-]+)$#i', $name) !== 1) {
                $zip->close();
                throw new ShopException('فایل بکاپ محتوای ناامن دارد و بازگردانی نشد.');
            }
        }
        $ok = $zip->extractTo($work);
        $zip->close();
        if (! $ok) {
            throw new ShopException('باز کردن فایل بکاپ ناموفق بود؛ رمز یا فضای دیسک را بررسی کنید.');
        }
    }

    /** @param array<string,mixed> $manifest */
    private function load(string $work, array $manifest): void
    {
        Artisan::call('migrate', ['--force' => true]);
        Schema::disableForeignKeyConstraints();
        try {
            // پاک کردن و پر کردن در یک تراکنش است؛ اگر فایل ناقص باشد هیچ چیزی عوض نمی‌شود
            DB::transaction(function () use ($work, $manifest): void {
                DB::getDriverName() === 'sqlite' && DB::statement('PRAGMA defer_foreign_keys = ON');
                $known = self::tables();
                foreach ($known as $table) {
                    DB::table($table)->delete();
                }
                foreach (array_keys((array) $manifest['tables']) as $table) {
                    $file = $work.'/tables/'.$table.'.ndjson';
                    if (in_array($table, $known, true) && is_file($file)) { // جدول ماژولی که اینجا نصب نیست رد می‌شود
                        $this->insert($table, $file, (int) $manifest['tables'][$table]);
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function insert(string $table, string $file, int $expected): void
    {
        // ستون‌هایی که در نسخه تازه اضافه شده‌اند مقدار پیش‌فرض می‌گیرند و ستون‌های حذف‌شده کنار گذاشته می‌شوند
        $columns = array_flip(Schema::getColumnListing($table));
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new ShopException("فایل جدول {$table} خوانده نشد.");
        }
        $batch = [];
        $count = 0;
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $batch[] = array_intersect_key((array) $row, $columns);
            $count++;
            if (count($batch) >= 200) {
                DB::table($table)->insert($batch);
                $batch = [];
            }
        }
        fclose($handle);
        $batch !== [] && DB::table($table)->insert($batch);
        if ($count !== $expected) {
            throw new ShopException("بکاپ ناقص است: جدول {$table} باید {$expected} ردیف داشته باشد ولی {$count} ردیف دارد.");
        }
    }

    private function files(string $work): void
    {
        foreach (['uploads' => storage_path('app/public/uploads'), 'receipts' => storage_path('app/private/receipts'), 'tickets' => storage_path('app/private/tickets')] as $name => $target) {
            if (is_dir($work.'/files/'.$name)) {
                File::ensureDirectoryExists($target);
                File::copyDirectory($work.'/files/'.$name, $target);
            }
        }
        is_file($work.'/modules.json') && File::copy($work.'/modules.json', (string) config('platform.modules_state'));
    }

    /**
     * داده رمزنگاری‌شده بکاپ با کلید سرور قبلی باز می‌شود؛ لاراول کلیدهای قبلی را هم امتحان می‌کند.
     *
     * @param  list<string>  $keys
     */
    private function rememberKeys(array $keys): void
    {
        $current = (string) config('app.key');
        $all = array_values(array_unique(array_diff([...$keys, ...(array) config('app.previous_keys', [])], [$current, ''])));
        if ($all === []) {
            return;
        }
        app(EnvFile::class)->set(['APP_PREVIOUS_KEYS' => implode(',', $all)]);
        config(['app.previous_keys' => $all]);
        app()->forgetInstance('encrypter');
    }

    /** بکاپ دوره‌ای و ارسال به کانال خصوصی. بدون رمز به تلگرام فرستاده نمی‌شود، چون شامل کلیدها و اطلاعات کاربران است. */
    public function scheduled(): ?Backup
    {
        if (! setting('backup.enabled', true)) {
            return null;
        }
        $last = Backup::query()->where('type', 'auto')->latest('id')->value('created_at');
        if ($last !== null && $last->gt(now()->subHours(max(1, (int) setting('backup.hours', 24)))->addMinutes(5))) {
            return null;
        }
        try {
            $backup = $this->create('auto');
        } catch (Throwable $e) {
            report($e);
            $this->notify->adminsOnce('backup-failed', 21600, null, 'system', fn (): Screen => Screen::make(bt('admin.note_backup_failed', ['error' => Str::limit($e->getMessage(), 300)])));

            return null;
        }
        $this->sendToTelegram($backup);
        $this->sendToGroup($backup);
        $this->sendResellerBackups();

        return $backup;
    }

    /** بکاپ کل سیستم در تاپیک «بکاپ‌ها» گروه مدیریت؛ فقط بکاپ رمزدار. */
    public function sendToGroup(Backup $backup): bool
    {
        if (! ($backup->meta['encrypted'] ?? false)) {
            return false;
        }

        return $this->sendFile($backup->file, $this->path($backup), $backup->size, bt('admin.note_backup_group', ['name' => $backup->file, 'size' => Fa::bytes($backup->size)]));
    }

    /** بکاپ جدا برای هر نماینده فعال، در همان تاپیک. بدون رمز بکاپ هیچ‌کدام فرستاده نمی‌شود. */
    public function sendResellerBackups(): int
    {
        if (trim((string) setting('backup.password', '')) === '') {
            $this->notify->adminsOnce('reseller-backup-password', 86400, null, 'system', fn (): Screen => Screen::make(bt('admin.note_reseller_backup_password')));

            return 0;
        }
        $sent = 0;
        foreach (Reseller::query()->active()->get() as $reseller) {
            $sent += $this->sendReseller($reseller) ? 1 : 0;
        }

        return $sent;
    }

    /** بکاپ داده‌های یک نماینده را می‌سازد، در تاپیک می‌فرستد و فایل موقت را پاک می‌کند. */
    public function sendReseller(Reseller $reseller): bool
    {
        $password = (string) setting('backup.password', '');
        if ($password === '') {
            return false;
        }
        $export = $this->exportReseller($reseller, $password);
        try {
            return $this->sendFile($export['file'], $export['path'], $export['size'], bt('admin.note_reseller_backup', ['name' => $reseller->title, 'file' => $export['file'], 'size' => Fa::bytes($export['size'])]));
        } finally {
            File::delete($export['path']);
        }
    }

    /**
     * گزارش داده‌های یک نماینده (مشتریان، سرویس‌ها، سفارش‌ها، کیف پول، محصولات) در یک ZIP رمزدار.
     *
     * @return array{path:string,file:string,size:int}
     */
    public function exportReseller(Reseller $reseller, string $password): array
    {
        File::ensureDirectoryExists(self::directory(), 0750);
        $work = storage_path('app/tmp/reseller-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work, 0750);
        $file = 'reseller-'.$reseller->id.'-'.Fa::en(Jalali::format(now(), 'Y-m-d-Hi')).'-'.Str::lower(Str::random(6)).'.zip';
        $target = self::directory().'/'.$file;
        try {
            $botIds = Bot::query()->where('reseller_id', $reseller->id)->pluck('id')->all();
            $tables = [
                'reseller' => [['id' => $reseller->id, 'title' => $reseller->title, 'billing' => $reseller->billing, 'balance' => (int) User::query()->whereKey($reseller->user_id)->value('balance'), 'debt' => $reseller->debt()]],
                'bots' => Bot::query()->whereIn('id', $botIds)->get(['id', 'name', 'username'])->toArray(),
                'customers' => User::query()->whereIn('bot_id', $botIds)->get(['id', 'bot_id', 'first_name', 'balance', 'created_at'])->toArray(),
                'services' => Service::query()->where('reseller_id', $reseller->id)->get(['id', 'user_id', 'name', 'status', 'volume_bytes', 'used_bytes', 'days', 'expires_at', 'price_paid'])->toArray(),
                'orders' => Order::query()->where('reseller_id', $reseller->id)->get(['id', 'code', 'type', 'status', 'total', 'cost', 'completed_at'])->toArray(),
                'wallet' => WalletTransaction::query()->where('user_id', $reseller->user_id)->orderBy('id')->get(['id', 'type', 'amount', 'balance_after', 'created_at'])->toArray(),
                'products' => Product::query()->where('owner_reseller_id', $reseller->id)->get(['id', 'name', 'type', 'price', 'cost'])->toArray(),
            ];
            foreach ($tables as $name => $rows) {
                file_put_contents($work.'/'.$name.'.json', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
            $manifest = ['format' => 'reseller-export', 'reseller' => $reseller->id, 'created_at' => now()->toIso8601String(), 'counts' => array_map('count', $tables)];
            file_put_contents($work.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->zip($target.'.tmp', $work, $password);
            rename($target.'.tmp', $target);
        } finally {
            File::deleteDirectory($work);
            File::delete($target.'.tmp');
        }
        @chmod($target, 0640);

        return ['path' => $target, 'file' => $file, 'size' => (int) filesize($target)];
    }

    /** ارسال فایل رمزدار به تاپیک بکاپ‌ها؛ حجم بیشتر از حد تلگرام تکه‌تکه می‌شود. */
    private function sendFile(string $name, string $path, int $size, string $caption): bool
    {
        $parts = max(1, (int) ceil($size / self::PART));
        try {
            $handle = fopen($path, 'rb');
            for ($i = 1; $handle !== false && $i <= $parts; $i++) {
                $piece = $parts === 1 ? InputFile::path($path) : InputFile::contents((string) fread($handle, self::PART), $name.'.'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
                $suffix = $parts > 1 ? ' • بخش '.Fa::digits($i).' از '.Fa::digits($parts) : '';
                if (! $this->notify->document('backups', $piece, $caption.$suffix)) {
                    $this->notify->adminsOnce('backup-no-group', 21600, null, 'system', fn (): Screen => Screen::make(bt('admin.note_backup_no_group')));

                    return false;
                }
            }
            if (is_resource($handle)) {
                fclose($handle);
            }

            return true;
        } catch (TelegramException $e) {
            report($e);
            $this->notify->adminsOnce('backup-send', 21600, null, 'system', fn (): Screen => Screen::make(bt('admin.note_backup_failed', ['error' => $e->getMessage()])));

            return false;
        }
    }

    public function sendToTelegram(Backup $backup): bool
    {
        $chat = trim((string) setting('backup.chat', ''));
        if ($chat === '') {
            return false;
        }
        $bot = Bot::query()->where('type', 'main')->where('is_active', true)->orderBy('id')->first();
        if ($bot === null || ! ($backup->meta['encrypted'] ?? false)) {
            $this->notify->adminsOnce('backup-plain', 86400, null, 'system', fn (): Screen => Screen::make(bt('admin.note_backup_failed', ['error' => $bot === null ? 'ربات فعالی نیست.' : 'برای ارسال به تلگرام، اول در تنظیمات بکاپ رمز بگذارید.'])));

            return false;
        }
        $path = $this->path($backup);
        $parts = max(1, (int) ceil($backup->size / self::PART));
        try {
            $handle = fopen($path, 'rb');
            for ($i = 1; $handle !== false && $i <= $parts; $i++) {
                $piece = $parts === 1 ? InputFile::path($path) : InputFile::contents((string) fread($handle, self::PART), $backup->file.'.'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
                TelegramClient::for($bot)->call('sendDocument', ['chat_id' => $chat, 'document' => $piece, 'caption' => bt('admin.note_backup', ['name' => $backup->file, 'size' => Fa::bytes($backup->size)]).($parts > 1 ? "\n".Fa::digits($i).' از '.Fa::digits($parts) : ''), 'parse_mode' => 'HTML', 'disable_notification' => true]);
            }

            return true;
        } catch (TelegramException $e) {
            report($e);
            $this->notify->adminsOnce('backup-send', 21600, null, 'system', fn (): Screen => Screen::make(bt('admin.note_backup_failed', ['error' => $e->getMessage()])));

            return false;
        }
    }
}
