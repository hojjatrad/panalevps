<?php

declare(strict_types=1);

namespace App\Core\Support;

final class Version
{
    /** شرط‌هایی مثل ">=1.0 <2.0" یا "^1.2" یا "*" را بررسی می‌کند. */
    public static function satisfies(string $version, string $constraint): bool
    {
        foreach (preg_split('/[\s,]+/', trim($constraint)) ?: [] as $part) {
            if ($part === '' || $part === '*') {
                continue;
            }
            if (str_starts_with($part, '^')) {
                $base = substr($part, 1);
                if (version_compare($version, $base, '<') || version_compare($version, ((int) $base + 1).'.0.0', '>=')) {
                    return false;
                }

                continue;
            }
            preg_match('/^(>=|<=|>|<|=|!=)?\s*(.+)$/', $part, $m);
            $operator = ($m[1] ?? '') === '' ? '=' : $m[1];
            if (! version_compare($version, $m[2] ?? '0', $operator)) {
                return false;
            }
        }

        return true;
    }
}
