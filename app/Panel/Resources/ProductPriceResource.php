<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ResellerTier;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class ProductPriceResource extends Resource
{
    public static function key(): string
    {
        return 'product-prices';
    }

    public static function model(): string
    {
        return ProductPrice::class;
    }

    public static function label(): string
    {
        return 'قیمت ویژه';
    }

    public static function plural(): string
    {
        return 'قیمت ویژه ربات و نماینده';
    }

    public static function hiddenFromBotAdmins(): bool
    {
        return true;
    }

    public static function permission(): string
    {
        return 'discounts';
    }

    public static function icon(): string
    {
        return 'percent';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'برای هر ربات یا هر سطح نمایندگی می‌توانید قیمت جدا بگذارید یا محصول را پنهان کنید.';
    }

    public static function scoped(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::relation('product_id', 'محصول', Product::class)->required(), $this->botField(), ...(($this->admin->bot_ids ?? []) === [] ? [Field::relation('tier_id', 'سطح نمایندگی', ResellerTier::class)->placeholder('همه خریداران')] : []),
            Field::money('price', 'قیمت')->suffix('تومان')->help('خالی یعنی قیمت اصلی محصول'), Field::decimal('price_usd', 'قیمت ارزی (تتر)'), Field::toggle('is_hidden', 'این محصول در این ربات پنهان باشد'),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (empty($data['bot_id']) && empty($data['tier_id'])) {
            throw new ShopException('یک ربات یا یک سطح نمایندگی انتخاب کنید.');
        }
        $same = ProductPrice::query()->where('product_id', $data['product_id'])->where('bot_id', $data['bot_id'] ?? null)->where('tier_id', $data['tier_id'] ?? null)->when($record !== null, fn ($q) => $q->whereKeyNot($record?->getKey()))->exists();
        if ($same) {
            throw new ShopException('برای این محصول با همین شرایط قبلاً قیمت ثبت شده است.');
        }

        return $data;
    }

    public function columns(): array
    {
        return [
            Column::text('product', 'محصول')->value(fn (ProductPrice $p): ?string => $p->product?->name), Column::money('base', 'قیمت اصلی')->value(fn (ProductPrice $p): ?int => $p->product?->price)->secondary(), Column::money('price', 'قیمت ویژه')->sortable(),
            Column::text('tier', 'سطح')->value(fn (ProductPrice $p): string => ResellerTier::query()->whereKey($p->tier_id)->value('name') ?? 'همه'), $this->botColumn(), Column::badge('is_hidden', 'نمایش', ['0' => ['دیده می‌شود', 'emerald'], '1' => ['پنهان', 'slate']]),
        ];
    }

    public function with(): array
    {
        return ['product', 'bot'];
    }

    public function search(): array
    {
        return ['product.name'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }

    public function title(Model $record): string
    {
        return (string) ($record->getRelationValue('product')->name ?? '#'.$record->getKey());
    }
}
