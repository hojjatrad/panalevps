<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** کلاس محصول، مثل «اقتصادی» یا «ویژه». قیمت پایه‌ی هر گیگ هر کلاس برای هر نماینده جدا تعیین می‌شود. */
class ProductClass extends BaseModel
{
    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['sort' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'product_class_id');
    }
}
