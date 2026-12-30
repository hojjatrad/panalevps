<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\CannedReply;
use App\Models\TicketDepartment;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class CannedReplyResource extends Resource
{
    public static function hiddenFromBotAdmins(): bool
    {
        return true;
    }

    public static function key(): string
    {
        return 'canned-replies';
    }

    public static function model(): string
    {
        return CannedReply::class;
    }

    public static function label(): string
    {
        return 'پاسخ آماده';
    }

    public static function plural(): string
    {
        return 'پاسخ‌های آماده';
    }

    public static function permission(): string
    {
        return 'tickets';
    }

    public static function icon(): string
    {
        return 'chat-text';
    }

    public static function color(): string
    {
        return 'rose';
    }

    public static function help(): string
    {
        return 'متن‌های پرتکرار پشتیبانی؛ در پنل و داخل ربات با یک کلیک قابل استفاده‌اند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('title', 'عنوان')->required()->rules('max:80'), Field::relation('department_id', 'دپارتمان', TicketDepartment::class)->placeholder('همه'), Field::textarea('body', 'متن')->required()->full()->rules('max:3000')->help('{name} با نام کاربر جایگزین می‌شود.'), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function columns(): array
    {
        return [Column::text('title', 'عنوان'), Column::text('body', 'متن')->value(fn (CannedReply $c): string => Str::limit($c->body, 90))];
    }

    public function search(): array
    {
        return ['title', 'body'];
    }

    public static function scoped(): bool
    {
        return false;
    }
}
