<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Tutorial;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Telegram\Handlers\AccountHandler;
use Illuminate\Database\Eloquent\Model;

final class TutorialResource extends Resource
{
    public static function key(): string
    {
        return 'tutorials';
    }

    public static function model(): string
    {
        return Tutorial::class;
    }

    public static function label(): string
    {
        return 'آموزش';
    }

    public static function plural(): string
    {
        return 'آموزش‌ها';
    }

    public static function permission(): string
    {
        return 'content';
    }

    public static function icon(): string
    {
        return 'graduation-cap';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'آموزش اتصال برای هر سیستم‌عامل، با عکس یا ویدیو و لینک دانلود برنامه.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('title', 'عنوان')->required()->rules('max:120'), Field::select('os', 'سیستم‌عامل', array_map(fn (array $o): string => $o[0].' '.$o[1], AccountHandler::OS))->required(), Field::html('body', 'متن آموزش')->required()->full(), Field::select('media_type', 'رسانه', ['' => 'بدون رسانه', 'photo' => 'عکس', 'video' => 'ویدیو'])->default(''), Field::image('media', 'فایل')->showIf('media_type', 'photo', 'video'),
            Field::repeater('links', 'لینک‌های دانلود', [Field::text('title', 'عنوان')->required(), Field::text('url', 'آدرس')->ltr()->required()->rules('url')])->full(), $this->botField(), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (($data['media_type'] ?? null) === '') {
            $data['media_type'] = null;
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::text('title', 'عنوان'), Column::badge('os', 'سیستم‌عامل', array_map(fn (array $o): array => [$o[0].' '.$o[1], 'sky'], AccountHandler::OS)), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['title', 'body'];
    }

    public function filters(): array
    {
        return [Filter::make('os', 'سیستم‌عامل', array_map(fn (array $o): string => $o[1], AccountHandler::OS)), $this->botFilter()];
    }
}
