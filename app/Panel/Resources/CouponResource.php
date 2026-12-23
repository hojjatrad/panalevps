<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\Coupon;
use App\Models\Product;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CouponResource extends Resource
{
    public static function key(): string
    {
        return 'coupons';
    }

    public static function model(): string
    {
        return Coupon::class;
    }

    public static function label(): string
    {
        return 'کد تخفیف';
    }

    public static function plural(): string
    {
        return 'کدهای تخفیف';
    }

    public static function permission(): string
    {
        return 'discounts';
    }

    public static function icon(): string
    {
        return 'ticket';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'کد درصدی یا مبلغی با سقف، تاریخ و شرط.';
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('code', 'کد')->required()->ltr()->rules('max:40', 'regex:/^[A-Za-z0-9_\\-]+$/', fn (?Model $r) => Rule::unique('coupons', 'code')->ignore($r?->getKey()))->placeholder('NOWRUZ')->with('generate', true),
            Field::select('type', 'نوع', ['percent' => 'درصدی', 'amount' => 'مبلغ ثابت'])->required()->default('percent'), Field::number('value', 'مقدار')->required()->rules('min:1')->help('درصد یا مبلغ به تومان'), Field::money('max_discount', 'سقف تخفیف')->showIf('type', 'percent')->suffix('تومان'), Field::money('min_order', 'حداقل خرید')->default(0)->suffix('تومان'),
            Field::number('usage_limit', 'سقف کل استفاده')->tab('محدودیت‌ها')->help('خالی یعنی نامحدود'), Field::number('per_user_limit', 'سقف استفاده هر کاربر')->default(1)->tab('محدودیت‌ها'), Field::multi('product_ids', 'فقط برای این محصولات', fn (): array => Product::query()->limit(500)->pluck('name', 'id')->all())->tab('محدودیت‌ها')->full(),
            Field::toggle('first_purchase_only', 'فقط خرید اول')->tab('محدودیت‌ها'), Field::select('audience', 'مخاطب', ['all' => 'همه', 'user' => 'کاربران عادی', 'reseller' => 'نمایندگان'])->default('all')->tab('محدودیت‌ها'), Field::user('user_id', 'فقط برای یک کاربر')->tab('محدودیت‌ها'), $this->botField()->tab('محدودیت‌ها'), ...Field::schedule(),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        $value = (int) ($data['value'] ?? $record?->getAttribute('value'));
        // عدد بزرگ در حالت درصد معمولاً یعنی مدیر مبلغ را در نظر داشته؛ نباید بی‌صدا به تخفیف ۱۰۰٪ تبدیل شود
        if (($data['type'] ?? $record?->getAttribute('type')) === 'percent' && ($value < 1 || $value > 100)) {
            throw ValidationException::withMessages(['value' => 'درصد تخفیف باید بین ۱ تا ۱۰۰ باشد. برای تخفیف تومانی، نوع را «مبلغ» بگذارید.']);
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::code('code', 'کد'), Column::text('value', 'تخفیف')->value(fn (Coupon $c): string => $c->type === 'percent' ? Fa::digits($c->value).'٪' : Fa::money($c->value)), Column::text('used', 'استفاده')->value(fn (Coupon $c): string => Fa::digits($c->used_count).' از '.($c->usage_limit === null ? '∞' : Fa::digits($c->usage_limit))), Column::date('active_until', 'پایان')->sortable(), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['code'];
    }

    public function filters(): array
    {
        return [Filter::make('type', 'نوع', ['percent' => 'درصدی', 'amount' => 'مبلغ ثابت']), $this->botFilter()];
    }

    public function notDuplicated(): array
    {
        return ['used_count'];
    }

    public function duplicated(Model $copy, Model $original): void {}

    public static function duplicable(): bool
    {
        return false;
    }
}
