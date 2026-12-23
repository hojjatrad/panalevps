<?php

declare(strict_types=1);

namespace App\Core\Support;

final class Flag
{
    /** کد دو حرفی کشور را به ایموجی پرچم تبدیل می‌کند. */
    public static function emoji(?string $code): string
    {
        if ($code === null || ! preg_match('/^[a-z]{2}$/i', $code)) {
            return '🌐';
        }

        return mb_chr(0x1F1E6 + ord(strtoupper($code)[0]) - 65).mb_chr(0x1F1E6 + ord(strtoupper($code)[1]) - 65);
    }
}
