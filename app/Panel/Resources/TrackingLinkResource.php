<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\TrackingLink;
use App\Models\User;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class TrackingLinkResource extends Resource
{
    public static function key(): string
    {
        return 'tracking-links';
    }

    public static function model(): string
    {
        return TrackingLink::class;
    }

    public static function label(): string
    {
        return 'لینک تبلیغ';
    }

    public static function plural(): string
    {
        return 'لینک‌های تبلیغ';
    }

    public static function permission(): string
    {
        return 'marketing';
    }

    public static function icon(): string
    {
        return 'link';
    }

    public static function color(): string
    {
        return 'pink';
    }

    public static function help(): string
    {
        return 'برای هر تبلیغ یک لینک بسازید تا ببینید چند نفر آورده و چقدر فروش داشته است.';
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('name', 'نام تبلیغ')->required()->rules('max:80')->placeholder('کانال تک‌نیوز'), Field::money('cost', 'هزینه تبلیغ')->default(0)->suffix('تومان'), $this->botField('ربات')->required(), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام'), Column::code('link', 'لینک')->value(fn (TrackingLink $l): string => $l->bot?->link('ad_'.$l->code) ?? ''), Column::number('joins', 'عضو')->sortable(), Column::money('sales', 'فروش')->value(fn (TrackingLink $l): int => (int) Order::query()->whereIn('user_id', User::query()->where('tracking_link_id', $l->id)->select('id'))->where('status', OrderStatus::Completed)->sum('total')),
            Column::money('cost', 'هزینه')->sortable()->secondary(), Column::money('per', 'هزینه هر عضو')->value(fn (TrackingLink $l): ?int => $l->joins > 0 ? intdiv($l->cost, $l->joins) : null)->secondary(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }
}
