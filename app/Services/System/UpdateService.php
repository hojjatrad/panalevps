<?php

declare(strict_types=1);

namespace App\Services\System;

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
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

/**
 * به‌روزرسانی آنلاین بدون SSH: دریافت بسته از GitHub Releases، بررسی درستی، بکاپ خودکار،
 * جایگزینی فایل‌ها، اجرای migration و در صورت خطا برگشت کامل به نسخه قبلی.
 */
final class UpdateService
{
    /** چیزهایی که متعلق به نصب کاربر است و هرگز بازنویسی نمی‌شود */
    private const KEEP = ['.env', 'storage', '.git', 'public/hot', 'node_modules', 'bootstrap/cache'];

    public function __construct(private readonly BackupService $backups) {}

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
            return [...$empty, 'error' => 'سرور به GitHub دسترسی ندارد.'];
        }
        if (! $response->successful()) {
            return [...$empty, 'error' => $response->status() === 404 ? 'مخزن به‌روزرسانی پیدا نشد.' : 'GitHub پاسخ نداد (کد '.$response->status().').'];
        }
        $beta = config('platform.update.channel') === 'beta';
        $release = collect((array) $response->json())->first(fn ($r): bool => is_array($r) && empty($r['draft']) && ($beta || empty($r['prerelease'])));
        if ($release === null) {
            return [...$empty, 'error' => null, 'notes' => 'هنوز نسخه‌ای منتشر نشده است.'];
        }
        $asset = fn (string $suffix): ?string => collect((array) ($release['assets'] ?? []))->first(fn ($a): bool => str_ends_with((string) $a['name'], $suffix))['browser_download_url'] ?? null;
        $latest = ltrim((string) $release['tag_name'], 'v');
        $result = [...$empty, 'latest' => $latest, 'available' => version_compare($latest, $current, '>'), 'notes' => Str::limit((string) ($release['body'] ?? ''), 8000), 'url' => $release['html_url'] ?? null, 'published' => $release['published_at'] ?? null, 'asset' => $asset('.zip'), 'checksum' => $asset('.zip.sha256'), 'signature' => $asset('.zip.sig')];
        Cache::put($key, $result, 3600);

        return $result;
    }

    public function install(): SystemUpdate
    {
        $release = $this->check(true);
        if (! $release['available'] || $release['asset'] === null) {
            throw new ShopException($release['error'] ?? 'نسخه تازه‌ای برای نصب نیست.');
        }
        $zip = storage_path('app/tmp/update-'.Str::lower(Str::random(10)).'.zip');
        File::ensureDirectoryExists(dirname($zip), 0750);
        try {
            $this->download($release['asset'], $zip);
            $this->verify($zip, $release);

            return $this->installFromFile($zip, (string) $release['latest']);
        } finally {
            File::delete($zip);
        }
    }

    private function download(string $url, string $target): void
    {
        try {
            $response = Http::connectTimeout(10)->timeout(600)->sink($target)->get($url);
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
        $lock = Cache::lock('system-update', 1800);
        if (! $lock->get()) {
            throw new ShopException('یک به‌روزرسانی دیگر در حال اجراست.');
        }
        $temp = storage_path('app/tmp/update-'.Str::lower(Str::random(10)));
        $rollback = storage_path('app/rollback-'.date('YmdHis'));
        $update = null;
        $log = [];
        try {
            File::ensureDirectoryExists($temp, 0750);
            ModuleManager::extract($zip, $temp);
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
            $backup = $this->backups->create('before_update', '');
            $update = SystemUpdate::query()->create(['from_version' => (string) config('platform.version'), 'to_version' => $version, 'status' => 'running', 'backup_file' => $backup->file]);
            $log[] = 'بکاپ ساخته شد: '.$backup->file;
            Artisan::call('down', ['--retry' => 15]);
            $log[] = $this->swap($root, $rollback).' فایل جایگزین شد';
            Artisan::call('optimize:clear');
            Artisan::call('migrate', ['--force' => true]);
            $log[] = trim(Artisan::output());
            $this->finish($update, 'done', $log);
        } catch (Throwable $e) {
            $log[] = 'خطا: '.$e->getMessage();
            if (is_dir($rollback)) {
                $this->undo($rollback);
                $log[] = 'فایل‌های نسخه قبلی برگشت';
                if ($update?->backup_file !== null && str_contains(implode("\n", $log), 'جایگزین شد')) {
                    try {
                        $this->backups->restore(BackupService::directory().'/'.$update->backup_file, '', false);
                        $log[] = 'دیتابیس به وضعیت قبل برگشت';
                    } catch (Throwable $inner) {
                        report($inner);
                        $log[] = 'برگشت دیتابیس ناموفق بود: '.$inner->getMessage();
                    }
                }
            }
            $update !== null && $this->finish($update, 'failed', $log);
            throw $e instanceof ShopException ? $e : new ShopException('به‌روزرسانی کامل نشد و نسخه قبلی برگشت. خطا: '.Str::limit($e->getMessage(), 250), 0, $e);
        } finally {
            Artisan::call('up');
            File::deleteDirectory($temp);
            File::deleteDirectory($rollback);
            Cache::forget('update-check:'.config('platform.update.channel'));
            $lock->forceRelease();
        }

        return $update;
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
        foreach (array_diff(scandir($rollback) ?: [], ['.', '..']) as $name) {
            if ($name === 'modules') {
                foreach (File::directories($rollback.'/modules') as $directory) {
                    File::deleteDirectory(base_path('modules/'.basename($directory)));
                    rename($directory, base_path('modules/'.basename($directory)));
                }

                continue;
            }
            $target = base_path($name);
            is_link($target) || is_file($target) ? @unlink($target) : File::deleteDirectory($target);
            rename($rollback.'/'.$name, $target);
        }
    }

    private function kept(string $name): bool
    {
        return in_array($name, self::KEEP, true) || str_starts_with($name, '.env');
    }
}
