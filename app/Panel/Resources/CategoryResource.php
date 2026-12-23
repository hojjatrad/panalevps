<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class CategoryResource extends Resource
{
    public static function key(): string
    {
        return 'categories';
    }

    public static function model(): string
    {
        return Category::class;
    }

    public static function label(): string
    {
        return 'دسته';
    }

    public static function plural(): string
    {
        return 'دسته‌بندی‌ها';
    }

    public static function permission(): string
    {
        return 'catalog';
    }

    public static function icon(): string
    {
        return 'folders';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'دسته‌ها می‌توانند تودرتو باشند؛ مثلاً «یک‌ماهه» داخل «آلمان».';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('name', 'نام دسته')->required()->rules('max:80'), Field::emoji('emoji'),
            Field::relation('brand_id', 'برند', Brand::class)->placeholder('بدون برند'),
            Field::relation('parent_id', 'دسته مادر', Category::class, 'name', fn ($q) => $record !== null ? $q->whereKeyNot($record->getKey()) : $q)->placeholder('دسته اصلی'),
            Field::image('image', 'تصویر'), Field::textarea('description', 'توضیح')->full()->rules('max:1000'), $this->botField(), ...Field::schedule(),
        ];
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام')->value(fn (Category $c): string => trim($c->emoji.' '.$c->name)), Column::text('parent', 'دسته مادر')->value(fn (Category $c): ?string => $c->parent?->name),
            Column::text('brand', 'برند')->value(fn (Category $c): ?string => $c->brand?->name)->secondary(), Column::number('products', 'محصولات')->value(fn (Category $c): int => $c->products_count ?? 0), $this->botColumn(),
        ];
    }

    public function query(Builder $query): void
    {
        $query->withCount('products');
    }

    public function with(): array
    {
        return ['bot', 'brand', 'parent'];
    }

    public function filters(): array
    {
        return [Filter::make('brand_id', 'برند', fn (): array => Brand::query()->pluck('name', 'id')->all()), $this->botFilter()];
    }

    public function saving(array $data, ?Model $record): array
    {
        // دسته نباید داخل زیرمجموعه خودش برود
        for ($parent = $data['parent_id'] ?? null, $i = 0; $parent !== null && $record !== null && $i < 20; $i++) {
            if ($parent === $record->getKey()) {
                throw new ShopException('یک دسته نمی‌تواند داخل زیرمجموعه خودش باشد.');
            }
            $parent = Category::query()->whereKey($parent)->value('parent_id');
        }

        return $data;
    }

    public function dependents(Model $record): array
    {
        return ['محصول' => Product::query()->where('category_id', $record->getKey())->count(), 'زیردسته' => Category::query()->where('parent_id', $record->getKey())->count()];
    }

    public function moveTargets(Model $record): array
    {
        return Category::query()->whereKeyNot($record->getKey())->where(fn ($q) => $q->whereNull('parent_id')->orWhere('parent_id', '!=', $record->getKey()))->limit(300)->pluck('name', 'id')->all();
    }

    public function move(Model $record, int $targetId): void
    {
        Product::query()->where('category_id', $record->getKey())->get()->each->update(['category_id' => $targetId]);
        Category::query()->where('parent_id', $record->getKey())->get()->each->update(['parent_id' => $targetId]);
    }
}
