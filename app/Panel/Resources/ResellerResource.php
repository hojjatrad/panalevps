<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Security\Permissions;
use App\Core\Support\Fa;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Product;
use App\Models\ProductClass;
use App\Models\Reseller;
use App\Models\ResellerInvoice;
use App\Models\ResellerTier;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Resellers\ResellerService;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class ResellerResource extends Resource
{
    public static function key(): string
    {
        return 'resellers';
    }

    public static function model(): string
    {
        return Reseller::class;
    }

    public static function label(): string
    {
        return 'نماینده';
    }

    public static function plural(): string
    {
        return 'نمایندگان';
    }

    public static function permission(): string
    {
        return 'resellers';
    }

    public static function icon(): string
    {
        return 'handshake';
    }

    public static function color(): string
    {
        return 'amber';
    }

    public static function help(): string
    {
        return 'نماینده با قیمت عمده می‌خرد و اگر اجازه داشته باشد، ربات اختصاصی خودش را با توکن خودش می‌سازد.';
    }

    public static function scoped(): bool
    {
        return false;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            ...($record === null ? [Field::user('user_id', 'کاربر')->required()] : []), ...$this->rateFields(),
            Field::number('markup_percent', 'درصد سود پیش‌فرض نماینده')->tab('قیمت پایه')->suffix('٪')->rules('min:0|max:1000')->help('قیمت فروش پیش‌فرض = هزینه‌ی پایه + این درصد، برای همه‌ی محصول‌های مجاز. خالی یعنی نماینده باید خودش قیمت بزند. نماینده می‌تواند برای هر محصول درصد یا قیمت خودش را بگذارد.'),
            Field::toggle('mirror_catalog', 'نمایش کل کاتالوگ ادمین')->tab('محصولات')->help('روشن: همه‌ی محصول‌های ادمین (به‌جز دلخواه) برای نماینده مجاز می‌شوند و محصول‌های تازه‌ی ادمین خودکار اضافه می‌شوند.'),
            Field::toggle('own_products_enabled', 'اجازه‌ی ساخت محصول اختصاصی')->tab('محصولات')->default(true)->help('خاموش: نماینده نمی‌تواند محصول بسازد یا ویرایش کند، و محصول‌های اختصاصی‌اش از ربات حذف می‌شوند.'),
            Field::multi('granted_product_ids', 'محصول‌های مجاز برای فروش', fn (): array => Product::query()->whereNull('owner_reseller_id')->orderBy('name')->limit(500)->pluck('name', 'id')->all())->tab('محصولات')->help('فقط این محصول‌های ادمین را نماینده می‌تواند در ربات خودش با قیمت خودش بفروشد.'), Field::text('title', 'نام نمایندگی')->rules('max:80'), Field::relation('tier_id', 'سطح', ResellerTier::class), Field::toggle('auto_tier', 'ارتقای خودکار سطح')->default(true),
            Field::select('billing', 'روش حساب', ['prepaid' => 'پیش‌پرداخت (از موجودی)', 'postpaid' => 'پس‌پرداخت (با سقف بدهی)'])->required()->default('prepaid'), Field::money('credit_limit', 'سقف بدهی')->virtual()->showIf('billing', 'postpaid')->suffix('تومان'),
            Field::relation('parent_id', 'نماینده بالادست', Reseller::class, 'title', fn ($q) => $record !== null ? $q->whereKeyNot($record->getKey()) : $q)->placeholder('ندارد'), Field::toggle('can_have_bot', 'اجازه ساخت ربات اختصاصی')->default(true), Field::toggle('can_have_sub', 'اجازه گرفتن زیرنماینده')->default(false),
            Field::number('max_services', 'سقف تعداد سرویس')->tab('محدودیت‌ها')->help('خالی یعنی طبق سطح'), Field::gb('max_volume_bytes', 'سقف حجم کل')->tab('محدودیت‌ها')->suffix('گیگابایت')->help('صفر یعنی بدون سقف'), Field::multi('server_ids', 'فقط این سرورها', fn (): array => Server::query()->limit(300)->pluck('name', 'id')->all())->tab('محدودیت‌ها')->full()->help('خالی یعنی همه سرورها'),
            Field::textarea('note', 'یادداشت داخلی')->full()->rules('max:2000'), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    /** قیمت پایه‌ی هر گیگ برای هر کلاس فعال؛ کلاس تازه‌ای که ادمین بسازد، خودکار اینجا اضافه می‌شود. */
    private function rateFields(): array
    {
        return ProductClass::query()->where('is_active', true)->orderBy('sort')->get()
            ->map(fn (ProductClass $c): Field => Field::money('rate_'.$c->getKey(), 'قیمت پایه هر گیگ '.$c->name)->suffix('تومان')->tab('قیمت پایه')->help('خالی یا صفر یعنی این نماینده محصول این کلاس را نمی‌تواند بسازد.'))
            ->all();
    }

    /** @return array<string, int|null> */
    private function rateValues(?Model $record): array
    {
        $values = [];
        foreach (ProductClass::query()->get() as $class) {
            $values['rate_'.$class->getKey()] = $record instanceof Reseller ? $record->classRate((int) $class->getKey()) : null;
        }

        return $values;
    }

    /** ورودی‌های rate_* را به ستون class_rates می‌برد؛ مقدارهای کلاس‌هایی که در فرم نیستند دست نمی‌خورند. */
    private function takeRates(array &$data, ?Model $record): void
    {
        $rates = $record instanceof Reseller ? ($record->class_rates ?? []) : [];
        $touched = false;
        foreach (ProductClass::query()->get() as $class) {
            $key = 'rate_'.$class->getKey();
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $touched = true;
            $value = $data[$key];
            unset($data[$key]);
            if ($value === null || $value === '' || (int) $value <= 0) {
                unset($rates[$class->getKey()]);
            } else {
                $rates[$class->getKey()] = (int) $value;
            }
        }
        if ($touched) {
            $data['class_rates'] = $rates === [] ? null : $rates;
        }
    }

    public function extraValues(?Model $record): array
    {
        /** @var Reseller|null $record */
        return ['credit_limit' => $record !== null ? (int) $record->user->credit_limit : 0, ...$this->rateValues($record)];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (($data['max_volume_bytes'] ?? null) === 0) {
            $data['max_volume_bytes'] = null;
        }
        $this->takeRates($data, $record);
        if (array_key_exists('granted_product_ids', $data)) {
            $data['granted_product_ids'] = array_values(array_unique(array_map('intval', (array) $data['granted_product_ids'])));
        }

        return $data;
    }

    public function create(array $data, array $input): Model
    {
        return app(ResellerService::class)->create(User::query()->findOrFail((int) $data['user_id']), array_diff_key($data, ['user_id' => 1]));
    }

    public function saved(Model $record, array $input, bool $created): void
    {
        /** @var Reseller $record */
        if (array_key_exists('billing', $input)) {
            $record->user->update(['credit_limit' => $record->billing === 'postpaid' ? (int) ($input['credit_limit'] ?? 0) : 0]);
        }
        app(ResellerService::class)->syncAccess($record);
    }

    public function toggle(Model $record, bool $active): void
    {
        /** @var Reseller $record */
        $record->update(['is_active' => $active]);
        app(ResellerService::class)->syncAccess($record);
    }

    public function columns(): array
    {
        return [
            Column::text('title', 'نام'), Column::text('tier', 'سطح')->value(fn (Reseller $r): ?string => $r->tier !== null ? trim($r->tier->emoji.' '.$r->tier->name) : null), Column::money('balance', 'موجودی')->value(fn (Reseller $r): int => (int) $r->user?->balance), Column::money('sales', 'فروش ۳۰ روز')->value(fn (Reseller $r): int => app(ResellerService::class)->monthlySales($r)),
            Column::badge('billing', 'حساب', ['prepaid' => ['پیش‌پرداخت', 'emerald'], 'postpaid' => ['پس‌پرداخت', 'amber']])->secondary(), Column::text('bots', 'ربات')->value(fn (Reseller $r): string => $r->bots->map(fn (Bot $b): string => '@'.$b->username)->implode('، '))->secondary(),
        ];
    }

    public function with(): array
    {
        return ['user', 'tier', 'bots'];
    }

    public function search(): array
    {
        return ['title', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('tier_id', 'سطح', fn (): array => ResellerTier::query()->pluck('name', 'id')->all()), Filter::make('billing', 'حساب', ['prepaid' => 'پیش‌پرداخت', 'postpaid' => 'پس‌پرداخت'])];
    }

    /** @return array<string,string> همه دسترسی‌هایی که می‌شود به نماینده داد، با نام فارسی */
    private static function permissionOptions(): array
    {
        $options = [];
        foreach (ResellerService::grantable() as $key) {
            [$section, $action] = explode('.', $key, 2);
            $label = Permissions::ALL[$section]['label'] ?? $section;
            $options[$key] = $action === '*' ? $label.' (همه کارها)' : $label.' · '.(Permissions::ALL[$section]['actions'][$action] ?? $action);
        }

        return $options;
    }

    public function actions(): array
    {
        return [
            Action::make('access', 'دسترسی‌های نماینده', 'key', function (Reseller $r, array $in): string {
                $known = array_flip(ResellerService::grantable());
                $picked = array_values(array_unique(array_filter((array) ($in['permissions'] ?? []), fn ($p): bool => isset($known[$p]))));
                Admin::query()->findOrFail($r->admin_id)->update(['custom_permissions' => $picked]);

                return 'دسترسی‌های این نماینده ذخیره شد.';
            })->fields(Field::multi('permissions', 'دسترسی‌های فعال', self::permissionOptions())->required()->help('فقط کارهایی که اینجا انتخاب شوند در پنل نماینده باز می‌شوند.'))->confirm('دسترسی‌های قبلی این نماینده با انتخاب جدید جایگزین می‌شود. ادامه می‌دهید؟'),
            Action::make('settle', 'ثبت تسویه', 'hand-coins', function (Reseller $r, array $in, Admin $by): string {
                app(WalletService::class)->apply($r->user, TxType::Settlement, (int) $in['amount'], 'تسویه نماینده'.(! empty($in['note']) ? ': '.$in['note'] : ''), 'settle:'.Str::uuid(), $r, ['admin' => $by->id]);

                return 'تسویه ثبت شد. موجودی: '.Fa::money($r->user->balance);
            })->fields(Field::money('amount', 'مبلغ دریافتی')->required()->rules('min:1')->suffix('تومان'), Field::text('note', 'توضیح'))->permission('payments.edit')->style('success'),
            Action::make('invoice', 'ثبت قسط', 'calendar-dots', function (Reseller $r, array $in): string {
                $count = max(1, (int) ($in['count'] ?? 1));
                $each = intdiv((int) $in['amount'], $count);
                for ($i = 0; $i < $count; $i++) {
                    ResellerInvoice::query()->create(['reseller_id' => $r->id, 'title' => (string) $in['title'].($count > 1 ? ' ('.Fa::digits($i + 1).' از '.Fa::digits($count).')' : ''), 'amount' => $i === $count - 1 ? (int) $in['amount'] - $each * ($count - 1) : $each, 'due_at' => now()->addMonthsNoOverflow($i + 1)]);
                }

                return Fa::digits($count).' قسط ثبت شد.';
            })->fields(Field::text('title', 'عنوان')->required()->default('قسط'), Field::money('amount', 'مبلغ کل')->required()->rules('min:1000')->suffix('تومان'), Field::number('count', 'تعداد قسط ماهانه')->default(1)->rules('min:1', 'max:36')),
        ];
    }

    public function dependents(Model $record): array
    {
        /** @var Reseller $record */
        return ['ربات اختصاصی' => $record->bots()->count(), 'زیرنماینده' => $record->children()->count(), 'سرویس فعال' => Service::query()->where('user_id', $record->user_id)->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->count()];
    }

    public function trash(Model $record): void
    {
        /** @var Reseller $record */
        Admin::query()->whereKey($record->admin_id)->update(['is_active' => false]);
        $record->user?->update(['credit_limit' => 0]);
        $record->delete();
    }

    public function restore(Model $record): void
    {
        /** @var Reseller $record */
        $record->restore();
        app(ResellerService::class)->syncAccess($record);
    }
}
