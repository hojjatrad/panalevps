<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property-read int|null $live_count
 * @property-read int|null $load_count
 * @property bool $is_active
 */
class Server extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['weight' => 1, 'monthly_cost' => 0, 'status' => 'unknown', 'failures' => 0, 'accepts_sales' => true, 'sort' => 0, 'is_active' => true];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array', 'capabilities' => 'array', 'structure' => 'array', 'options' => 'array', 'capacity' => 'integer', 'weight' => 'integer', 'monthly_cost' => 'integer',
            'ping_ms' => 'integer', 'failures' => 'integer', 'checked_at' => 'datetime', 'accepts_sales' => 'boolean', 'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return HasMany<Service, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /** @return HasMany<Inbound, $this> */
    public function inbounds(): HasMany
    {
        return $this->hasMany(Inbound::class);
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_server')->withPivot('inbounds');
    }

    public function can(string $capability): bool
    {
        return (bool) ($this->capabilities[$capability] ?? false);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options, $key, $default);
    }

    /** @return list<string> */
    public function auditHidden(): array
    {
        return ['credentials', 'structure', 'capabilities', 'updated_at', 'created_at', 'checked_at', 'ping_ms', 'failures', 'last_error', 'status'];
    }
}
