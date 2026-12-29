<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerOffer;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Services\Resellers\ResellerOffers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** قیمت فروش نماینده برای محصول ادمین در ربات او. قیمت نباید کمتر از قیمت پایه‌ی نماینده باشد. */
final class ResellerOfferResource extends Resource
{
    public static function key(): string
    {
        return 'reseller-offers';
    }

    public static function model(): string
    {
        return ResellerOffer::class;
    }

    public static function label(): string
    {
        return 'قیمت نماینده';
    }

    public static function plural(): string
    {
        return 'قیمت‌های فروش نماینده';
    }

    public static function permission(): string
    {
        return 'resellers';
    }

    public static function icon(): string
    {
        return 'tag';
    }

    public static function color(): string
    {
        return 'emerald';
    }

    public static function help(): string
    {
        return 'محصول ادمین را که نماینده مجاز است، با قیمت فروش نماینده در ربات او فعال می‌کنید. هزینه‌ی کسرشده از کیف پول نماینده همیشه قیمت پایه‌ی اوست.';
    }

    public function fields(?Model $record): array
    {
        return [
            Field::relation('bot_id', 'ربات نماینده', Bot::class, 'username', fn (Builder $q) => $q->whereNotNull('reseller_id'))->required(),
            Field::relation('product_id', 'محصول ادمین', Product::class, 'name', fn (Builder $q) => $q->whereNull('owner_reseller_id')->where('type', '!=', 'custom'))->required(),
            Field::money('price', 'قیمت فروش نماینده')->required()->suffix('تومان'),
            Field::toggle('is_active', 'فعال در ربات')->default(true),
        ];
    }

    public function columns(): array
    {
        return [
            Column::text('bot', 'ربات')->value(fn (ResellerOffer $o): string => '@'.($o->bot?->username ?? '—'))->secondary(),
            Column::text('product', 'محصول')->value(fn (ResellerOffer $o): string => (string) ($o->product?->name ?? '—')),
            Column::money('price', 'قیمت فروش'),
        ];
    }

    public function with(): array
    {
        return ['bot', 'product'];
    }

    public function saving(array $data, ?Model $record): array
    {
        $bot = Bot::query()->find((int) ($data['bot_id'] ?? $record?->getAttribute('bot_id')));
        $reseller = $bot?->reseller_id !== null ? Reseller::query()->find($bot->reseller_id) : null;
        $product = Product::query()->find((int) ($data['product_id'] ?? $record?->getAttribute('product_id')));
        if ($bot === null || $reseller === null || $product === null) {
            throw new ShopException('ربات یا محصول نامعتبر است.');
        }
        app(ResellerOffers::class)->assertPrice($reseller, $bot, $product, (int) ($data['price'] ?? 0), $record?->getKey());

        return $data;
    }
}
