<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Support\Flag;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Location extends BaseModel
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'active_from' => 'datetime',
            'active_until' => 'datetime',
        ];
    }

    /** @return HasMany<Server, $this> */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    public function label(): string
    {
        return Flag::emoji($this->country).' '.$this->name;
    }
}
