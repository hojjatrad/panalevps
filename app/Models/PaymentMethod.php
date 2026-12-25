<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentMethod extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['min_amount' => 0, 'fee_percent' => 0, 'fee_fixed' => 0, 'audience' => 'all', 'sort' => 0, 'is_active' => true];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array', 'min_amount' => 'integer', 'max_amount' => 'integer', 'fee_percent' => 'float', 'fee_fixed' => 'integer', 'product_ids' => 'array',
            'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime',
        ];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        $value = data_get($this->config, $key);

        return $value === null || $value === '' ? $default : $value;
    }

    public function feeFor(int $amount): int
    {
        return $this->fee_fixed + (int) ceil($amount * $this->fee_percent / 100);
    }

    public function accepts(int $amount): bool
    {
        return $amount >= $this->min_amount && ($this->max_amount === null || $amount <= $this->max_amount);
    }

    public function caption(): string
    {
        return trim(($this->emoji ? $this->emoji.' ' : '').$this->title);
    }
}
