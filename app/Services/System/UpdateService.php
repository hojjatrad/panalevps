<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Core\Environment\Environment;
use App\Core\Modules\ModuleManager;
use App\Core\Support\Version;
use App\Exceptions\ShopException;
use App\Models\SystemUpdate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * به‌روزرسانی آنلاین بدون SSH: دریافت بسته از GitHub Releases، بررسی درستی، بکاپ خودکار،
 * جایگزینی فایل‌ها، اجرای migration و در صورت خطا برگشت کامل به نسخه قبلی.
 */
final class UpdateService
{
    /** چیزهایی که متعلق به نصب کاربر است و هرگز بازنویسی نمی‌شود */
    private const KEEP = ['.env', 'storage', '.git', 'public/hot', 'node_modules', 'bootstrap/cache'];

    /** مدت کش نتیجه‌ی ناموفق یا «نسخه‌ای نیست» (ثانیه)؛ دکمه «بررسی نسخه تازه» همیشه کش را دور می‌زند. */
    private const FAILURE_TTL = 300;

    public function __construct(private readonly BackupService $backups, private readonly UpdateProgress $progress) {}

    /**
     * دستوری که مدیر باید روی سرور بزند، اگر برنامه نمی‌تواند خودش را عوض کند. در داکر، کد داخل ایمیج است و
     * با اولین راه‌اندازی دوباره به نسخه قبلی برمی‌گردد.
     */
    public static function command(): ?string
    {
        return Environment::kind() === 'docker' ? 'git pull && docker compose up -d --build' : null;
    }

    /**
     * نصب را در پردازه‌ی جدای CLI اجرا می‌کند. اگر درخواست وب (یا PHP-FPM) قطع شود، نصب ادامه پیدا می‌کند
     * و بکاپ، جایگزینی و migration را کامل می‌کند؛ پیشرفت از فایل وضعیت خوانده می‌شود.
     */
    public static function spawn(?string $zip): void
    {
        $php = Environment::phpBinary();
        if ($php === '') {
            throw new ShopException('فایل اجرایی PHP پیدا نشد.');
        }
        $parts = [$php, base_path('artisan'), 'panel:update'];
        if ($zip !== null) {
            $parts[] = '--file='.$zip;
        }
        $command = implode(' ', array_map('escapeshellarg', $parts));
        $log = storage_path('logs/update.log');
        File::ensureDirectoryExists(dirname($log), 0750);
        // «&» پردازه را جدا می‌کند؛ خروجی به فایل می‌رود تا لوله‌ای باز نماند
        Process::fromShellCommandline('nohup '.$command.' >> '.escapeshellarg($log).' 2>&1 < /dev/null &', base_path())->mustRun();
    }

    /** @return array{current:string, latest:?string, available:bool, notes:string, url:?string, published:?string, asset:?string, checksum:?string, signature:?string, error:?string} */
    public function check(bool $fresh = false): array
    {
        $current = (string) config('platform.version');
        $empty = ['current' => $current, 'latest' => null, 'available' => false, 'notes' => '', 'url' => null, 'published' => null, 'asset' => null, 'checksum' => null, 'signature' => null, 'error' => null];
        $key = 'update-check:'.config('platform.update.channel');
        /** @var array{current:string, latest:?string, available:bool, notes:string, url:?string, published:?string, asset:?string, checksum:?string, signature:?string, error:?string}|null $known */
        $known = $fresh ? null : Cache::get($key);
        if ($known !== null) {
            $known['current'] = $current;
            $known['available'] = $known['latest'] !== null && version_compare($known['latest'], $current, '>');

            return $known;
        }
        try {
            $response = Http::connectTimeout(6)->timeout(15)->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'panalevps'])->get('https://api.github.com/repos/'.config('platform.update.repository').'/releases', ['per_page' => 20]);
        } catch (ConnectionException) {
            // خطا را کوتاه‌مدت کش می‌کنیم تا هر بار بازکردن صفحه، تا سقف زمان انتظار GitHub معطل نماند
            return $this->remember($key, [...$empty, 'error' => 'سرور به GitHub دسترسی ندارد.'], self::FAILURE_TTL);
        }
        if (! $response->successful()) {
            return $this->remember($key, [...$empty, 'error' => $response->status() === 404 ? 'مخزن به‌روزرسانی پیدا نشد.' : 'GitHub پاسخ نداد (کد '.$response->status().').'], self::FAILURE_TTL);
        }
        $beta = config('platform.update.channel') === 'beta';
        $release = collect((array) $response->json())->first(fn ($r): bool => is_array($r) && empty($r['draft']) && ($beta || empty($r['prerelease'])));
        if ($release === null) {
            return $this->remember($key, [...$empty, 'error' => null, 'notes' => 'هنوز نسخه‌ای منتشر نشده است.'], self::FAILURE_TTL);
        }
        // کنار بسته برنامه، فایل‌های دیگری مثل افزونه وردپرس هم منتشر می‌شوند
        $asset = fn (string $suffix): ?string => collect((array) ($release['assets'] ?? []))->first(fn ($a): bool => preg_match('/^panalevps-\d[^\/]*'.preg_quote($suffix, '/').'$/', (string) $a['name']) === 1)['browser_download_url'] ?? null;
        $latest = ltrim((string) $release['tag_name'], 'v');
        $result = [...$empty, 'latest' => $latest, 'available' => version_compare($latest, $current, '>'), 'notes' => Str::limit((string) ($release['body'] ?? ''), 8000), 'url' => $release['html_url'] ?? null, 'published' => $release['published_at'] ?? null, 'asset' => $asset('.zip'), 'checksum' => $asset('.zip.sha256'), 'signature' => $asset('.zip.sig')];

        return $this->remember($key, $result, 3600);
    }

    /**
     * @param  array{current:string, latest:?string, available:bool, notes:string, url:?string, published:?string, asset:?string, checksum:?string, signature:?string, error:?string}  $result
     * @return array{current:string, latest:?string, available:bool, notes:string, url:?string, published:?string, asset:?string, checksum:?string, signature:?string, error:?string}
     */
    private function remember(string $key, array $result, int $seconds): array
    {
        Cache::put($key, $result, $seconds);

        return $result;
    }

    public function install(): SystemUpdate
    {
        $release = $this->check(true);
        if (! $release['available'] || $release['asset'] === null) {
            throw new ShopException($release['error'] ?? 'نسخه تازه‌ای برای نصب نیست.');
        }
        if ($this->progress->active()) {
            throw new ShopException('یک به‌روزرسانی دیگر در حال اجراست.');
        }
        $this->progress->start();
        $this->progress->step(1);
        $zip = storage_path('app/tmp/update-'.Str::lower(Str::random(10)).'.zip');
        File::ensureDirectoryExists(dirname($zip), 0750);
        try {
            $this->download($release['asset'], $zip);
            $this->progress->step(2);
            $this->verify($zip, $release);

            return $this->installFromFile($zip, (string) $release['latest']);
        } catch (Throwable $e) {
            // خطای دانلود یا بررسی، پیش از رسیدن به installFromFile؛ تا وضعیت «در حال اجرا» باقی نماند
            $this->progress->fail(Str::limit($e->getMessage(), 300));

            throw $e;
        } finally {
            File::delete($zip);
        }
    }

    /** پیشرفت دانلود از Guzzle؛ مقدار کل و دریافت‌شده بر حسب بایت */
    private function reportDownload(int|float $total, int|float $done): void
    {
        $this->progress->download((int) $done, (int) $total);
    }

    private function download(string $url, string $target): void
    {
        try {
            $response = Http::connectTimeout(10)
                ->timeout(600)
                ->withOptions(['progress' => $this->reportDownload(...)])
                ->sink($target)
                ->get($url);
        } catch (ConnectionException) {
            throw new ShopException('دانلود بسته به‌روزرسانی ناموفق بود. دوباره تلاش کنید.');
        }
        if (! $response->successful() || ! is_file($target) || filesize($target) < 1000) {
            throw new ShopException('بسته به‌روزرسانی کامل دانلود نشد.');
        }
    }

    /** @param array<string,mixed> $release */
    private function verify(string $zip, array $release): void
    {
        if ($release['checksum'] !== null) {
            $expected = strtolower(substr(trim(Http::timeout(20)->get($release['checksum'])->body()), 0, 64));
            if (! hash_equals($expected, (string) hash_file('sha256', $zip))) {
                throw new ShopException('بسته به‌روزرسانی سالم نیست (checksum یکی نیست) و نصب نشد.');
            }
        }
        $key = trim((string) config('platform.update.public_key'));
        if ($key === '') {
            return; // بدون کلید عمومی، اعتماد به HTTPS و حساب GitHub است
        }
        if ($release['signature'] === null) {
            throw new ShopException('این بسته امضا ندارد و نصب نشد.');
        }
        $signature = (string) base64_decode(trim(Http::timeout(20)->get($release['signature'])->body()), true);
        if (! self::signed((string) hash_file('sha256', $zip), $signature, $key)) {
            throw new ShopException('امضای بسته به‌روزرسانی معتبر نیست و نصب نشد.');
        }
    }

    /** امضای Ed25519 روی sha256 بسته؛ اگر sodium روی هاست نباشد با phpseclib بررسی می‌شود. */
    public static function signed(string $message, string $signature, string $publicKey): bool
    {
        $raw = (string) base64_decode($publicKey, true);
        if (strlen($raw) !== 32 || strlen($signature) !== 64) {
            return false;
        }
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            return sodium_crypto_sign_verify_detached($signature, $message, $raw);
        }
        // سرآیند ثابت DER برای کلید عمومی Ed25519
        $key = PublicKeyLoader::load("-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin('302a300506032b6570032100').$raw)."\n-----END PUBLIC KEY-----");

        return $key instanceof EC\PublicKey && $key->verify($message, $signature);
    }

    /** نصب از بسته ZIP (دانلودشده یا آپلودشده از پنل). */
    public function installFromFile(string $zip, ?string $expected = null): SystemUpdate
    {
        if (($command = self::command()) !== null) {
            throw new ShopException('در داکر، نسخه تازه با این دستور روی سرور نصب می‌شود: '.$command);
        }
        $lock = Cache::lock('system-update', 1800);
        if (! $lock->get()) {
            throw new ShopException('یک به‌روزرسانی دیگر در حال اجراست.');
        }
        if (! $this->progress->active()) {
            $this->progress->start();
        }
        $temp = storage_path('app/tmp/update-'.Str::lower(Str::random(10)));
        $rollback = storage_path('app/rollback-'.date('YmdHis'));
        $update = null;
        $schema = null;
        $migrating = false;
        $log = [];
        $this->sweep();
        try {
            File::ensureDirectoryExists($temp, 0750);
            $this->progress->step(3);
            ModuleManager::extract($zip, $temp);
            $this->progress->step(4);
            $root = is_file($temp.'/artisan') ? $temp : (string) dirname((glob($temp.'/*/artisan') ?: [''])[0]);
            $version = trim((string) @file_get_contents($root.'/VERSION'));
            if (! is_file($root.'/artisan') || $version === '' || ! is_dir($root.'/vendor')) {
                throw new ShopException('این فایل بسته کامل نصب نیست (artisan، VERSION و vendor لازم است).');
            }
            if ($expected !== null && $version !== $expected) {
                throw new ShopException('نسخه داخل بسته با نسخه اعلام‌شده یکی نیست.');
            }
            $required = (string) (json_decode((string) @file_get_contents($root.'/composer.json'), true)['require']['php'] ?? '');
            if ($required !== '' && ! Version::satisfies(PHP_VERSION, $required)) {
                throw new ShopException('این نسخه به PHP '.$required.' نیاز دارد؛ نسخه این سرور '.PHP_VERSION.' است.');
            }
            $this->assertWritable($root);
            // اول حالت تعمیر، بعد بکاپ؛ تا اگر نسخه تازه شکست خورد، سفارشی که در این فاصله ثبت شده از دست نرود
            $this->progress->step(5);
            Artisan::call('down', ['--retry' => 15]);
            $backup = $this->backups->create('before_update', '');
            $update = SystemUpdate::query()->create(['from_version' => (string) config('platform.version'), 'to_version' => $version, 'status' => 'running', 'backup_file' => $backup->file]);
            $schema = SchemaSnapshot::take();
            $log[] = 'بکاپ ساخته شد: '.$backup->file;
            $this->progress->step(6);
            $log[] = $this->swap($root, $rollback).' فایل جایگزین شد';
            $this->refresh();
            $migrating = true;
            $this->progress->step(7);
            $log[] = $this->migrate();
            $this->progress->step(8);
            $this->finish($update, 'done', $log);
            $this->progress->finish();
        } catch (Throwable $e) {
            $log[] = 'خطا: '.$e->getMessage();
            if (is_dir($rollback)) {
                $this->progress->detail('برگشت به نسخه قبلی');
                $this->undo($rollback);
                $this->refresh();
                $log[] = 'فایل‌های نسخه قبلی برگشت';
                if ($update?->backup_file !== null && $migrating) {
                    try {
                        $changed = $schema?->restore() ?? [];
                        $changed !== [] && $log[] = 'ساختار '.count($changed).' جدول به شکل قبل برگشت';
                        $this->backups->restore(BackupService::directory().'/'.$update->backup_file, '', false);
                        $log[] = 'دیتابیس به وضعیت قبل برگشت';
                    } catch (Throwable $inner) {
                        report($inner);
                        $log[] = 'برگشت دیتابیس ناموفق بود: '.$inner->getMessage();
                    }
                }
            }
            $update !== null && $this->finish($update, 'failed', $log);
            $this->progress->fail(Str::limit($e->getMessage(), 300));
            throw $e instanceof ShopException ? $e : new ShopException('به‌روزرسانی کامل نشد و نسخه قبلی برگشت. خطا: '.Str::limit($e->getMessage(), 450), 0, $e);
        } finally {
            Artisan::call('up');
            File::deleteDirectory($temp);
            File::deleteDirectory($rollback);
            Cache::forget('update-check:'.config('platform.update.channel'));
            $lock->forceRelease();
        }

        return $update;
    }

    /** باقی‌مانده به‌روزرسانی نیمه‌کاره قبلی (مثلاً قطع برق سرور) فضای دیسک را نگیرد. */
    private function sweep(): void
    {
        foreach ([...(glob(storage_path('app/rollback-*'), GLOB_ONLYDIR) ?: []), ...(glob(storage_path('app/tmp/update-*'), GLOB_ONLYDIR) ?: [])] as $old) {
            filemtime($old) < time() - 3600 && File::deleteDirectory($old);
        }
    }

    /** کد تازه همان لحظه دیده شود: کش برنامه و OPcache خالی و کارگرهای دائمی صف دوباره اجرا می‌شوند. */
    private function refresh(): void
    {
        clearstatcache(true);
        Artisan::call('optimize:clear');
        function_exists('opcache_reset') && @opcache_reset();
        Artisan::call('queue:restart');
    }

    /**
     * migration با کد نسخه تازه در یک پردازه جدا اجرا می‌شود، چون کلاس‌های نسخه قبلی هنوز در حافظه این پردازه هستند.
     * روی هاستی که proc_open بسته است، در همین پردازه انجام می‌شود.
     */
    private function migrate(): string
    {
        $php = function_exists('proc_open') ? Environment::phpBinary() : '';
        if ($php !== '') {
            try {
                $process = new Process([$php, base_path('artisan'), 'migrate', '--force', '--no-ansi'], base_path(), null, null, 900);
                $process->run();
                if ($process->isSuccessful()) {
                    return trim($process->getOutput());
                }
                $output = trim($process->getErrorOutput()."\n".$process->getOutput());
                if ($process->getExitCode() !== 127 && $process->getExitCode() !== 126) {
                    throw new RuntimeException('ساخت جدول‌های نسخه تازه ناموفق بود: '.Str::limit($output, 400));
                }
            } catch (ProcessException $e) {
                report($e); // اجرای پردازه جدا ممکن نبود؛ پایین در همین پردازه انجام می‌شود
            }
        }
        Artisan::call('migrate', ['--force' => true]);

        return trim(Artisan::output());
    }

    /** @param list<string> $log */
    private function finish(SystemUpdate $update, string $status, array $log): void
    {
        // بعد از برگشت بکاپ، ردیف این به‌روزرسانی ممکن است وجود نداشته باشد
        SystemUpdate::query()->updateOrCreate(['id' => $update->id], ['from_version' => $update->from_version, 'to_version' => $update->to_version, 'backup_file' => $update->backup_file, 'status' => $status, 'log' => implode("\n", array_filter($log))]);
    }

    private function assertWritable(string $root): void
    {
        foreach (File::directories($root) as $directory) {
            $target = base_path(basename($directory));
            if (! $this->kept(basename($directory)) && is_dir($target) && ! is_writable($target)) {
                throw new ShopException('پوشه '.basename($directory).' قابل نوشتن نیست. دسترسی فایل‌ها را درست کنید.');
            }
        }
        if (disk_free_space(base_path()) < 300 * 1024 * 1024) {
            throw new ShopException('حداقل ۳۰۰ مگابایت فضای خالی لازم است.');
        }
    }

    /** پوشه‌ها یک‌جا جابه‌جا می‌شوند، نه فایل به فایل؛ پس زمان ناسازگاری کد چند میلی‌ثانیه است. */
    private function swap(string $root, string $rollback): int
    {
        File::ensureDirectoryExists($rollback, 0750);
        $count = 0;
        foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $name) {
            if ($this->kept($name)) {
                continue;
            }
            if ($name === 'modules') {
                $count += $this->swapModules($root.'/modules', $rollback.'/modules');

                continue;
            }
            $current = base_path($name);
            if (file_exists($current) || is_link($current)) {
                rename($current, $rollback.'/'.$name) ?: throw new ShopException("جابه‌جایی {$name} ممکن نشد.");
            }
            rename($root.'/'.$name, $current) ?: throw new ShopException("نصب {$name} ممکن نشد.");
            $count++;
        }
        // public ممکن است فایل‌های خود کاربر (مثل فایل تأیید دامنه) را داشته باشد
        foreach (['.htaccess', '.well-known', '.user.ini'] as $extra) {
            if (file_exists($rollback.'/public/'.$extra) && ! file_exists(public_path($extra))) {
                is_dir($rollback.'/public/'.$extra) ? File::copyDirectory($rollback.'/public/'.$extra, public_path($extra)) : File::copy($rollback.'/public/'.$extra, public_path($extra));
            }
        }

        return $count;
    }

    /** ماژول‌هایی که مدیر خودش نصب کرده دست نمی‌خورند. */
    private function swapModules(string $new, string $rollback): int
    {
        File::ensureDirectoryExists($rollback, 0750);
        $count = 0;
        foreach (File::directories($new) as $directory) {
            $target = base_path('modules/'.basename($directory));
            is_dir($target) && rename($target, $rollback.'/'.basename($directory));
            rename($directory, $target);
            $count++;
        }

        return $count;
    }

    private function undo(string $rollback): void
    {
        // نسخه خراب اول کنار می‌رود و بعد پاک می‌شود؛ پاک کردن vendor طول می‌کشد و سایت نباید در آن فاصله بی‌فایل بماند
        $trash = $rollback.'-trash';
        File::ensureDirectoryExists($trash.'/modules', 0750);
        foreach (array_diff(scandir($rollback) ?: [], ['.', '..']) as $name) {
            if ($name === 'modules') {
                foreach (File::directories($rollback.'/modules') as $directory) {
                    $target = base_path('modules/'.basename($directory));
                    is_dir($target) && rename($target, $trash.'/modules/'.basename($directory));
                    rename($directory, $target);
                }

                continue;
            }
            $target = base_path($name);
            (is_link($target) || file_exists($target)) && rename($target, $trash.'/'.$name);
            rename($rollback.'/'.$name, $target);
        }
        File::deleteDirectory($trash);
    }

    private function kept(string $name): bool
    {
        return in_array($name, self::KEEP, true) || str_starts_with($name, '.env');
    }
}
