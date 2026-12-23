<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Core\Support\Version;
use App\Payments\GatewayRegistry;
use App\Vpn\PanelRegistry;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * کشف، بارگذاری، فعال‌سازی و نصب ماژول‌ها.
 * وضعیت در فایل نگه داشته می‌شود تا هسته پیش از اتصال به دیتابیس هم بالا بیاید،
 * و کلاس‌ها بدون composer dump-autoload بارگذاری می‌شوند تا نصب با ZIP روی هاست اشتراکی کار کند.
 */
final class ModuleManager
{
    /** @var array<string, Manifest>|null */
    private ?array $manifests = null;

    /** @var array<string, bool>|null */
    private ?array $state = null;

    /** @var array<string, string> ماژول‌هایی که بالا نیامده‌اند و دلیل آن */
    public array $failures = [];

    /** @var array<string, string> فضای نام ← پوشه کلاس‌ها */
    private static array $namespaces = [];

    private static bool $registered = false;

    private readonly ModuleLicense $licenses;

    public function __construct(private readonly Application $app, private readonly string $path, private readonly string $stateFile)
    {
        $this->licenses = new ModuleLicense(dirname($stateFile).'/module-licenses.json');
    }

    public function licenses(): ModuleLicense
    {
        return $this->licenses;
    }

    /** @return array<string, Manifest> */
    public function all(): array
    {
        if ($this->manifests !== null) {
            return $this->manifests;
        }
        $this->manifests = [];
        foreach (glob($this->path.'/*/module.json') ?: [] as $file) {
            try {
                $manifest = Manifest::load(dirname($file));
                $this->manifests[$manifest->id] = $manifest;
            } catch (Throwable $e) {
                $this->failures[basename(dirname($file))] = $e->getMessage();
            }
        }

        return $this->manifests;
    }

    public function find(string $id): Manifest
    {
        return $this->all()[$id] ?? throw new RuntimeException("ماژول «{$id}» پیدا نشد.");
    }

    public function isEnabled(string $id): bool
    {
        $manifest = $this->all()[$id] ?? null;

        // ماژول پولی تا وارد شدن کلید، خاموش می‌ماند
        return $manifest !== null && ($this->state()[$id] ?? ($manifest->enabledByDefault && $manifest->license === null));
    }

    /** @return array<string, Manifest> */
    public function enabled(): array
    {
        return array_filter($this->all(), fn (Manifest $m): bool => $this->isEnabled($m->id));
    }

    public function register(): void
    {
        foreach ($this->all() as $manifest) {
            $this->autoload($manifest);
        }
        foreach ($this->enabled() as $manifest) {
            $this->registerModule($manifest);
        }
    }

    private function registerModule(Manifest $manifest): void
    {
        try {
            foreach ($manifest->gateways as $class) {
                $this->app->make(GatewayRegistry::class)->register($class, $manifest->id);
            }
            foreach ($manifest->panels as $class) {
                $this->app->make(PanelRegistry::class)->register($class, $manifest->id);
            }
            if ($manifest->provider !== null) {
                $this->app->register($manifest->provider);
            }
        } catch (Throwable $e) {
            // ماژول خراب نباید کل ربات را از کار بیندازد
            $this->failures[$manifest->id] = $e->getMessage();
            Log::error("module [{$manifest->id}] failed to load: ".$e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * بارگذاری کلاس‌های ماژول با بارگذار خودمان. بارگذار Composer در بسته نصب فقط فهرست ثابت کلاس‌ها را می‌شناسد
     * (classmap-authoritative) و ماژولی را که بعداً اضافه شود پیدا نمی‌کند.
     */
    private function autoload(Manifest $manifest): void
    {
        self::$namespaces[$manifest->namespace] = $manifest->path.'/src/';
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        spl_autoload_register(static function (string $class): void {
            foreach (self::$namespaces as $prefix => $directory) {
                if (str_starts_with($class, $prefix)) {
                    $file = $directory.strtr(substr($class, strlen($prefix)), '\\', '/').'.php';
                    if (is_file($file)) {
                        require_once $file;
                    }

                    return;
                }
            }
        });
    }

    public function enable(string $id): void
    {
        $manifest = $this->find($id);
        $this->assertCompatible($manifest);
        if (! $this->licenses->valid($manifest)) {
            throw new RuntimeException("ماژول «{$manifest->name}» لایسنس لازم دارد. اول کلید آن را وارد کنید.");
        }
        foreach ($manifest->requires as $dependency => $constraint) {
            if (! $this->isEnabled($dependency)) {
                throw new RuntimeException("ابتدا ماژول «{$dependency}» را فعال کنید.");
            }
        }
        $this->migrate($manifest);
        $this->setState($id, true);
    }

    public function disable(string $id): void
    {
        $manifest = $this->find($id);
        foreach ($this->enabled() as $other) {
            if (isset($other->requires[$id])) {
                throw new RuntimeException("ماژول «{$other->name}» به «{$manifest->name}» وابسته است. اول آن را غیرفعال کنید.");
            }
        }
        $this->setState($id, false);
    }

    public function assertCompatible(Manifest $manifest): void
    {
        $core = (string) config('platform.version');
        if (! Version::satisfies($core, $manifest->core)) {
            throw new RuntimeException("این ماژول به نسخه {$manifest->core} هسته نیاز دارد؛ نسخه فعلی {$core} است.");
        }
        foreach ($manifest->requires as $dependency => $constraint) {
            $found = $this->all()[$dependency] ?? null;
            if ($found === null || ! Version::satisfies($found->version, $constraint)) {
                throw new RuntimeException("این ماژول به «{$dependency}» نسخه {$constraint} نیاز دارد.");
            }
        }
    }

    public function migrate(Manifest $manifest): void
    {
        if (is_dir($manifest->path.'/database/migrations')) {
            Artisan::call('migrate', ['--path' => $manifest->path.'/database/migrations', '--realpath' => true, '--force' => true]);
        }
    }

    /**
     * بررسی روزانه لایسنس‌ها؛ ماژولی که سازنده‌اش کلید را باطل کرده خاموش می‌شود.
     *
     * @return list<string> نام ماژول‌های خاموش‌شده
     */
    public function recheckLicenses(): array
    {
        $off = [];
        foreach ($this->enabled() as $manifest) {
            if ($manifest->license !== null && ! $this->licenses->recheck($manifest)) {
                $this->setState($manifest->id, false);
                $off[] = $manifest->name;
            }
        }

        return $off;
    }

    /** نصب از ZIP: ابتدا در پوشه موقت باز و بررسی می‌شود و فقط در صورت سالم بودن جای نسخه قبلی را می‌گیرد. */
    public function installFromZip(string $zipPath): Manifest
    {
        $temp = storage_path('app/tmp/module-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($temp);
        try {
            self::extract($zipPath, $temp);
            $root = is_file($temp.'/module.json') ? $temp : dirname((glob($temp.'/*/module.json') ?: [''])[0]);
            if (! is_file($root.'/module.json')) {
                throw new RuntimeException('در فایل ZIP، module.json پیدا نشد.');
            }
            $manifest = Manifest::load($root);
            $this->assertCompatible($manifest);
            $existing = $this->all()[$manifest->id] ?? null;
            $target = $existing !== null ? $existing->path : $this->path.'/'.str_replace(' ', '', ucwords(str_replace('-', ' ', $manifest->id)));
            $backup = null;
            if (is_dir($target)) {
                $backup = $target.'.bak-'.time();
                File::moveDirectory($target, $backup);
            }
            try {
                File::copyDirectory($root, $target);
                $this->manifests = null;
                $installed = $this->find($manifest->id);
                $this->autoload($installed);
                $this->migrate($installed);
            } catch (Throwable $e) {
                File::deleteDirectory($target);
                if ($backup !== null) {
                    File::moveDirectory($backup, $target);
                }
                $this->manifests = null;
                throw $e;
            }
            if ($backup !== null) {
                File::deleteDirectory($backup);
            }

            return $installed;
        } finally {
            File::deleteDirectory($temp);
        }
    }

    public function uninstall(string $id): void
    {
        $manifest = $this->find($id);
        $this->disable($id);
        File::deleteDirectory($manifest->path);
        $this->manifests = null;
    }

    /** باز کردن امن ZIP؛ مسیرهای بیرون از پوشه مقصد (Zip Slip) رد می‌شوند. */
    public static function extract(string $zipPath, string $target): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('فایل ZIP باز نشد یا خراب است.');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            if (str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $name) || preg_match('/^[a-z]:/i', $name)) {
                $zip->close();
                throw new RuntimeException('فایل ZIP مسیر ناامن دارد و نصب نشد.');
            }
        }
        if ($total > 600 * 1024 * 1024) {
            $zip->close();
            throw new RuntimeException('حجم فایل ZIP بیش از حد مجاز است.');
        }
        $zip->extractTo($target);
        $zip->close();
    }

    /** @return array<string, bool> */
    private function state(): array
    {
        if ($this->state === null) {
            $data = json_decode((string) @file_get_contents($this->stateFile), true);
            $this->state = is_array($data) ? array_map('boolval', $data) : [];
        }

        return $this->state;
    }

    private function setState(string $id, bool $enabled): void
    {
        $state = $this->state();
        $state[$id] = $enabled;
        File::ensureDirectoryExists(dirname($this->stateFile));
        file_put_contents($this->stateFile.'.tmp', json_encode($state, JSON_PRETTY_PRINT));
        rename($this->stateFile.'.tmp', $this->stateFile);
        $this->state = $state;
    }
}
