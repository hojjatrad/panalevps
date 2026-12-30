<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Support\Fa;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property bool $is_active */
class Product extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    /** @return BelongsTo<Reseller, $this> */
    public function ownerReseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class, 'owner_reseller_id');
    }

    protected $attributes = ['type' => 'volume', 'volume_bytes' => 0, 'days' => 0, 'device_limit' => 0, 'price' => 0, 'cost' => 0, 'sold_count' => 0, 'audience' => 'all', 'sort' => 0, 'is_active' => true];

    public const TYPES = ['volume' => 'حجمی', 'time' => 'زمانی', 'unlimited' => 'نامحدود', 'custom' => 'حجم دلخواه', 'test' => 'تست رایگان', 'dedicated' => 'سرور اختصاصی یا آی‌پی ثابت'];

    protected function casts(): array
    {
        return [
            'volume_bytes' => 'integer', 'days' => 'integer', 'device_limit' => 'integer', 'price' => 'integer', 'price_usd' => 'float', 'sale_price' => 'integer', 'cost' => 'integer',
            'sale_from' => 'datetime', 'sale_until' => 'datetime', 'custom' => 'array', 'quantity_discounts' => 'array', 'options' => 'array', 'stock' => 'integer', 'max_per_user' => 'integer', 'sold_count' => 'integer',
            'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsToMany<Server, $this> */
    public function servers(): BelongsToMany
    {
        return $this->belongsToMany(Server::class, 'product_server')->withPivot('inbounds');
    }

    /** @return HasMany<ProductPrice, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /** @return HasMany<StockItem, $this> */
    public function stockItems(): HasMany
    {
        return $this->hasMany(StockItem::class);
    }

    public function onSale(): bool
    {
        return $this->sale_price !== null && $this->sale_price < $this->price
            && ($this->sale_from === null || $this->sale_from->isPast()) && ($this->sale_until === null || $this->sale_until->isFuture());
    }

    public function summary(): string
    {
        $parts = [];
        if ($this->type !== 'custom') {
            $parts[] = Fa::volume($this->volume_bytes);
            $parts[] = Fa::days($this->days);
        }
        if ($this->device_limit > 0) {
            $parts[] = Fa::digits($this->device_limit).' کاربره';
        }

        return implode(' • ', $parts);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options, $key, $default);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ProductClass, $this> */
    public function productClass(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ProductClass::class, 'product_class_id');
    }
}
