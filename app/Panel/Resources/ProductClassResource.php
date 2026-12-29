<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Product;
use App\Models\ProductClass;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** کلاس‌های محصول. هر کلاس قیمت پایه‌ی هر گیگ جدا برای هر نماینده دارد؛ کلاس تازه خودکار در فرم نماینده ظاهر می‌شود. */
final class ProductClassResource extends Resource
{
    public static function key(): string
    {
        return 'product-classes';
    }

    public static function model(): string
    {
        return ProductClass::class;
    }

    public static function label(): string
    {
        return 'کلاس محصول';
    }

    public static function plural(): string
    {
        return 'کلاس‌های محصول';
    }

    public static function permission(): string
    {
        return 'catalog';
    }

    public static function icon(): string
    {
        return 'tag';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'گروه‌بندی قیمت گیگ، مثل «اقتصادی» و «ویژه». برای هر کلاس در فرم هر نماینده یک قیمت پایه‌ی هر گیگ تعیین می‌شود.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('name', 'نام کلاس')->required()->rules('max:60')->placeholder('مثلاً ویژه'),
            Field::number('sort', 'ترتیب نمایش')->default(0),
            Field::toggle('is_active', 'فعال')->default(true)->help('کلاس غیرفعال در فرم نماینده نمایش داده نمی‌شود.'),
        ];
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام'),
            Column::number('products', 'محصولات')->value(fn (ProductClass $c): int => $c->products_count ?? 0),
        ];
    }

    public function query(Builder $query): void
    {
        $query->withCount('products');
    }

    public function dependents(Model $record): array
    {
        return ['محصول' => Product::query()->where('product_class_id', $record->getKey())->count()];
    }
}
