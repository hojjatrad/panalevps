<?php

declare(strict_types=1);

namespace App\Models;

class Backup extends BaseModel
{
    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['type' => 'manual', 'size' => 0];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'size' => 'integer',
        ];
    }
}
