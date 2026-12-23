<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Exceptions\ShopException;

/** تغییر امن فایل ‎.env‎: مقدارهای دیگر و توضیح‌ها دست نمی‌خورند و نوشتن یک‌جا (atomic) انجام می‌شود. */
final class EnvFile
{
    public function __construct(private readonly ?string $path = null) {}

    /** @param array<string,string|int|bool|null> $values */
    public function set(array $values): void
    {
        $path = $this->path ?? app()->environmentFilePath();
        $text = is_file($path) ? (string) file_get_contents($path) : (string) @file_get_contents(base_path('.env.example'));
        foreach ($values as $key => $value) {
            $line = $key.'='.self::quote($value);
            $pattern = '/^#?\s*'.preg_quote($key, '/').'=.*$/m';
            // جایگزین با callback تا $ و \ داخل رمزها تفسیر نشوند
            $text = preg_match('/^'.preg_quote($key, '/').'=/m', $text) === 1 ? (string) preg_replace_callback('/^'.preg_quote($key, '/').'=.*$/m', fn (): string => $line, $text, 1)
                : (preg_match($pattern, $text) === 1 ? (string) preg_replace_callback($pattern, fn (): string => $line, $text, 1) : rtrim($text)."\n".$line."\n");
        }
        $temp = $path.'.tmp-'.bin2hex(random_bytes(4));
        if (@file_put_contents($temp, $text) === false || ! @rename($temp, $path)) {
            @unlink($temp);
            throw new ShopException('فایل .env نوشته نشد. دسترسی پوشه اصلی را بررسی کنید.');
        }
        @chmod($path, 0600);
        // تنظیمات کش‌شده مقدار قبلی را نگه می‌دارد
        @unlink(app()->getCachedConfigPath());
    }

    private static function quote(string|int|bool|null $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $value = (string) $value;
        if (preg_match('/^[A-Za-z0-9_.:\/@,=+-]*$/', $value) === 1) {
            return $value;
        }

        // داخل گیومه تکی چیزی تفسیر نمی‌شود؛ اگر خود رمز گیومه تکی دارد از گیومه دوتایی با escape استفاده می‌شود
        return ! str_contains($value, "'") ? "'".$value."'" : '"'.addcslashes($value, '"\\$').'"';
    }
}
