<?php

declare(strict_types=1);

namespace App\Telegram\Support;

/** سازنده دکمه‌های شیشه‌ای. رنگ دکمه (style) از Bot API 9.4 پشتیبانی می‌شود و نسخه‌های قدیمی نادیده‌اش می‌گیرند. */
final class Btn
{
    /** @return array<string,mixed> */
    public static function cb(string $text, string $data, ?string $style = null): array
    {
        return array_filter(['text' => $text, 'callback_data' => $data, 'style' => $style]);
    }

    /** @return array<string,mixed> */
    public static function url(string $text, string $url, ?string $style = null): array
    {
        return array_filter(['text' => $text, 'url' => $url, 'style' => $style]);
    }

    /**
     * دکمه کپی تلگرام حداکثر ۲۵۶ نویسه می‌پذیرد؛ متن بلندتر دکمه‌ای نمی‌سازد.
     *
     * @return array<string,mixed>|null
     */
    public static function copy(string $text, string $value): ?array
    {
        return $value !== '' && mb_strlen($value) <= 256 ? ['text' => $text, 'copy_text' => ['text' => $value]] : null;
    }

    /** @return array<string,mixed> */
    public static function webApp(string $text, string $url): array
    {
        return ['text' => $text, 'web_app' => ['url' => $url]];
    }
}
