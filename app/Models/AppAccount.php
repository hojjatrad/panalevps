<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * نام کاربری و رمز نرم‌افزار اختصاصی؛ مستقل از کاربر داخل پنل VPN تا با تعویض سرور ثابت بماند.
 *
 * @property-read User $user
 * @property-read Bot $bot
 * @property-read int|null $live_devices
 */
class AppAccount extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['max_devices' => 2, 'is_active' => true, 'failed_attempts' => 0];

    protected $hidden = ['password', 'password_encrypted'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'password_encrypted' => 'encrypted', 'max_devices' => 'integer', 'is_active' => 'boolean', 'failed_attempts' => 'integer', 'locked_until' => 'datetime', 'last_login_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** @return HasMany<AppDevice, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(AppDevice::class);
    }

    /** @return HasMany<AppLoginLog, $this> */
    public function loginLogs(): HasMany
    {
        return $this->hasMany(AppLoginLog::class);
    }

    /**
     * سرویس‌هایی که این حساب می‌بیند: یا یک سرویس مشخص یا همه سرویس‌های کاربر.
     *
     * @return Builder<Service>
     */
    public function visibleServices(): Builder
    {
        return Service::query()->where('user_id', $this->user_id)->when($this->service_id !== null, fn (Builder $q) => $q->whereKey($this->service_id));
    }
}
