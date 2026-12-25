<?php

declare(strict_types=1);

namespace App\Models;

class Setting extends BaseModel
{
    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['bot_id' => 0, 'is_encrypted' => false];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'is_encrypted' => 'boolean',
        ];
    }
}
