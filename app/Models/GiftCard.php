<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class GiftCard extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['max_uses' => 1, 'used_count' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'active_from' => 'datetime',
            'active_until' => 'datetime',
            'amount' => 'integer',
            'max_uses' => 'integer',
            'used_count' => 'integer',
        ];
    }

    /** @return HasMany<GiftCardRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(GiftCardRedemption::class);
    }
}
