<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\GiftCard;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Services\Marketing\GiftCardService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

final class GiftCardResource extends Resource
{
    public static function key(): string
    {
        return 'gift-cards';
    }

    public static function model(): string
    {
        return GiftCard::class;
    }

    public static function label(): string
    {
        return 'کارت هدیه';
    }

    public static function plural(): string
    {
        return 'کارت‌های هدیه';
    }

    public static function permission(): string
    {
        return 'discounts';
    }

    public static function icon(): string
    {
        return 'gift';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'هر کد، کیف پول کاربر را شارژ می‌کند. می‌توانید یک‌جا چند کد بسازید.';
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::money('amount', 'مبلغ')->required()->rules('min:1000')->suffix('تومان'), Field::number('max_uses', 'چند نفر بتوانند استفاده کنند')->required()->default(1)->rules('min:1'),
            ...($record === null ? [Field::number('count', 'تعداد کد')->default(1)->rules('min:1', 'max:500')->virtual()->help('بیشتر از یک، کدهای تصادفی می‌سازد.'), Field::text('code', 'کد دلخواه')->ltr()->rules('max:40', 'regex:/^[A-Za-z0-9]+$/', Rule::unique('gift_cards', 'code'))->virtual()->showIf('count', 1)] : []),
            Field::text('note', 'یادداشت'), $this->botField(), ...Field::schedule(),
        ];
    }

    public function create(array $data, array $input): Model
    {
        $count = max(1, (int) ($input['count'] ?? 1));
        $service = app(GiftCardService::class);
        $make = fn (?string $code = null): GiftCard => GiftCard::query()->create([...$data, 'code' => $code ?? $service->code()]);
        $card = $make($count === 1 && ! empty($input['code']) ? mb_strtoupper((string) $input['code']) : null);
        for ($i = 1; $i < $count; $i++) {
            $make();
        }

        return $card;
    }

    public function columns(): array
    {
        return [Column::code('code', 'کد'), Column::money('amount', 'مبلغ')->sortable(), Column::text('used', 'استفاده')->value(fn (GiftCard $g): string => Fa::digits($g->used_count).' از '.Fa::digits($g->max_uses)), Column::text('note', 'یادداشت')->secondary(), Column::date('created_at', 'ساخت')->sortable()->secondary(), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['code', 'note'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }
}
