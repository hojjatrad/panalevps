<?php

declare(strict_types=1);

namespace App\Telegram\Support;

/** متن قالب‌دار تلگرام (entities) را به HTML برمی‌گرداند. طول‌ها در تلگرام بر حسب UTF-16 هستند. */
final class EntityHtml
{
    /** @param list<array<string,mixed>> $entities */
    public static function render(string $text, array $entities): string
    {
        if ($entities === []) {
            return e($text, false);
        }
        $units = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $length = intdiv(strlen($units), 2);
        $open = $close = [];
        // تگ بیرونی باید زودتر باز و دیرتر بسته شود
        usort($entities, fn (array $a, array $b): int => [$a['offset'], $b['length']] <=> [$b['offset'], $a['length']]);
        foreach ($entities as $entity) {
            [$start, $end] = self::tags($entity);
            if ($start === '') {
                continue;
            }
            $from = (int) $entity['offset'];
            $open[$from] = ($open[$from] ?? '').$start;
            $to = min($length, $from + (int) $entity['length']);
            $close[$to] = $end.($close[$to] ?? '');
        }
        $points = array_values(array_unique([0, ...array_keys($open), ...array_keys($close), $length]));
        sort($points);
        $out = '';
        foreach ($points as $i => $point) {
            $out .= ($close[$point] ?? '').($open[$point] ?? '');
            $next = $points[$i + 1] ?? $length;
            $out .= e(mb_convert_encoding(substr($units, $point * 2, ($next - $point) * 2), 'UTF-8', 'UTF-16LE'), false);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $entity
     * @return array{0:string,1:string}
     */
    private static function tags(array $entity): array
    {
        return match ($entity['type'] ?? '') {
            'bold' => ['<b>', '</b>'], 'italic' => ['<i>', '</i>'], 'underline' => ['<u>', '</u>'], 'strikethrough' => ['<s>', '</s>'], 'spoiler' => ['<tg-spoiler>', '</tg-spoiler>'], 'code' => ['<code>', '</code>'], 'pre' => ['<pre>', '</pre>'],
            'blockquote', 'expandable_blockquote' => ['<blockquote>', '</blockquote>'], 'text_link' => ['<a href="'.e((string) ($entity['url'] ?? '')).'">', '</a>'],
            'custom_emoji' => ['<tg-emoji emoji-id="'.e((string) ($entity['custom_emoji_id'] ?? '')).'">', '</tg-emoji>'], default => ['', ''],
        };
    }
}
