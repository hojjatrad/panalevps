<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ResellerTier extends BaseModel
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['color' => '#f59e0b', 'discount_percent' => 0, 'commission_percent' => 0, 'min_sales' => 0, 'sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'discount_percent' => 'float',
            'commission_percent' => 'float',
            'min_sales' => 'integer',
            'max_services' => 'integer',
        ];
    }

    /** @return HasMany<Reseller, $this> */
    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class, 'tier_id');
    }
}
