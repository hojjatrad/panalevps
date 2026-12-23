<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CannedReply extends BaseModel
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<TicketDepartment, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(TicketDepartment::class, 'department_id');
    }
}
