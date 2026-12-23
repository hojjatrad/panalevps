<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\Admin;
use App\Models\Broadcast;
use App\Models\Product;
use App\Models\Server;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Marketing\BroadcastService;
use Illuminate\Database\Eloquent\Model;

final class BroadcastResource extends Resource
{
    public static function key(): string
    {
        return 'broadcasts';
    }

    public static function model(): string
    {
        return Broadcast::class;
    }

    public static function label(): string
    {
        return 'پیام همگانی';
    }

    public static function plural(): string
    {
        return 'پیام‌های همگانی';
    }

    public static function permission(): string
    {
        return 'marketing';
    }

    public static function icon(): string
    {
        return 'megaphone';
    }

    public static function color(): string
    {
        return 'pink';
    }

    public static function help(): string
    {
        return 'پیام هدفمند به گروهی از کاربران. ارسال تدریجی است تا تلگرام ربات را محدود نکند.';
    }

    public static function scoped(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('title', 'عنوان داخلی')->required()->rules('max:100'), Field::html('body', 'متن پیام')->required()->full()->help('{name} نام کاربر و {balance} موجودی اوست.'), Field::select('media_type', 'رسانه', ['' => 'بدون رسانه', 'photo' => 'عکس', 'video' => 'ویدیو', 'document' => 'فایل'])->default(''), Field::image('media', 'فایل')->showIf('media_type', 'photo', 'video', 'document'),
            Field::repeater('buttons', 'دکمه‌ها', [Field::text('text', 'متن')->required()->rules('max:60'), Field::text('target', 'لینک یا بخش ربات')->ltr()->required()->help('آدرس https یا یکی از shop، wallet، services، test، support و p_شماره‌محصول')])->full(),
            $this->botField('ارسال از ربات'), Field::select('filters.segment', 'گیرندگان', ['' => 'همه کاربران', ...UserResource::segments()])->default('')->tab('گیرندگان'), Field::relation('filters.product_id', 'خریداران این محصول', Product::class)->tab('گیرندگان'), Field::relation('filters.server_id', 'کاربران این سرور', Server::class)->tab('گیرندگان'), Field::text('filters.tag', 'برچسب کاربر')->tab('گیرندگان'),
            Field::number('per_second', 'سرعت ارسال')->default(20)->rules('min:1', 'max:28')->suffix('پیام در ثانیه')->tab('ارسال'), Field::toggle('pin', 'پیام در چت کاربر سنجاق شود')->tab('ارسال'), Field::date('scheduled_at', 'زمان ارسال')->tab('ارسال')->help('خالی یعنی با زدن دکمه ارسال'),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (array_key_exists('scheduled_at', $data) && in_array($record?->getAttribute('status') ?? 'draft', ['draft', 'scheduled'], true)) {
            $data['status'] = $data['scheduled_at'] !== null ? 'scheduled' : 'draft';
        }
        if (($data['media_type'] ?? null) === '') {
            $data['media_type'] = null;
        }

        return $data;
    }

    public function columns(): array
    {
        return [
            Column::text('title', 'عنوان'), Column::badge('status', 'وضعیت', ['draft' => ['پیش‌نویس', 'slate'], 'scheduled' => ['زمان‌بندی‌شده', 'sky'], 'running' => ['در حال ارسال', 'amber'], 'paused' => ['متوقف', 'orange'], 'done' => ['پایان‌یافته', 'emerald'], 'cancelled' => ['لغوشده', 'rose']]),
            Column::progress('progress', 'پیشرفت')->value(fn (Broadcast $b): ?float => $b->total > 0 ? ($b->sent + $b->failed + $b->blocked) * 100 / $b->total : null), Column::text('result', 'نتیجه')->value(fn (Broadcast $b): string => Fa::digits($b->sent).' موفق • '.Fa::digits($b->blocked).' بلاک • '.Fa::digits($b->failed).' ناموفق')->secondary(), Column::date('scheduled_at', 'زمان')->sortable(), $this->botColumn(),
        ];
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
        return [Filter::make('status', 'وضعیت', Broadcast::STATUSES), $this->botFilter()];
    }

    public function notDuplicated(): array
    {
        return ['status', 'cursor', 'total', 'sent', 'failed', 'blocked', 'scheduled_at', 'started_at', 'finished_at'];
    }

    public function actions(): array
    {
        $service = fn (): BroadcastService => app(BroadcastService::class);

        return [
            Action::make('test', 'ارسال آزمایشی به خودم', 'paper-plane', fn (Broadcast $b, array $in, Admin $by): string => $service()->test($b, $by)),
            Action::make('count', 'شمارش گیرندگان', 'users', fn (Broadcast $b): string => 'این پیام برای '.Fa::number($service()->audience($b)->count()).' نفر می‌رود.'),
            Action::make('send', 'شروع ارسال', 'megaphone', fn (Broadcast $b): string => $service()->start($b))->style('success')->confirm('پیام برای همه گیرندگان انتخاب‌شده فرستاده می‌شود.')->visible(fn (Broadcast $b): bool => in_array($b->status, ['draft', 'scheduled', 'paused'], true)),
            Action::make('pause', 'توقف موقت', 'pause-circle', fn (Broadcast $b): string => $service()->pause($b))->visible(fn (Broadcast $b): bool => $b->status === 'running'),
            Action::make('cancel', 'لغو ارسال', 'x-circle', fn (Broadcast $b): string => $service()->cancel($b))->style('danger')->visible(fn (Broadcast $b): bool => in_array($b->status, ['scheduled', 'running', 'paused'], true)),
        ];
    }
}
