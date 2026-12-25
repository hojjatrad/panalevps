<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class ResellerTierResource extends Resource
{
    public static function key(): string
    {
        return 'reseller-tiers';
    }

    public static function model(): string
    {
        return ResellerTier::class;
    }

    public static function label(): string
    {
        return 'سطح نمایندگی';
    }

    public static function plural(): string
    {
        return 'سطح‌های نمایندگی';
    }

    public static function permission(): string
    {
        return 'resellers';
    }

    public static function icon(): string
    {
        return 'medal';
    }

    public static function color(): string
    {
        return 'amber';
    }

    public static function help(): string
    {
        return 'هر سطح تخفیف خودش را دارد و با رسیدن فروش ۳۰ روز به حد نصاب، نماینده خودکار ارتقا می‌گیرد.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function scoped(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('name', 'نام سطح')->required()->rules('max:60'), Field::emoji('emoji')->default('🥉'), Field::color('color', 'رنگ')->default('#f59e0b'), Field::decimal('discount_percent', 'تخفیف')->required()->default(10)->rules('max:95')->suffix('درصد'),
            Field::decimal('commission_percent', 'پورسانت از فروش زیرنماینده')->default(0)->rules('max:50')->suffix('درصد'), Field::money('min_sales', 'فروش لازم در ۳۰ روز')->default(0)->suffix('تومان')->help('برای ارتقای خودکار. صفر یعنی فقط دستی.'), Field::number('max_services', 'سقف تعداد سرویس')->help('خالی یعنی نامحدود'), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام')->value(fn (ResellerTier $t): string => trim($t->emoji.' '.$t->name)), Column::text('discount_percent', 'تخفیف')->value(fn (ResellerTier $t): string => Fa::digits($t->discount_percent).'٪'), Column::money('min_sales', 'فروش لازم'), Column::number('count', 'نماینده')->value(fn (ResellerTier $t): int => $t->resellers()->count())];
    }

    public function dependents(Model $record): array
    {
        return ['نماینده' => Reseller::query()->where('tier_id', $record->getKey())->count()];
    }

    public function moveTargets(Model $record): array
    {
        return ResellerTier::query()->whereKeyNot($record->getKey())->pluck('name', 'id')->all();
    }

    public function move(Model $record, int $targetId): void
    {
        Reseller::query()->where('tier_id', $record->getKey())->get()->each->update(['tier_id' => $targetId]);
    }
}
