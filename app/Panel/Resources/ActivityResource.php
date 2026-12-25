<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\ActivityLog;
use App\Panel\Column;
use App\Panel\Filter;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class ActivityResource extends Resource
{
    public static function key(): string
    {
        return 'activity';
    }

    public static function model(): string
    {
        return ActivityLog::class;
    }

    public static function label(): string
    {
        return 'فعالیت';
    }

    public static function plural(): string
    {
        return 'گزارش فعالیت مدیران';
    }

    public static function permission(): string
    {
        return 'admins';
    }

    public static function icon(): string
    {
        return 'clock-counter-clockwise';
    }

    public static function color(): string
    {
        return 'slate';
    }

    public static function help(): string
    {
        return 'هر تغییری که مدیر یا نماینده داده، با زمان و آی‌پی ثبت می‌شود.';
    }

    public static function inBot(): bool
    {
        return false;
    }

    public static function creatable(): bool
    {
        return false;
    }

    public static function editable(): bool
    {
        return false;
    }

    public static function deletable(): bool
    {
        return false;
    }

    public static function scoped(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [];
    }

    public function columns(): array
    {
        $actions = ['created' => ['ساخت', 'emerald'], 'updated' => ['ویرایش', 'sky'], 'trashed' => ['حذف', 'rose'], 'deleted' => ['حذف دائمی', 'rose'], 'restored' => ['بازگردانی', 'amber'], 'login' => ['ورود', 'violet'], 'reordered' => ['مرتب‌سازی', 'slate']];

        return [Column::text('actor_name', 'چه کسی'), Column::badge('action', 'چه کاری', $actions), Column::text('subject_label', 'روی چه')->value(fn (ActivityLog $l): string => trim((string) $l->subject_label) ?: (string) $l->subject_type), Column::text('subject_type', 'بخش')->secondary(), Column::code('ip', 'آی‌پی')->secondary(), Column::date('created_at', 'زمان')->sortable()];
    }

    public function search(): array
    {
        return ['actor_name', 'subject_label', 'ip'];
    }

    public function filters(): array
    {
        return [Filter::make('action', 'کار', ['created' => 'ساخت', 'updated' => 'ویرایش', 'trashed' => 'حذف', 'restored' => 'بازگردانی', 'login' => 'ورود'])];
    }
}
