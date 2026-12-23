<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Product;
use App\Models\Server;
use App\Models\StockItem;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class StockItemResource extends Resource
{
    public static function key(): string
    {
        return 'stock';
    }

    public static function model(): string
    {
        return StockItem::class;
    }

    public static function label(): string
    {
        return 'کانفیگ آماده';
    }

    public static function plural(): string
    {
        return 'انبار کانفیگ';
    }

    public static function permission(): string
    {
        return 'catalog';
    }

    public static function icon(): string
    {
        return 'archive';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'کانفیگ‌های آماده‌ای که دستی وارد می‌کنید و ربات می‌فروشد. هر خط یک کانفیگ است.';
    }

    public static function scoped(): bool
    {
        return false;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::relation('product_id', 'محصول', Product::class)->required(), Field::relation('server_id', 'سرور انبار', Server::class, 'name', fn ($q) => $q->where('driver', 'manual'))->required(),
            $record === null ? Field::textarea('items', 'کانفیگ‌ها')->required()->rules('max:500000')->virtual()->full()->ltr()->help('هر خط یک کانفیگ. برای کانفیگ چندخطی مثل WireGuard، بین آن‌ها یک خط شامل --- بگذارید.') : Field::textarea('content', 'کانفیگ')->required()->full()->ltr()->rules('max:20000'),
            Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public function create(array $data, array $input): Model
    {
        $text = str_replace("\r", '', (string) $input['items']);
        $items = array_values(array_unique(array_filter(array_map('trim', str_contains($text, "\n---") ? (preg_split('/^-{3,}\s*$/m', $text) ?: []) : explode("\n", $text)))));
        $known = StockItem::query()->withTrashed()->whereIn('content_hash', array_map(fn (string $i): string => hash('sha256', $i), $items))->pluck('content_hash')->all();
        $last = null;
        foreach ($items as $item) {
            if (! in_array(hash('sha256', $item), $known, true)) {
                $last = StockItem::query()->create([...$data, 'content' => $item]);
            }
        }

        return $last ?? throw new ShopException('همه این کانفیگ‌ها قبلاً در انبار ثبت شده‌اند.');
    }

    public function columns(): array
    {
        return [
            Column::code('content', 'کانفیگ')->value(fn (StockItem $i): string => Str::limit(strtok((string) $i->content, "\n") ?: '', 46)), Column::text('product', 'محصول')->value(fn (StockItem $i): ?string => $i->product?->name), Column::text('server', 'سرور')->value(fn (StockItem $i): ?string => $i->server?->name)->secondary(),
            Column::badge('status', 'وضعیت', ['available' => ['آماده فروش', 'emerald'], 'sold' => ['فروخته‌شده', 'slate']]), Column::date('sold_at', 'تاریخ فروش')->secondary(),
        ];
    }

    public function with(): array
    {
        return ['product', 'server'];
    }

    public function search(): array
    {
        return ['product.name'];
    }

    public function filters(): array
    {
        return [Filter::make('status', 'وضعیت', ['available' => 'آماده فروش', 'sold' => 'فروخته‌شده']), Filter::make('product_id', 'محصول', fn (): array => Product::query()->limit(300)->pluck('name', 'id')->all())];
    }

    public function title(Model $record): string
    {
        return 'کانفیگ #'.$record->getKey();
    }

    public function dependents(Model $record): array
    {
        return ['سرویس فروخته‌شده' => $record->getAttribute('status') === 'sold' && $record->getAttribute('service_id') !== null ? 1 : 0];
    }
}
