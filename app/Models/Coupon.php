<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Coupon extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['type' => 'percent', 'min_order' => 0, 'per_user_limit' => 1, 'used_count' => 0, 'first_purchase_only' => false, 'audience' => 'all', 'is_active' => true];

    protected function casts(): array
    {
        return [
            'value' => 'integer', 'max_discount' => 'integer', 'min_order' => 'integer', 'usage_limit' => 'integer', 'per_user_limit' => 'integer', 'used_count' => 'integer', 'product_ids' => 'array',
            'first_purchase_only' => 'boolean', 'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $c) => $c->code = Str::upper(trim((string) $c->code)));
    }

    /** @return HasMany<CouponUsage, $this> */
    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }

    public function discountFor(int $amount): int
    {
        $discount = $this->type === 'percent' ? intdiv($amount * min(100, $this->value), 100) : $this->value;

        return min($amount, $this->max_discount ? min($discount, $this->max_discount) : $discount);
    }
}
