<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property bool $is_active */
class Inbound extends BaseModel
{
    use Auditable, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['remote_enabled' => true, 'sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return ['port' => 'integer', 'remote_enabled' => 'boolean', 'missing_at' => 'datetime', 'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** سرویس تازه روی آن ساخته می‌شود؟ */
    public function sells(): bool
    {
        return ! $this->trashed() && $this->isLive() && $this->remote_enabled && $this->missing_at === null;
    }
}
