<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TxType;
use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * دفتر کل کیف پول. ردیف‌ها فقط اضافه می‌شوند و هرگز ویرایش یا حذف نمی‌شوند.
 *
 * @property-read User $user
 * @property-read Bot $bot
 */
class WalletTransaction extends BaseModel
{
    use BelongsToBot;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['type' => TxType::class, 'amount' => 'integer', 'balance_after' => 'integer', 'meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('تراکنش کیف پول قابل ویرایش نیست.'));
        static::deleting(fn () => throw new LogicException('تراکنش کیف پول قابل حذف نیست.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
