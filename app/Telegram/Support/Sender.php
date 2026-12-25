<?php

declare(strict_types=1);

namespace App\Telegram\Support;

use App\Telegram\Api\TelegramClient;

/** ارسال یک Screen به هر چت. محدودیت طول کپشن تلگرام اینجا رعایت می‌شود تا تگ HTML نصفه نماند. */
final class Sender
{
    private const CAPTION_LIMIT = 1024;

    private const TEXT_LIMIT = 4096;

    /** @param array<string,mixed> $extra */
    public static function send(TelegramClient $tg, int|string $chat, Screen $screen, array $extra = []): mixed
    {
        $keyboard = $screen->keyboard();
        $base = ['chat_id' => $chat, 'parse_mode' => 'HTML', ...$extra];
        if ($screen->photo !== null) {
            $method = 'send'.ucfirst($screen->mediaType);
            if (self::length($screen->text) <= self::CAPTION_LIMIT) {
                return $tg->call($method, [...$base, $screen->mediaType => $screen->photo, 'caption' => $screen->text, 'reply_markup' => $keyboard]);
            }
            // متن بلندتر از ظرفیت کپشن است: رسانه جدا و متن کامل با دکمه‌ها در پیام بعدی
            $tg->call($method, [...$base, $screen->mediaType => $screen->photo]);
        }
        $parts = self::split($screen->text);
        $last = array_pop($parts);
        foreach ($parts as $part) {
            $tg->call('sendMessage', [...$base, 'text' => $part, 'link_preview_options' => ['is_disabled' => true]]);
        }

        return $tg->call('sendMessage', [...$base, 'text' => $last, 'reply_markup' => $keyboard, 'link_preview_options' => ['is_disabled' => true]]);
    }

    /** تلگرام طول متن را پس از حذف تگ‌ها و با واحد UTF-16 می‌شمارد. */
    public static function length(string $html): int
    {
        return intdiv(strlen(mb_convert_encoding(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), 'UTF-16LE')), 2);
    }

    /**
     * متن بلند از مرز خط (و اگر یک خط خیلی بلند باشد از مرز کلمه) بریده می‌شود.
     * تگ‌های باز در پایان هر تکه بسته و در تکه بعد دوباره باز می‌شوند تا تلگرام پیام را رد نکند.
     *
     * @return non-empty-list<string>
     */
    public static function split(string $html, int $limit = self::TEXT_LIMIT): array
    {
        if (self::length($html) <= $limit) {
            return [$html];
        }
        $parts = [];
        $current = '';
        /** @var list<array{0:string,1:string}> $open نام تگ و متن کامل آن */
        $open = [];
        foreach (self::pieces($html, $limit) as $piece) {
            if (self::length($current.$piece) > $limit && trim(strip_tags($current)) !== '') {
                $parts[] = rtrim($current).implode('', array_map(fn (array $t): string => "</{$t[0]}>", array_reverse($open)));
                $current = implode('', array_column($open, 1));
            }
            $current .= $piece;
            preg_match_all('#<(/?)([a-z][a-z0-9-]*)[^>]*>#i', $piece, $tags, PREG_SET_ORDER);
            foreach ($tags as $tag) {
                $tag[1] === '/' ? array_pop($open) : $open[] = [$tag[2], $tag[0]];
            }
        }
        $parts[] = $current;

        return $parts;
    }

    /** @return list<string> کوچک‌ترین تکه‌هایی که بینشان می‌شود برید */
    private static function pieces(string $html, int $limit): array
    {
        $out = [];
        foreach (preg_split('/(?<=\n)/', $html, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            if (self::length($line) <= $limit) {
                $out[] = $line;

                continue;
            }
            foreach (preg_split('/(<[^>]*>|\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                self::length($word) <= $limit ? $out[] = $word : array_push($out, ...(preg_split('/(&[a-z0-9\#]+;|.)/iu', $word, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: []));
            }
        }

        return $out;
    }
}
