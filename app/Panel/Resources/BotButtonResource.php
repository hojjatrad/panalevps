<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\BotButton;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Telegram\BotRouter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class BotButtonResource extends Resource
{
    public static function key(): string
    {
        return 'buttons';
    }

    public static function model(): string
    {
        return BotButton::class;
    }

    public static function label(): string
    {
        return 'دکمه منو';
    }

    public static function plural(): string
    {
        return 'منو و دکمه‌ها';
    }

    public static function permission(): string
    {
        return 'content';
    }

    public static function icon(): string
    {
        return 'list-dashes';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'دکمه‌های اصلی ربات قابل تغییر نام، جابه‌جایی و خاموش شدن هستند ولی حذف نمی‌شوند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        $sections = array_map(fn (array $a): string => trim($a['emoji'].' '.$a['label']), app(BotRouter::class)->actions());

        return [
            Field::text('text', 'متن دکمه')->required()->rules('max:80'), Field::emoji('emoji'), Field::select('style', 'رنگ', ['' => 'معمولی', ...BotButton::STYLES])->default(''), Field::select('keyboard', 'محل نمایش', ['inline' => 'زیر پیام (شیشه‌ای)', 'reply' => 'پایین صفحه (کیبورد)'])->required()->default('inline'),
            Field::select('action', 'با زدن دکمه', BotButton::ACTIONS)->required()->default('system'), Field::select('payload.section', 'کدام بخش', $sections)->showIf('action', 'system')->required(), Field::html('payload.text', 'متن')->showIf('action', 'text', 'photo', 'video', 'file', 'submenu')->full()->help('{name}، {balance}، {id} و {brand} جایگزین می‌شوند.'),
            Field::image('payload.media', 'فایل')->showIf('action', 'photo', 'video', 'file'), Field::text('payload.url', 'آدرس')->ltr()->showIf('action', 'url', 'webapp', 'text', 'photo', 'video', 'file')->rules('url')->full(), Field::text('payload.url_text', 'متن دکمه لینک')->showIf('action', 'text', 'photo', 'video', 'file'),
            Field::relation('parent_id', 'داخل زیرمنوی', BotButton::class, 'text', fn ($q) => $q->where('action', 'submenu')->when($record !== null, fn ($q) => $q->whereKeyNot($record?->getKey())))->placeholder('منوی اصلی'), Field::number('row', 'سطر')->default(0), Field::number('sort', 'ترتیب در سطر')->default(0),
            Field::multi('conditions.roles', 'فقط برای', ['user' => 'کاربر عادی', 'reseller' => 'نماینده', 'admin' => 'مدیر'])->tab('شرط نمایش')->help('خالی یعنی همه'), Field::select('conditions.service', 'سرویس فعال', ['' => 'مهم نیست', 'has' => 'داشته باشد', 'none' => 'نداشته باشد'])->default('')->tab('شرط نمایش'),
            Field::text('conditions.from', 'از ساعت')->ltr()->rules('date_format:H:i')->placeholder('09:00')->tab('شرط نمایش'), Field::text('conditions.to', 'تا ساعت')->ltr()->rules('date_format:H:i')->placeholder('23:00')->tab('شرط نمایش'), $this->botField()->tab('شرط نمایش'), ...Field::schedule(),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (($data['style'] ?? null) === '') {
            $data['style'] = null;
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::text('text', 'متن')->value(fn (BotButton $b): string => $b->caption()), Column::badge('action', 'کار', array_map(fn (string $l): array => [$l, 'sky'], BotButton::ACTIONS)), Column::text('parent', 'داخل')->value(fn (BotButton $b): string => $b->parent->text ?? 'منوی اصلی')->secondary(), Column::badge('keyboard', 'محل', ['inline' => ['زیر پیام', 'slate'], 'reply' => ['پایین صفحه', 'slate']])->secondary(), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot', 'parent'];
    }

    public function search(): array
    {
        return ['text'];
    }

    public function order(Builder $query): void
    {
        $query->orderByRaw('parent_id is not null')->orderBy('parent_id')->orderBy('row')->orderBy('sort')->orderBy('id');
    }

    public function filters(): array
    {
        return [Filter::make('keyboard', 'محل', ['inline' => 'زیر پیام', 'reply' => 'پایین صفحه']), $this->botFilter()];
    }

    public function dependents(Model $record): array
    {
        return ['دکمه داخل آن' => BotButton::query()->where('parent_id', $record->getKey())->count()];
    }

    public function trash(Model $record): void
    {
        if ($record->getAttribute('is_system')) {
            throw new ShopException('دکمه پیش‌فرض ربات حذف نمی‌شود؛ می‌توانید آن را خاموش کنید.');
        }
        $record->delete();
    }

    public function duplicated(Model $copy, Model $original): void
    {
        $copy->update(['is_system' => false, 'key' => null]);
    }
}
