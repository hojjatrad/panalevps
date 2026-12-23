<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Brand;
use App\Models\Category;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class BrandResource extends Resource
{
    public static function key(): string
    {
        return 'brands';
    }

    public static function model(): string
    {
        return Brand::class;
    }

    public static function label(): string
    {
        return 'برند';
    }

    public static function plural(): string
    {
        return 'برندها';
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
        return 'برندها دسته‌های فروشگاه را گروه‌بندی می‌کنند. اگر فقط یک برند داشته باشید، ربات این مرحله را رد می‌کند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('name', 'نام برند')->required()->rules('max:80'), Field::emoji('emoji'), Field::color('color', 'رنگ')->default('#6366f1'), Field::image('logo', 'لوگو'),
            Field::textarea('description', 'توضیح')->full()->rules('max:1000'), $this->botField(), ...Field::schedule(),
        ];
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام')->value(fn (Brand $b): string => trim($b->emoji.' '.$b->name)), Column::number('categories', 'دسته‌ها')->value(fn (Brand $b): int => Category::query()->where('brand_id', $b->id)->count()), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }

    public function dependents(Model $record): array
    {
        return ['دسته' => Category::query()->where('brand_id', $record->getKey())->count()];
    }

    public function moveTargets(Model $record): array
    {
        return Brand::query()->whereKeyNot($record->getKey())->limit(200)->pluck('name', 'id')->all();
    }

    public function move(Model $record, int $targetId): void
    {
        Category::query()->where('brand_id', $record->getKey())->get()->each->update(['brand_id' => $targetId]);
    }
}
