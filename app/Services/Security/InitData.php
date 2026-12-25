<?php

declare(strict_types=1);

namespace App\Services\Security;

/** بررسی امضای initData مینی‌اپ. فقط تلگرام و کسی که توکن ربات را دارد می‌تواند این امضا را بسازد. */
final class InitData
{
    public const MAX_AGE = 86400;

    /** @return array{user:array<string,mixed>, start:string}|null داده کاربر یا null اگر امضا درست نباشد یا قدیمی شده باشد */
    public static function verify(string $raw, string $botToken, int $maxAge = self::MAX_AGE): ?array
    {
        if ($raw === '' || strlen($raw) > 8192) {
            return null;
        }
        $fields = [];
        foreach (explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[urldecode($key)] = urldecode($value);
        }
        $hash = (string) ($fields['hash'] ?? '');
        unset($fields['hash']);
        ksort($fields, SORT_STRING);
        $check = implode("\n", array_map(fn (string $k, string $v): string => $k.'='.$v, array_keys($fields), $fields));
        if ($hash === '' || ! hash_equals(self::sign($check, $botToken), $hash)) {
            return null;
        }
        $age = time() - (int) ($fields['auth_date'] ?? 0);
        $user = json_decode((string) ($fields['user'] ?? ''), true);
        if ($age > $maxAge || $age < -300 || ! is_array($user) || (int) ($user['id'] ?? 0) < 1) {
            return null;
        }

        return ['user' => $user, 'start' => (string) ($fields['start_param'] ?? '')];
    }

    public static function sign(string $check, string $botToken): string
    {
        return hash_hmac('sha256', $check, hash_hmac('sha256', $botToken, 'WebAppData', true));
    }
}
