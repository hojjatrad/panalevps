<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\SoftDeletes;

class Broadcast extends BaseModel
{
    use Auditable, BelongsToBot, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['per_second' => 20, 'pin' => false, 'status' => 'draft', 'cursor' => 0, 'total' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0];

    protected function casts(): array
    {
        return [
            'buttons' => 'array',
            'filters' => 'array',
            'pin' => 'boolean',
            'per_second' => 'integer',
            'cursor' => 'integer',
            'total' => 'integer',
            'sent' => 'integer',
            'failed' => 'integer',
            'blocked' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public const STATUSES = ['draft' => 'پیش‌نویس', 'scheduled' => 'زمان‌بندی‌شده', 'running' => 'در حال ارسال', 'paused' => 'متوقف', 'done' => 'پایان‌یافته', 'cancelled' => 'لغوشده'];
}
