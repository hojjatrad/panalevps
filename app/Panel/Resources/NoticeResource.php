<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Notice;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class NoticeResource extends Resource
{
    public static function key(): string
    {
        return 'notices';
    }

    public static function model(): string
    {
        return Notice::class;
    }

    public static function label(): string
    {
        return 'اطلاعیه';
    }

    public static function plural(): string
    {
        return 'اطلاعیه‌های نرم‌افزار';
    }

    public static function permission(): string
    {
        return 'content';
    }

    public static function icon(): string
    {
        return 'bell-ringing';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'پیام‌هایی که در نرم‌افزار اختصاصی و مینی‌اپ به کاربر نشان داده می‌شود.';
    }

    public function fields(?Model $record): array
    {
        return [Field::text('title', 'عنوان')->required()->rules('max:120'), Field::select('level', 'اهمیت', ['info' => 'اطلاع', 'success' => 'خبر خوب', 'warning' => 'هشدار', 'danger' => 'مهم'])->required()->default('info'), Field::textarea('body', 'متن')->required()->full(), $this->botField(), ...Field::schedule()];
    }

    public function columns(): array
    {
        return [Column::text('title', 'عنوان'), Column::badge('level', 'اهمیت', ['info' => ['اطلاع', 'sky'], 'success' => ['خبر خوب', 'emerald'], 'warning' => ['هشدار', 'amber'], 'danger' => ['مهم', 'rose']]), Column::date('active_until', 'پایان')->sortable(), $this->botColumn()];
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
        return ['title', 'body'];
    }
}
