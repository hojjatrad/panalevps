<?php

declare(strict_types=1);

namespace App\Core\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** تبدیل تاریخ میلادی و شمسی بدون وابستگی به افزونه intl (روی خیلی از هاست‌ها نصب نیست). */
final class Jalali
{
    public const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];

    public const WEEKDAYS = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];

    /** @return array{0:int,1:int,2:int} */
    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $offsets = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $offsets[$gm - 1];
        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }

        return $days < 186
            ? [$jy, 1 + intdiv($days, 31), 1 + ($days % 31)]
            : [$jy, 7 + intdiv($days - 186, 30), 1 + (($days - 186) % 30)];
    }

    /** @return array{0:int,1:int,2:int} */
    public static function toGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd
            + ($jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * intdiv(--$days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $lengths = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        for ($gm = 0; $gm < 13 && $gd > $lengths[$gm]; $gm++) {
            $gd -= $lengths[$gm];
        }

        return [$gy, $gm, $gd];
    }

    public static function format(?DateTimeInterface $date, string $format = 'Y/m/d H:i'): string
    {
        if ($date === null) {
            return '—';
        }
        $local = CarbonImmutable::instance($date)->setTimezone((string) config('platform.display_timezone', 'Asia/Tehran'));
        [$y, $m, $d] = self::fromGregorian($local->year, $local->month, $local->day);
        $out = '';
        foreach (str_split($format) as $char) {
            $out .= match ($char) {
                'Y' => (string) $y,
                'y' => substr((string) $y, -2),
                'm' => sprintf('%02d', $m),
                'n' => (string) $m,
                'd' => sprintf('%02d', $d),
                'j' => (string) $d,
                'F' => self::MONTHS[$m - 1],
                'l' => self::WEEKDAYS[$local->dayOfWeek],
                'H', 'i', 's' => $local->format($char),
                default => $char,
            };
        }

        return Fa::digits($out);
    }

    /** ورودی شمسی کاربر (با ارقام فارسی یا انگلیسی) را به زمان UTC تبدیل می‌کند. */
    public static function parse(?string $value): ?CarbonImmutable
    {
        $value = trim(Fa::en((string) $value));
        if (! preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/', $value, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > 31) {
            return null;
        }
        if ($y < 1700) {
            [$y, $mo, $d] = self::toGregorian($y, $mo, $d);
        }

        return CarbonImmutable::create($y, $mo, $d, (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), (string) config('platform.display_timezone', 'Asia/Tehran'))?->utc();
    }
}
