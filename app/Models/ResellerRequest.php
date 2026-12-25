<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read User $user
 * @property-read Bot $bot
 */
class ResellerRequest extends BaseModel
{
    use BelongsToBot;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
