<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property-read User $user
 */
class Reseller extends BaseModel
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['billing' => 'prepaid', 'auto_tier' => true, 'can_have_bot' => true, 'can_have_sub' => false, 'is_active' => true, 'mirror_catalog' => false, 'own_products_enabled' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'auto_tier' => 'boolean',
            'server_ids' => 'array',
            'class_rates' => 'array',
            'granted_product_ids' => 'array',
            'max_services' => 'integer',
            'max_volume_bytes' => 'integer',
            'can_have_bot' => 'boolean',
            'can_have_sub' => 'boolean',
            'markup_percent' => 'integer',
            'mirror_catalog' => 'boolean',
            'own_products_enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<ResellerTier, $this> */
    public function tier(): BelongsTo
    {
        return $this->belongsTo(ResellerTier::class, 'tier_id');
    }

    /** @return BelongsTo<Reseller, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Reseller::class, 'parent_id');
    }

    /** @return HasMany<Reseller, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Reseller::class, 'parent_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    /** @return HasMany<Bot, $this> */
    public function bots(): HasMany
    {
        return $this->hasMany(Bot::class);
    }

    /** @return HasMany<Service, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /** @return HasMany<ResellerInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(ResellerInvoice::class);
    }

    /** بدهی فعلی نماینده پس‌پرداخت، تومان. */
    public function debt(): int
    {
        return max(0, -(int) $this->user->balance);
    }

    public function serviceLimit(): ?int
    {
        return $this->max_services ?? $this->tier?->max_services;
    }

    /** قیمت پایه‌ی هر گیگ این نماینده برای یک کلاس؛ null یعنی تعیین نشده. */
    public function classRate(int $classId): ?int
    {
        $rate = ($this->class_rates ?? [])[$classId] ?? null;

        return $rate === null ? null : (int) $rate;
    }

    /**
     * هزینه‌ی پایه‌ی یک محصول برای این نماینده = حجم (گیگ) × قیمت پایه‌ی کلاس او.
     * null یعنی نمی‌شود حساب کرد (کلاس نیست، قیمت تعیین نشده، یا حجم صفر است).
     */
    public function baseCost(int $volumeBytes, ?int $classId): ?int
    {
        $rate = $classId !== null ? $this->classRate($classId) : null;
        if ($rate === null || $volumeBytes <= 0) {
            return null;
        }

        return (int) round($volumeBytes / 1024 ** 3 * $rate);
    }

    /** آیا این نماینده اجازه دارد محصول ادمین با این شناسه را در ربات خودش بفروشد؟ */
    public function canSell(int $productId): bool
    {
        // حالت آینه‌ای: کل محصول‌های ادمین (به‌جز دلخواه) مجاز هستند
        if ($this->mirror_catalog) {
            return Product::query()->whereKey($productId)->whereNull('owner_reseller_id')->where('type', '!=', 'custom')->exists();
        }

        return in_array($productId, array_map('intval', $this->granted_product_ids ?? []), true);
    }
}
