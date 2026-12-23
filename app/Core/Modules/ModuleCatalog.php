<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Core\Support\Version;
use App\Exceptions\ShopException;
use App\Services\System\UpdateService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * نصب ماژول از مخزن رسمی. فهرست، فایل index.json در نسخه‌ای با برچسب modules در GitHub Releases است:
 * {"modules":[{"id","name","version","description","type","core","author","icon","color","zip","sha256","sig"}]}
 */
final class ModuleCatalog
{
    private const CACHE = 'module-catalog';

    public function __construct(private readonly ModuleManager $modules) {}

    /** @return array{items:list<array<string,mixed>>, error:?string} */
    public function list(bool $fresh = false): array
    {
        $known = $fresh ? null : Cache::get(self::CACHE);
        if (! is_array($known)) {
            $known = $this->fetch();
            Cache::put(self::CACHE, $known, $known['error'] === null ? 3600 : 300);
        }
        $core = (string) config('platform.version');
        $items = [];
        foreach ($known['items'] as $row) {
            $installed = $this->modules->all()[$row['id']] ?? null;
            $items[] = [...$row, 'installed' => $installed?->version, 'update' => $installed !== null && version_compare($row['version'], $installed->version, '>'), 'compatible' => Version::satisfies($core, $row['core'])];
        }

        return ['items' => $items, 'error' => $known['error']];
    }

    public function install(string $id): Manifest
    {
        $row = collect($this->list(true)['items'])->firstWhere('id', $id) ?? throw new ShopException('این ماژول در مخزن رسمی پیدا نشد.');
        if (! $row['compatible']) {
            throw new ShopException('این ماژول به نسخه '.$row['core'].' سیستم نیاز دارد. اول سیستم را به‌روز کنید.');
        }
        $zip = storage_path('app/tmp/catalog-'.Str::lower(Str::random(10)).'.zip');
        File::ensureDirectoryExists(dirname($zip), 0750);
        try {
            try {
                $response = Http::connectTimeout(8)->timeout(120)->sink($zip)->get($row['zip']);
            } catch (ConnectionException) {
                $response = null;
            }
            if ($response === null || ! $response->successful() || ! is_file($zip)) {
                throw new ShopException('ماژول دانلود نشد. دوباره امتحان کنید.');
            }
            $hash = (string) hash_file('sha256', $zip);
            if (! hash_equals($row['sha256'], $hash)) {
                throw new ShopException('فایل دانلودشده سالم نیست و نصب نشد.');
            }
            $public = trim((string) config('platform.update.public_key'));
            if ($public !== '' && ! UpdateService::signed($hash, (string) base64_decode($row['sig'], true), $public)) {
                throw new ShopException('امضای ماژول معتبر نیست و نصب نشد.');
            }
            $manifest = $this->modules->installFromZip($zip);
            if ($manifest->id !== $id) {
                throw new ShopException('محتوای فایل با ماژول انتخاب‌شده یکی نیست.');
            }

            return $manifest;
        } finally {
            File::delete($zip);
        }
    }

    /** @return array{items:list<array{id:string,name:string,version:string,description:string,type:string,core:string,author:string,icon:string,color:string,zip:string,sha256:string,sig:string}>, error:?string} */
    private function fetch(): array
    {
        try {
            $response = Http::connectTimeout(6)->timeout(15)->acceptJson()->get('https://github.com/'.config('platform.update.repository').'/releases/download/modules/index.json');
        } catch (ConnectionException) {
            return ['items' => [], 'error' => 'سرور به GitHub دسترسی ندارد؛ ماژول را از فایل نصب کنید.'];
        }
        if ($response->status() === 404) {
            return ['items' => [], 'error' => null]; // هنوز ماژولی منتشر نشده است
        }
        if (! $response->successful() || ! is_array($response->json('modules'))) {
            return ['items' => [], 'error' => 'فهرست ماژول‌های رسمی خوانده نشد.'];
        }
        $items = [];
        foreach ($response->json('modules') as $m) {
            // ردیف ناقص یا آدرس غیر HTTPS کنار گذاشته می‌شود تا یک اشتباه در فهرست، بقیه را از کار نیندازد
            if (! is_array($m) || preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', (string) ($m['id'] ?? '')) !== 1 || ! str_starts_with((string) ($m['zip'] ?? ''), 'https://') || preg_match('/^[a-f0-9]{64}$/', strtolower((string) ($m['sha256'] ?? ''))) !== 1 || empty($m['version'])) {
                continue;
            }
            $text = fn (string $key, string $default = ''): string => is_scalar($m[$key] ?? null) ? Str::limit((string) $m[$key], 500) : $default;
            $items[] = ['id' => (string) $m['id'], 'name' => $text('name', (string) $m['id']), 'version' => $text('version'), 'description' => $text('description'), 'type' => $text('type', 'feature'), 'core' => $text('core', '*'), 'author' => $text('author'), 'icon' => $text('icon', 'puzzle-piece'), 'color' => $text('color', 'slate'), 'zip' => (string) $m['zip'], 'sha256' => strtolower((string) $m['sha256']), 'sig' => (string) ($m['sig'] ?? '')];
        }

        return ['items' => $items, 'error' => null];
    }
}
