<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Campaign extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['spent' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'active_from' => 'datetime',
            'active_until' => 'datetime',
            'config' => 'array',
            'budget' => 'integer',
            'spent' => 'integer',
        ];
    }

    /** @return HasMany<CampaignEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(CampaignEntry::class);
    }

    public const TYPES = ['wheel' => 'گردونه شانس', 'join_reward' => 'جایزه عضویت در کانال', 'lottery' => 'قرعه‌کشی خریداران', 'cashback' => 'بازگشت بخشی از خرید', 'welcome' => 'هدیه ورود'];

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    public function hasBudgetFor(int $amount): bool
    {
        return $this->budget === null || $this->spent + $amount <= $this->budget;
    }
}
