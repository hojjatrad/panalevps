<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ServiceStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property-read User $user
 * @property-read Bot $bot
 */
class Service extends BaseModel
{
    use Auditable, BelongsToBot, HasUuid, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['volume_bytes' => 0, 'used_bytes' => 0, 'days' => 0, 'device_limit' => 0, 'is_active' => true, 'auto_renew' => false, 'is_test' => false, 'price_paid' => 0];

    protected $hidden = ['links', 'secrets', 'meta', 'sub_token', 'upstream_url'];

    protected function casts(): array
    {
        return [
            'status' => ServiceStatus::class, 'volume_bytes' => 'integer', 'used_bytes' => 'integer', 'days' => 'integer', 'device_limit' => 'integer', 'starts_at' => 'datetime', 'expires_at' => 'datetime',
            'is_active' => 'boolean', 'auto_renew' => 'boolean', 'is_test' => 'boolean', 'links' => 'encrypted:array', 'secrets' => 'encrypted:array', 'inbounds' => 'array', 'meta' => 'array', 'notices' => 'array', 'price_paid' => 'integer',
            'online_at' => 'datetime', 'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $s) => $s->sub_token = $s->sub_token ?: Str::random(32));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withTrashed();
    }

    /** @return HasOne<AppAccount, $this> */
    public function account(): HasOne
    {
        return $this->hasOne(AppAccount::class);
    }

    /** @return HasMany<ServiceEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceEvent::class);
    }

    public function remainingBytes(): ?int
    {
        return $this->volume_bytes > 0 ? max(0, $this->volume_bytes - $this->used_bytes) : null;
    }

    public function usagePercent(): float
    {
        return $this->volume_bytes > 0 ? min(100, round($this->used_bytes / $this->volume_bytes * 100, 1)) : 0;
    }

    public function daysLeft(): ?int
    {
        return $this->expires_at ? max(0, (int) ceil(now()->diffInSeconds($this->expires_at, false) / 86400)) : null;
    }

    public function timePercent(): float
    {
        if ($this->expires_at === null || $this->days < 1) {
            return 0;
        }

        return max(0, min(100, round(100 - (now()->diffInSeconds($this->expires_at, false) / ($this->days * 86400) * 100), 1)));
    }

    /** لینک ثابت روی دامنه خودمان؛ با تعویض سرور عوض نمی‌شود. */
    public function subscriptionUrl(): string
    {
        $base = rtrim((string) (setting('subscription.domain') ?: config('app.url')), '/');

        return $base.'/sub/'.$this->sub_token;
    }

    /** @param array<string,mixed> $meta */
    public function record(string $type, ?string $actor = null, array $meta = []): void
    {
        $this->events()->create(['type' => $type, 'actor' => $actor, 'meta' => $meta ?: null, 'created_at' => now()]);
    }

    /** @return list<string> */
    public function auditHidden(): array
    {
        return ['links', 'secrets', 'meta', 'notices', 'synced_at', 'online_at', 'updated_at', 'created_at', 'used_bytes', 'sub_token', 'upstream_url'];
    }
}
