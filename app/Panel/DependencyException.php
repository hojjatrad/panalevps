<?php

declare(strict_types=1);

namespace App\Panel;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;

/** حذف به‌خاطر موارد وابسته متوقف شد؛ پنل به‌جای حذف، غیرفعال کردن یا انتقال را پیشنهاد می‌دهد. */
final class DependencyException extends ShopException
{
    /**
     * @param  array<string,int>  $dependents
     * @param  array<int|string,string>  $targets
     */
    public function __construct(public readonly array $dependents, public readonly array $targets = [])
    {
        $parts = array_map(fn (string $label, int $count): string => Fa::digits($count).' '.$label, array_keys($dependents), $dependents);
        parent::__construct('این مورد به '.implode('، ', $parts).' وصل است و حذف نشد.');
    }
}
