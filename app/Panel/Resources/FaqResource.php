<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Faq;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class FaqResource extends Resource
{
    public static function key(): string
    {
        return 'faqs';
    }

    public static function model(): string
    {
        return Faq::class;
    }

    public static function label(): string
    {
        return 'سؤال متداول';
    }

    public static function plural(): string
    {
        return 'سؤالات متداول';
    }

    public static function permission(): string
    {
        return 'content';
    }

    public static function icon(): string
    {
        return 'question';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'پاسخ‌های آماده که کاربر پیش از تیکت زدن می‌بیند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('question', 'سؤال')->required()->rules('max:200')->full(), Field::html('answer', 'پاسخ')->required()->full(), $this->botField(), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function columns(): array
    {
        return [Column::text('question', 'سؤال'), $this->botColumn()];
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
        return ['question', 'answer'];
    }
}
