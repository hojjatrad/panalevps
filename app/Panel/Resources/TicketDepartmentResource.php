<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class TicketDepartmentResource extends Resource
{
    public static function hiddenFromBotAdmins(): bool
    {
        return true;
    }

    public static function key(): string
    {
        return 'departments';
    }

    public static function model(): string
    {
        return TicketDepartment::class;
    }

    public static function label(): string
    {
        return 'دپارتمان';
    }

    public static function plural(): string
    {
        return 'دپارتمان‌های پشتیبانی';
    }

    public static function permission(): string
    {
        return 'tickets';
    }

    public static function icon(): string
    {
        return 'buildings';
    }

    public static function color(): string
    {
        return 'rose';
    }

    public static function help(): string
    {
        return 'اگر بیش از یک دپارتمان فعال باشد، کاربر هنگام ساخت تیکت انتخاب می‌کند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('name', 'نام')->required()->rules('max:60'), Field::emoji('emoji')->default('🗂'), $this->botField(), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام')->value(fn (TicketDepartment $d): string => trim($d->emoji.' '.$d->name)), Column::number('open', 'تیکت باز')->value(fn (TicketDepartment $d): int => Ticket::query()->where('department_id', $d->id)->where('status', '!=', 'closed')->count()), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }

    public function search(): array
    {
        return ['name'];
    }

    public function dependents(Model $record): array
    {
        return ['تیکت باز' => Ticket::query()->where('department_id', $record->getKey())->where('status', '!=', 'closed')->count()];
    }

    public function moveTargets(Model $record): array
    {
        return TicketDepartment::query()->whereKeyNot($record->getKey())->pluck('name', 'id')->all();
    }

    public function move(Model $record, int $targetId): void
    {
        Ticket::query()->where('department_id', $record->getKey())->update(['department_id' => $targetId]);
    }
}
