<?php

declare(strict_types=1);

namespace App\Panel;

use App\Models\Admin;
use App\Models\Bot;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * تعریف یک موجودیت پنل. فرم، فهرست، خاموش و روشن، سطل زباله، تاریخچه، عملیات گروهی، کپی،
 * خروجی و ورودی همگی از همین تعریف ساخته می‌شوند؛ هم در پنل وب و هم در پنل داخل ربات.
 */
abstract class Resource
{
    protected ?Admin $admin = null;

    abstract public static function key(): string;

    /** @return class-string<Model> */
    abstract public static function model(): string;

    abstract public static function label(): string;

    abstract public static function plural(): string;

    /** بخش مجوز، مثل catalog */
    abstract public static function permission(): string;

    /** @return list<Field> */
    abstract public function fields(?Model $record): array;

    /** @return list<Column> */
    abstract public function columns(): array;

    /**
     * همه فیلدهایی که ممکن است در ویرایش دیده شوند؛ برای مستندات API. بخش‌هایی که فیلدشان به نوع رکورد بستگی دارد بازنویسی می‌کنند.
     *
     * @return list<Field>
     */
    public function documentedFields(): array
    {
        return $this->fields(new (static::model()));
    }

    public static function icon(): string
    {
        return 'squares-four';
    }

    public static function color(): string
    {
        return 'slate';
    }

    /** توضیح کوتاه بالای فهرست و در حالت خالی. */
    public static function help(): string
    {
        return '';
    }

    /** @return list<array{label:string, url:string, icon:string}> لینک‌های کمکی بالای فهرست، مثل مستندات */
    public static function links(): array
    {
        return [];
    }

    /** آیا هر رکورد به یک ربات تعلق دارد؟ مدیر محدود فقط همین بخش‌ها را می‌بیند. */
    public static function scoped(): bool
    {
        return in_array(BelongsToBot::class, class_uses_recursive(static::model()), true);
    }

    /** ستونی که ربات صاحب رکورد را نشان می‌دهد. */
    public static function botKey(): string
    {
        return 'bot_id';
    }

    /** اگر true باشد، فیلتر عمومی ربات‌های مدیر روی این Resource اعمال نمی‌شود و خود Resource محدودیت را تعیین می‌کند. */
    public function bypassesBotScope(): bool
    {
        return false;
    }

    /** موارد حساس (مدیران، کلید API و مانند آن) فقط از پنل وب مدیریت می‌شوند. */
    public static function inBot(): bool
    {
        return true;
    }

    /** بخش‌هایی که با کلید API قابل خواندن و تغییرند؛ موارد حساس (مدیران، نقش‌ها و خود کلیدها) هیچ‌وقت. */
    public static function inApi(): bool
    {
        return static::inBot();
    }

    public static function creatable(): bool
    {
        return true;
    }

    /** عملیاتِ ردیف به‌صورت آیکن کوچک (با نوشته‌ی راهنما روی موس) جلوی هر ردیف نمایش داده شود. */
    public static function iconActions(): bool
    {
        return false;
    }

    /** آیا این رکورد برای مدیر فعلی قابل کپی است؛ بخش‌ها می‌توانند برای رکوردهای خاص آن را ببندند. */
    public function duplicableRecord(Model $record): bool
    {
        return true;
    }

    /** بخشی که مدیرهای محدود به ربات (نماینده) اصلاً نمی‌بینند، حتی اگر دسترسی هم‌نامش را داشته باشند. */
    public static function hiddenFromBotAdmins(): bool
    {
        return false;
    }

    /** امکان افزودن رکورد برای مدیر فعلی؛ بخش‌هایی که فقط برای برخی مدیران باز است آن را بازنویسی می‌کنند. */
    public function canCreate(): bool
    {
        return static::creatable();
    }

    public static function editable(): bool
    {
        return true;
    }

    public static function deletable(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return static::creatable();
    }

    public static function trashable(): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive(static::model()), true);
    }

    public static function toggleable(): bool
    {
        return method_exists(static::model(), 'scopeActive');
    }

    public static function auditable(): bool
    {
        return in_array(Auditable::class, class_uses_recursive(static::model()), true);
    }

    /** مرتب‌سازی با کشیدن و رها کردن. */
    public static function sortable(): bool
    {
        return false;
    }

    /**
     * ستون یکتا یا شمارنده‌هایی که در کپی نباید تکرار شوند.
     *
     * @return list<string>
     */
    public function notDuplicated(): array
    {
        return [];
    }

    /** @return list<string> ستون‌ها یا relation.column */
    public function search(): array
    {
        return ['name'];
    }

    /** @return list<string> */
    public function with(): array
    {
        return [];
    }

    /** @return list<Filter> */
    public function filters(): array
    {
        return [];
    }

    /** @return list<Action> */
    public function actions(): array
    {
        return [];
    }

    /** @param Builder<Model> $query */
    public function query(Builder $query): void {}

    /** @param Builder<Model> $query */
    public function order(Builder $query): void
    {
        static::sortable() ? $query->orderBy('sort')->orderBy('id') : $query->orderByDesc('id');
    }

    public function title(Model $record): string
    {
        return method_exists($record, 'auditLabel') ? $record->auditLabel() : '#'.$record->getKey();
    }

    /** آدرس صفحه اختصاصی رکورد، اگر دارد. */
    public function url(Model $record): ?string
    {
        return null;
    }

    /**
     * چیزهایی که با حذف این رکورد خراب می‌شوند.
     *
     * @return array<string,int>
     */
    public function dependents(Model $record): array
    {
        return [];
    }

    /**
     * مقصدهای مجاز برای انتقال وابسته‌ها پیش از حذف.
     *
     * @return array<int|string,string>
     */
    public function moveTargets(Model $record): array
    {
        return [];
    }

    public function move(Model $record, int $targetId): void {}

    /**
     * مقدارهای اضافه فرم که ستون مستقیم ندارند (مثل سرورهای محصول).
     *
     * @return array<string,mixed>
     */
    public function extraValues(?Model $record): array
    {
        return [];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function saving(array $data, ?Model $record): array
    {
        return $data;
    }

    /** @param array<string,mixed> $input */
    public function saved(Model $record, array $input, bool $created): void {}

    public function duplicated(Model $copy, Model $original): void {}

    /**
     * ساخت رکورد؛ برای موجودیت‌هایی که ساختشان سرویس اختصاصی دارد بازنویسی می‌شود.
     *
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $input
     */
    public function create(array $data, array $input): Model
    {
        return static::model()::query()->create($data);
    }

    public function toggle(Model $record, bool $active): void
    {
        $record->update(['is_active' => $active]);
    }

    public function trash(Model $record): void
    {
        $record->delete();
    }

    public function restore(Model $record): void
    {
        method_exists($record, 'restore') && $record->restore();
    }

    public function destroy(Model $record): void
    {
        $record->forceDelete();
    }

    public function as(?Admin $admin): static
    {
        $this->admin = $admin;

        return $this;
    }

    public function admin(): ?Admin
    {
        return $this->admin;
    }

    /** انتخاب ربات؛ مدیر محدود فقط ربات‌های خودش را می‌بیند و «همه ربات‌ها» ندارد. */
    protected function botField(string $label = 'مخصوص ربات'): Field
    {
        $limited = ($this->admin->bot_ids ?? []) !== [];
        $field = Field::select('bot_id', $label, fn (): array => $this->bots())->required($limited);

        return $limited ? $field->default(array_key_first($this->bots())) : $field->placeholder('همه ربات‌ها')->help('خالی یعنی در همه ربات‌ها دیده شود.');
    }

    /** @return array<int,string> */
    protected function bots(): array
    {
        $ids = $this->admin?->bot_ids;

        return Bot::query()->when(! empty($ids), fn (Builder $q) => $q->whereIn('id', (array) $ids))->orderBy('sort')->orderBy('id')->limit(500)->pluck('name', 'id')->all();
    }

    protected function botFilter(): Filter
    {
        return Filter::make('bot_id', 'ربات', fn (): array => $this->bots());
    }

    protected function botColumn(): Column
    {
        return Column::text('bot.name', 'ربات')->value(fn (Model $m): string => (string) ($m->getRelationValue('bot')->name ?? 'همه'))->secondary();
    }
}
