<?php

declare(strict_types=1);

namespace App\Core\Support;

/**
 * اتصال حروف و ترتیب راست‌به‌چپ برای رسم متن فارسی با GD.
 * کتابخانه GD حروف فارسی را جدا و برعکس می‌نویسد، پس شکل درست هر حرف را خودمان می‌سازیم.
 */
final class PersianShaper
{
    /** حرف => [تنها، آخر، اول، وسط]؛ مقدار صفر یعنی حرف به بعدی نمی‌چسبد. */
    private const FORMS = [
        'آ' => [0xFE81, 0xFE82, 0, 0], 'أ' => [0xFE83, 0xFE84, 0, 0], 'ؤ' => [0xFE85, 0xFE86, 0, 0], 'إ' => [0xFE87, 0xFE88, 0, 0],
        'ئ' => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C], 'ا' => [0xFE8D, 0xFE8E, 0, 0], 'ب' => [0xFE8F, 0xFE90, 0xFE91, 0xFE92],
        'ة' => [0xFE93, 0xFE94, 0, 0], 'ت' => [0xFE95, 0xFE96, 0xFE97, 0xFE98], 'ث' => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C],
        'ج' => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0], 'ح' => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4], 'خ' => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8],
        'د' => [0xFEA9, 0xFEAA, 0, 0], 'ذ' => [0xFEAB, 0xFEAC, 0, 0], 'ر' => [0xFEAD, 0xFEAE, 0, 0], 'ز' => [0xFEAF, 0xFEB0, 0, 0],
        'س' => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4], 'ش' => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8], 'ص' => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC],
        'ض' => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0], 'ط' => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4], 'ظ' => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8],
        'ع' => [0xFEC9, 0xFECA, 0xFECB, 0xFECC], 'غ' => [0xFECD, 0xFECE, 0xFECF, 0xFED0], 'ف' => [0xFED1, 0xFED2, 0xFED3, 0xFED4],
        'ق' => [0xFED5, 0xFED6, 0xFED7, 0xFED8], 'ك' => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC], 'ل' => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0],
        'م' => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4], 'ن' => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8], 'ه' => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC],
        'و' => [0xFEED, 0xFEEE, 0, 0], 'ي' => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4], 'پ' => [0xFB56, 0xFB57, 0xFB58, 0xFB59],
        'چ' => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D], 'ژ' => [0xFB8A, 0xFB8B, 0, 0], 'ک' => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91],
        'گ' => [0xFB92, 0xFB93, 0xFB94, 0xFB95], 'ی' => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF],
    ];

    /** لا، لآ، لأ، لإ => [تنها، چسبیده به قبل] */
    private const LAM_ALEF = ['ا' => [0xFEFB, 0xFEFC], 'آ' => [0xFEF5, 0xFEF6], 'أ' => [0xFEF7, 0xFEF8], 'إ' => [0xFEF9, 0xFEFA]];

    public static function shape(string $text): string
    {
        $chars = mb_str_split($text);
        $glyphs = [];
        $count = count($chars);
        for ($i = 0; $i < $count; $i++) {
            $char = $chars[$i];
            if (! isset(self::FORMS[$char])) {
                if ($char !== "\u{200C}" && $char !== "\u{200B}") {
                    $glyphs[] = $char;
                }

                continue;
            }
            $joinsPrev = $i > 0 && isset(self::FORMS[$chars[$i - 1]]) && self::FORMS[$chars[$i - 1]][2] !== 0;
            if ($char === 'ل' && isset($chars[$i + 1], self::LAM_ALEF[$chars[$i + 1]])) {
                $glyphs[] = mb_chr(self::LAM_ALEF[$chars[$i + 1]][$joinsPrev ? 1 : 0]);
                $i++;

                continue;
            }
            $joinsNext = isset($chars[$i + 1], self::FORMS[$chars[$i + 1]]) && self::FORMS[$char][2] !== 0;
            $form = $joinsPrev ? ($joinsNext ? 3 : 1) : ($joinsNext ? 2 : 0);
            $glyphs[] = mb_chr(self::FORMS[$char][$form] ?: self::FORMS[$char][$joinsPrev ? 1 : 0]);
        }

        return self::reorder(implode('', $glyphs));
    }

    /** ترتیب نمایش را برعکس می‌کند ولی تکه‌های لاتین و عددی را سالم نگه می‌دارد. */
    private static function reorder(string $text): string
    {
        if (! preg_match('/[\x{0600}-\x{06EF}\x{FB50}-\x{FEFF}]/u', $text)) {
            return $text;
        }
        preg_match_all('/[A-Za-z0-9۰-۹٬٫.,:\/@#_%+\-]+(?:[ ][A-Za-z0-9.@_\-]+)*|./us', $text, $m);

        return strtr(implode('', array_reverse($m[0])), ['(' => ')', ')' => '(', '«' => '»', '»' => '«', '[' => ']', ']' => '[']);
    }
}
