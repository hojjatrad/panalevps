<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** قیمت فروش نماینده برای یک محصول ادمین، در ربات خودش. هزینه‌ی کسرشده از کیف پول همیشه قیمت پایه‌ی اوست. */
class ResellerOffer extends BaseModel
{
    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'markup_percent' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Bot, $this> */
    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
