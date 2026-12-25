<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * مشتری یک ربات. هر شخص در هر ربات یک رکورد جدا دارد تا کیف پول و حساب‌ها کاملاً مستقل بمانند.
 *
 * @property-read Bot $bot
 * @property-read int|null $live_count
 * @property-read int|string|null $spent
 */
class User extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, HasUuid, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['locale' => 'fa', 'balance' => 0, 'credit_limit' => 0, 'points' => 0, 'is_active' => true, 'has_blocked_bot' => false];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer', 'balance' => 'integer', 'credit_limit' => 'integer', 'points' => 'integer', 'is_active' => 'boolean', 'has_blocked_bot' => 'boolean',
            'state' => 'array', 'notify' => 'array', 'tags' => 'array', 'phone_verified_at' => 'datetime', 'test_used_at' => 'datetime', 'captcha_passed_at' => 'datetime', 'last_seen_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $user) => $user->referral_code = $user->referral_code ?: Str::lower(Str::random(9)));
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referrer_id');
    }

    /** @return HasMany<User, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referrer_id');
    }

    /** @return HasMany<Service, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<WalletTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function displayName(): string
    {
        return trim($this->first_name.' '.$this->last_name) ?: ($this->username ? '@'.$this->username : ($this->telegram_id !== null ? (string) $this->telegram_id : 'مشتری '.($this->phone ?? $this->id)));
    }

    public function auditLabel(): string
    {
        return $this->displayName();
    }

    /** موجودی قابل خرج؛ برای نماینده پس‌پرداخت سقف اعتبار هم حساب می‌شود. */
    public function spendable(): int
    {
        return max(0, $this->balance + $this->credit_limit);
    }

    public function wantsNotice(string $kind): bool
    {
        return (bool) ($this->notify[$kind] ?? true);
    }
}
