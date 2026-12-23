<?php

declare(strict_types=1);

namespace App\Telegram\Support;

/** بررسی HTML پیام پیش از ذخیره؛ تلگرام پیام با تگ باز یا ناشناخته را کامل رد می‌کند. */
final class TelegramHtml
{
    private const TAGS = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'span', 'tg-spoiler', 'a', 'tg-emoji', 'code', 'pre', 'blockquote'];

    public static function error(string $html): ?string
    {
        $stack = [];
        $offset = 0;
        while (($at = strpos($html, '<', $offset)) !== false) {
            if (preg_match('/\G<(\/?)([a-z][a-z0-9-]*)((?:\s+[a-z-]+(?:="[^"<>]*")?)*)\s*>/i', $html, $m, 0, $at) !== 1) {
                return 'نویسه < فقط برای قالب‌بندی است. اگر خود علامت را می‌خواهید، &lt; بنویسید.';
            }
            $tag = strtolower($m[2]);
            if (! in_array($tag, self::TAGS, true)) {
                return "تلگرام تگ <{$tag}> را نمی‌شناسد. تگ‌های مجاز: b، i، u، s، code، pre، a و blockquote.";
            }
            if ($m[1] === '/' && array_pop($stack) !== $tag) {
                return "تگ </{$tag}> با تگ بازشده جفت نیست.";
            }
            if ($m[1] !== '/') {
                $stack[] = $tag;
            }
            $offset = $at + strlen($m[0]);
        }

        return $stack === [] ? null : 'تگ <'.end($stack).'> بسته نشده است.';
    }
}
