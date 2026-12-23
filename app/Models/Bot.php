<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property-read int|string|null $month
 */
class Bot extends BaseModel
{
    use Auditable, HasActiveState, HasUuid, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['type' => 'main', 'locale' => 'fa', 'color' => '#6366f1', 'is_active' => true, 'sort' => 0];

    protected $hidden = ['token', 'token_hash', 'webhook_secret'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'telegram_id' => 'integer', 'is_active' => 'boolean', 'webhook_set_at' => 'datetime', 'last_update_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $bot): void {
            $bot->token_hash = hash('sha256', (string) $bot->token);
            $bot->webhook_secret = $bot->webhook_secret ?: Str::random(48);
        });
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isReseller(): bool
    {
        return $this->type === 'reseller';
    }

    public function link(string $start = ''): string
    {
        return 'https://t.me/'.$this->username.($start !== '' ? '?start='.$start : '');
    }
}
