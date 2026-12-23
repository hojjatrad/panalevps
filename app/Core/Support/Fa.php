<?php

declare(strict_types=1);

namespace App\Core\Support;

use DateTimeInterface;

/** ابزارهای زبان فارسی: ارقام، مبلغ، حجم و نرمال‌سازی متن. */
final class Fa
{
    private const EN = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    private const FA = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    private const AR = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    public static function digits(string|int|float $value): string
    {
        $enabled = config('platform.persian_digits', true) && app()->getLocale() === 'fa';

        return $enabled ? str_replace(self::EN, self::FA, (string) $value) : (string) $value;
    }

    public static function en(string $value): string
    {
        return str_replace([...self::FA, ...self::AR, '٬', '٫'], [...self::EN, ...self::EN, ',', '.'], $value);
    }

    public static function number(int|float $value, int $decimals = 0): string
    {
        $formatted = number_format($value, $decimals, '.', ',');
        if ($decimals > 0) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }
        $out = self::digits($formatted);

        return $out === $formatted ? $out : str_replace([',', '.'], ['٬', '٫'], $out);
    }

    public static function money(int|float $toman): string
    {
        return self::number($toman).' '.__('bot.units.toman');
    }

    public static function bytes(int|float $bytes): string
    {
        if ($bytes >= 1024 ** 4) {
            return self::number($bytes / 1024 ** 4, 2).' '.__('bot.units.tb');
        }
        if ($bytes >= 1024 ** 3) {
            return self::number($bytes / 1024 ** 3, 2).' '.__('bot.units.gb');
        }

        return self::number($bytes / 1024 ** 2, $bytes > 0 ? 1 : 0).' '.__('bot.units.mb');
    }

    public static function volume(int $bytes): string
    {
        return $bytes <= 0 ? (string) __('bot.units.unlimited') : self::bytes($bytes);
    }

    public static function days(int $days): string
    {
        return $days <= 0 ? (string) __('bot.units.unlimited') : self::digits($days).' '.__('bot.units.day');
    }

    /** یکسان‌سازی «ی» و «ک» عربی و ارقام، برای جستجوی درست در متن فارسی. */
    public static function normalize(string $text): string
    {
        return trim(self::en(str_replace(['ي', 'ى', 'ك', 'ة', "\u{200F}", "\u{200E}"], ['ی', 'ی', 'ک', 'ه', '', ''], $text)));
    }

    /** مبلغ واردشده توسط کاربر مثل «۱۵۰٬۰۰۰» را به عدد صحیح تبدیل می‌کند؛ ورودی نامعتبر null می‌دهد. */
    public static function parseAmount(?string $text): ?int
    {
        // کاربر ممکن است «۵۰٬۰۰۰ تومان» یا «50,000» بنویسد؛ واحد و جداکننده‌ها حذف می‌شوند
        $clean = preg_replace('/[\s,،٬.\x{200c}]|تومان|تومن/u', '', self::en((string) $text)) ?? '';

        return preg_match('/^\d{1,12}$/', $clean) === 1 ? (int) $clean : null;
    }

    public static function ago(?DateTimeInterface $date): string
    {
        if ($date === null) {
            return '—';
        }
        $seconds = now()->getTimestamp() - $date->getTimestamp();
        foreach ([[31536000, 'سال'], [2592000, 'ماه'], [86400, 'روز'], [3600, 'ساعت'], [60, 'دقیقه']] as [$unit, $label]) {
            if (abs($seconds) >= $unit) {
                return self::digits(intdiv(abs($seconds), $unit))." {$label} ".($seconds >= 0 ? 'پیش' : 'دیگر');
            }
        }

        return 'همین حالا';
    }

    public static function progress(float $percent, int $length = 10): string
    {
        $filled = (int) round(max(0, min(100, $percent)) / 100 * $length);

        return str_repeat('▰', $filled).str_repeat('▱', $length - $filled);
    }

    public static function card(string $number): string
    {
        return implode('-', str_split(preg_replace('/\D/', '', self::en($number)) ?? '', 4));
    }
}
