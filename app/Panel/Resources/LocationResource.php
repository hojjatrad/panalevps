<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Location;
use App\Models\Server;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class LocationResource extends Resource
{
    public static function key(): string
    {
        return 'locations';
    }

    public static function model(): string
    {
        return Location::class;
    }

    public static function label(): string
    {
        return 'لوکیشن';
    }

    public static function plural(): string
    {
        return 'لوکیشن‌ها';
    }

    public static function permission(): string
    {
        return 'servers';
    }

    public static function icon(): string
    {
        return 'map-pin';
    }

    public static function color(): string
    {
        return 'teal';
    }

    public static function help(): string
    {
        return 'کشوری که کاربر هنگام خرید انتخاب می‌کند. پرچم از روی کد کشور ساخته می‌شود.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('name', 'نام')->required()->rules('max:60')->placeholder('آلمان'), Field::text('country', 'کد کشور')->ltr()->rules('size:2')->placeholder('DE'), ...Field::schedule()];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (isset($data['country'])) {
            $data['country'] = strtoupper((string) $data['country']);
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام')->value(fn (Location $l): string => $l->label()), Column::number('servers', 'سرورها')->value(fn (Location $l): int => $l->servers()->count())];
    }

    public function dependents(Model $record): array
    {
        return ['سرور' => Server::query()->where('location_id', $record->getKey())->count()];
    }

    public function moveTargets(Model $record): array
    {
        return Location::query()->whereKeyNot($record->getKey())->pluck('name', 'id')->all();
    }

    public function move(Model $record, int $targetId): void
    {
        Server::query()->where('location_id', $record->getKey())->get()->each->update(['location_id' => $targetId]);
    }
}
