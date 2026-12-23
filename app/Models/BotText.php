<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;

class BotText extends BaseModel
{
    use Auditable;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['bot_id' => 0, 'locale' => 'fa'];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
        ];
    }
}
