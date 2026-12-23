<?php

declare(strict_types=1);

namespace App\Core\Support;

/** رمز یک‌بارمصرف زمانی (RFC 6238) برای ورود دومرحله‌ای پنل. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(int $length = 32): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    public static function code(string $secret, ?int $counter = null): string
    {
        $counter ??= intdiv(time(), 30);
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '='))) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $key .= chr((int) bindec($byte));
            }
        }
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0xF;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** شمارنده پذیرفته‌شده را برمی‌گرداند تا جلوی استفاده دوباره از همان کد گرفته شود. */
    public static function verify(string $secret, string $code, int $window = 1, int $lastCounter = 0): ?int
    {
        $code = preg_replace('/\D/', '', Fa::en($code)) ?? '';
        $now = intdiv(time(), 30);
        for ($i = -$window; $i <= $window; $i++) {
            if ($now + $i > $lastCounter && hash_equals(self::code($secret, $now + $i), $code)) {
                return $now + $i;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?'.http_build_query(['secret' => $secret, 'issuer' => $issuer]);
    }
}
