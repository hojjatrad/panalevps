<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read User $user
 * @property-read Bot $bot
 */
class Ticket extends BaseModel
{
    use Auditable, BelongsToBot;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['priority' => 'normal', 'status' => 'open'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'last_reply_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<TicketDepartment, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(TicketDepartment::class, 'department_id');
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** @return HasMany<TicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }

    public const STATUSES = ['open' => 'باز', 'answered' => 'پاسخ داده شد', 'waiting' => 'در انتظار پاسخ', 'closed' => 'بسته'];

    public const PRIORITIES = ['low' => 'کم', 'normal' => 'عادی', 'high' => 'فوری'];
}
