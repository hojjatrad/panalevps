<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Security\Permissions;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use App\Services\Resellers\ResellerService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ApiKey extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['rate_limit' => 60, 'is_active' => true];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['abilities' => 'array', 'allowed_ips' => 'array', 'rate_limit' => 'integer', 'is_active' => 'boolean', 'last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * توکن خام فقط همین یک بار برگردانده می‌شود و در دیتابیس فقط هش آن می‌ماند.
     *
     * @param  array<string,mixed>  $attributes
     * @return array{0:self,1:string}
     */
    public static function issue(array $attributes): array
    {
        $plain = 'pvk_'.Str::random(44);

        return [self::query()->create([...$attributes, 'prefix' => substr($plain, 0, 10), 'token_hash' => hash('sha256', $plain)]), $plain];
    }

    /** کلید تازه با همان دسترسی‌ها؛ کلید قبلی همان لحظه باطل می‌شود. */
    public function rotate(): string
    {
        $plain = 'pvk_'.Str::random(44);
        $this->update(['prefix' => substr($plain, 0, 10), 'token_hash' => hash('sha256', $plain)]);

        return $plain;
    }

    public static function resolve(string $plain): ?self
    {
        $key = self::query()->where('token_hash', hash('sha256', $plain))->active()->first();

        return $key !== null && ($key->expires_at === null || $key->expires_at->isFuture()) ? $key : null;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** ثبت سفارش از راه API؛ جدا از دسترسی به بخش‌های پنل. */
    public function sells(): bool
    {
        return array_intersect(['*', 'shop.*', 'shop.sell'], $this->abilities ?? []) !== [];
    }

    /**
     * مدیر مجازی این کلید؛ همه بررسی‌های دسترسی پنل برای API هم همین‌طور اجرا می‌شود.
     * کلیدی که برای ربات یک نماینده است، هیچ‌وقت بیشتر از خود نماینده اجازه ندارد.
     */
    public function actor(): Admin
    {
        $granted = $this->abilities ?? [];
        if ($this->bot?->isReseller()) {
            $own = new Role(['slug' => 'reseller', 'permissions' => ResellerService::PERMISSIONS, 'is_active' => true]);
            $limit = (new Admin(['is_active' => true]))->setRelation('role', $own);
            $granted = array_values(array_filter(Permissions::expand($granted), fn (string $p): bool => $limit->allowed($p)));
        }
        $admin = new Admin(['name' => 'API: '.$this->name, 'is_active' => true, 'bot_ids' => $this->bot_id !== null ? [$this->bot_id] : null]);

        return $admin->setRelation('role', new Role(['slug' => 'api', 'name' => 'API', 'permissions' => $granted, 'is_active' => true]));
    }
}
