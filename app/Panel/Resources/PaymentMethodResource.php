<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Payments\GatewayRegistry;
use Illuminate\Database\Eloquent\Model;

final class PaymentMethodResource extends Resource
{
    public static function key(): string
    {
        return 'payment-methods';
    }

    public static function model(): string
    {
        return PaymentMethod::class;
    }

    public static function label(): string
    {
        return 'روش پرداخت';
    }

    public static function plural(): string
    {
        return 'درگاه‌های پرداخت';
    }

    public static function permission(): string
    {
        return 'payments';
    }

    public static function icon(): string
    {
        return 'bank';
    }

    public static function color(): string
    {
        return 'emerald';
    }

    public static function help(): string
    {
        return 'هر درگاه را می‌توانید برای یک ربات، گروهی از کاربران یا بازه مبلغ مشخص روشن کنید.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        $gateways = app(GatewayRegistry::class);
        $chosen = $record?->getAttribute('gateway');
        $config = [];
        foreach ($gateways->all() as $key => $class) {
            if ($chosen !== null && $chosen !== $key) {
                continue;
            }
            foreach ($class::fields() as $field) {
                // نام فیلدهای درگاه با پیشوند config در ستون رمزنگاری‌شده ذخیره می‌شود
                $copy = $field->prefixed('config.');
                $config[] = $chosen === null ? $copy->showIf('gateway', $key) : $copy;
            }
        }

        return [
            ...($record === null ? [Field::select('gateway', 'درگاه', fn (): array => $gateways->options())->required()->with('groups', array_map(fn (string $c): string => $c::group(), $gateways->all()))->with('warnings', array_filter(array_map(fn (string $c): ?string => $c::warning(), $gateways->all())))] : []),
            Field::text('title', 'عنوان در ربات')->required()->rules('max:80')->placeholder('پرداخت آنلاین'), Field::emoji('emoji')->default('💳'), ...$config,
            Field::textarea('instructions', 'توضیح برای کاربر')->full()->rules('max:1000'), Field::money('min_amount', 'حداقل مبلغ')->default(0)->tab('شرایط')->suffix('تومان'), Field::money('max_amount', 'حداکثر مبلغ')->tab('شرایط')->suffix('تومان'),
            Field::decimal('fee_percent', 'کارمزد درصدی')->default(0)->rules('max:50')->tab('شرایط')->suffix('درصد'), Field::money('fee_fixed', 'کارمزد ثابت')->default(0)->tab('شرایط')->suffix('تومان'),
            Field::select('audience', 'چه کسانی ببینند', ['all' => 'همه', 'user' => 'کاربران عادی', 'reseller' => 'نمایندگان'])->default('all')->tab('شرایط'), Field::multi('product_ids', 'فقط برای این محصولات', fn (): array => Product::query()->limit(500)->pluck('name', 'id')->all())->tab('شرایط')->full(), $this->botField()->tab('شرایط'), ...Field::schedule(),
        ];
    }

    public function columns(): array
    {
        return [
            Column::text('title', 'عنوان')->value(fn (PaymentMethod $m): string => $m->caption()), Column::text('gateway', 'درگاه')->value(fn (PaymentMethod $m): string => app(GatewayRegistry::class)->options()[$m->gateway] ?? $m->gateway.' (غیرفعال)'),
            Column::text('range', 'بازه مبلغ')->value(fn (PaymentMethod $m): string => Fa::number($m->min_amount).' تا '.($m->max_amount === null ? '∞' : Fa::number($m->max_amount)))->secondary(), Column::text('fee', 'کارمزد')->value(fn (PaymentMethod $m): string => Fa::digits($m->fee_percent).'٪')->secondary(),
            Column::money('month', 'دریافتی ۳۰ روز')->value(fn (PaymentMethod $m): int => (int) Payment::query()->where('payment_method_id', $m->id)->where('status', PaymentStatus::Paid)->where('paid_at', '>=', now()->subDays(30))->sum('amount')), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['title', 'gateway'];
    }

    public function filters(): array
    {
        return [Filter::make('gateway', 'درگاه', fn (): array => app(GatewayRegistry::class)->options()), $this->botFilter()];
    }

    public function dependents(Model $record): array
    {
        return ['پرداخت در حال بررسی' => Payment::query()->where('payment_method_id', $record->getKey())->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review])->count()];
    }
}
