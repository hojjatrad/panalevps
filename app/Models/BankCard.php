<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\SoftDeletes;

class BankCard extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'daily_limit' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }
}
