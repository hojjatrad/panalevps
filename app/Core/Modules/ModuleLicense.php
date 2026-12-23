<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Exceptions\ShopException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * لایسنس اختیاری ماژول‌ها. ماژولی که در module.json فیلد license دارد، فقط با کلید معتبر روشن می‌شود.
 *
 * سرور سازنده ماژول این را می‌گیرد: {module, version, key, domain} و این را برمی‌گرداند: {valid, message, expires_at}
 * اگر سرور سازنده در دسترس نباشد، ماژول تا دو هفته بعد از آخرین تأیید کار می‌کند تا خرابی آن‌ها فروش شما را متوقف نکند.
 */
final class ModuleLicense
{
    private const GRACE_DAYS = 14;

    /** @var array<string, array{key:string, checked_at:int, valid:bool, expires_at:?int, message:string}>|null */
    private ?array $rows = null;

    public function __construct(private readonly string $file) {}

    public function valid(Manifest $module): bool
    {
        if ($module->license === null) {
            return true;
        }
        $row = $this->rows()[$module->id] ?? null;

        return $row !== null && $row['valid'] && ($row['expires_at'] === null || $row['expires_at'] > time()) && $row['checked_at'] > time() - self::GRACE_DAYS * 86400;
    }

    /** @return array{required:bool, valid:bool, key:string, expires_at:?int, message:string} برای نمایش؛ خود کلید کامل فرستاده نمی‌شود */
    public function describe(Manifest $module): array
    {
        $row = $this->rows()[$module->id] ?? null;
        $key = $row !== null ? $this->open($row['key']) : '';

        return ['required' => $module->license !== null, 'valid' => $this->valid($module), 'key' => $key !== '' ? '••••'.mb_substr($key, -4) : '', 'expires_at' => $row['expires_at'] ?? null, 'message' => $row['message'] ?? ''];
    }

    public function activate(Manifest $module, string $key): void
    {
        $answer = $this->ask($module, trim($key)) ?? throw new ShopException('سرور لایسنس پاسخ نداد. چند دقیقه دیگر دوباره امتحان کنید.');
        if (! $answer['valid']) {
            throw new ShopException('کلید لایسنس پذیرفته نشد'.($answer['message'] !== '' ? ': '.$answer['message'] : '.'));
        }
        $this->store($module->id, ['key' => Crypt::encryptString(trim($key)), 'checked_at' => time()] + $answer);
    }

    /** بررسی روزانه؛ نتیجه false یعنی سازنده لایسنس را باطل کرده یا مهلت تمام شده است. */
    public function recheck(Manifest $module): bool
    {
        $row = $this->rows()[$module->id] ?? null;
        if ($module->license === null || $row === null) {
            return $module->license === null;
        }
        $answer = $this->ask($module, $this->open($row['key']));
        if ($answer !== null) {
            $this->store($module->id, ['key' => $row['key'], 'checked_at' => time()] + $answer);
        }

        return $this->valid($module);
    }

    /** @return array{valid:bool, expires_at:?int, message:string}|null خالی یعنی سرور پاسخ درست نداد */
    private function ask(Manifest $module, string $key): ?array
    {
        try {
            $response = Http::connectTimeout(6)->timeout(15)->withoutRedirecting()->acceptJson()->post((string) $module->license, ['module' => $module->id, 'version' => $module->version, 'key' => $key, 'domain' => (string) parse_url((string) config('app.url'), PHP_URL_HOST)]);
        } catch (ConnectionException) {
            return null;
        }
        $json = $response->json();
        if (! is_array($json) || ! is_bool($json['valid'] ?? null) || $response->serverError()) {
            return null;
        }
        $until = strtotime((string) ($json['expires_at'] ?? ''));

        return ['valid' => $json['valid'], 'expires_at' => $until !== false ? $until : null, 'message' => Str::limit((string) ($json['message'] ?? ''), 200)];
    }

    private function open(string $sealed): string
    {
        try {
            return Crypt::decryptString($sealed);
        } catch (Throwable) {
            return ''; // کلید برنامه عوض شده است؛ لایسنس باید دوباره وارد شود
        }
    }

    /** @return array<string, array{key:string, checked_at:int, valid:bool, expires_at:?int, message:string}> */
    private function rows(): array
    {
        return $this->rows ??= (array) json_decode((string) @file_get_contents($this->file), true);
    }

    /** @param array{key:string, checked_at:int, valid:bool, expires_at:?int, message:string} $row */
    private function store(string $id, array $row): void
    {
        $this->rows = [...$this->rows(), $id => $row];
        File::ensureDirectoryExists(dirname($this->file));
        file_put_contents($this->file.'.tmp', json_encode($this->rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        rename($this->file.'.tmp', $this->file);
    }
}
