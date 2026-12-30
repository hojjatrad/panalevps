<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Admin extends Authenticatable
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['two_factor_counter' => 0, 'is_active' => true];

    protected $guarded = [];

    protected $hidden = ['password', 'panel_password', 'remember_token', 'two_factor_secret', 'two_factor_recovery', 'two_factor_counter'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed', 'panel_password' => 'encrypted', 'telegram_id' => 'integer', 'bot_ids' => 'array', 'custom_permissions' => 'array', 'allowed_ips' => 'array', 'two_factor_secret' => 'encrypted', 'two_factor_recovery' => 'encrypted:array',
            'two_factor_at' => 'datetime', 'preferences' => 'array', 'is_active' => 'boolean', 'last_login_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isSuper(): bool
    {
        return $this->role?->slug === 'super';
    }

    /** مجوزها به شکل «بخش.عمل» هستند؛ مثل users.view یا users.*. */
    /** آیا این مدیر حساب پنل یک نماینده است؟ */
    public function isReseller(): bool
    {
        return Reseller::query()->where('admin_id', $this->id)->exists();
    }

    public function allowed(string $permission): bool
    {
        if (! $this->is_active || $this->role === null || ! $this->role->is_active) {
            return false;
        }
        // دسترسی اختصاصی مدیر (مثلاً نماینده) جای دسترسی نقش را می‌گیرد؛ خالی یعنی همان نقش
        $granted = $this->custom_permissions ?? $this->role->permissions ?? [];
        [$section] = explode('.', $permission, 2);

        return in_array('*', $granted, true) || in_array($permission, $granted, true) || in_array($section.'.*', $granted, true);
    }

    /** یک نفر ممکن است هم مدیر اصلی باشد و هم حساب نمایندگی داشته باشد؛ حسابی که به این ربات دسترسی دارد انتخاب می‌شود. */
    public static function forTelegram(?int $telegramId, int $botId): ?self
    {
        return $telegramId === null ? null : self::query()->with('role')->active()->where('telegram_id', $telegramId)->orderBy('id')->get()->first(fn (self $a): bool => $a->canAccessBot($botId));
    }

    public function canAccessBot(?int $botId): bool
    {
        return empty($this->bot_ids) || ($botId !== null && in_array($botId, array_map('intval', $this->bot_ids), true));
    }
}
