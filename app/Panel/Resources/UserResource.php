<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\Service;
use App\Models\User;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Notify\Notifier;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Services\Resellers\ResellerService;
use App\Services\WalletService;
use App\Telegram\Support\Screen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class UserResource extends Resource
{
    public static function iconActions(): bool
    {
        return true;
    }

    public static function key(): string
    {
        return 'users';
    }

    public static function model(): string
    {
        return User::class;
    }

    public static function label(): string
    {
        return 'کاربر';
    }

    public static function plural(): string
    {
        return 'کاربران';
    }

    public static function permission(): string
    {
        return 'users';
    }

    public static function icon(): string
    {
        return 'users';
    }

    public static function color(): string
    {
        return 'violet';
    }

    public static function help(): string
    {
        return 'مشتریان ربات‌ها. خاموش کردن یک کاربر یعنی مسدود شدن او در ربات.';
    }

    public static function creatable(): bool
    {
        return false;
    }

    /** نماینده می‌تواند مشتری جدید را برای ربات‌های خودش ثبت کند؛ مدیر اصلی همچنان نه. */
    public function canCreate(): bool
    {
        $admin = $this->admin();

        return $admin !== null && ($admin->bot_ids ?? []) !== [] && $admin->allowed('users.edit') && Reseller::query()->where('admin_id', $admin->id)->exists();
    }

    /** @param  array<string,mixed>  $data */
    public function saving(array $data, ?Model $record): array
    {
        if ($record !== null) {
            return $data;
        }
        $botId = (int) ($data['bot_id'] ?? 0);
        $telegramId = (int) ($data['telegram_id'] ?? 0);
        if ($botId === 0 || $telegramId === 0) {
            throw new ShopException('ربات و آیدی عددی تلگرام الزامی است.');
        }
        if (User::query()->withTrashed()->where('bot_id', $botId)->where('telegram_id', $telegramId)->exists()) {
            throw new ShopException('این آیدی در این ربات قبلاً ثبت شده است.');
        }

        return $data + ['locale' => (string) Bot::query()->whereKey($botId)->value('locale') ?: 'fa'];
    }

    public function url(Model $record): string
    {
        return '/'.config('platform.panel_path').'/users/'.$record->getKey();
    }

    public function fields(?Model $record): array
    {
        $create = $record === null && $this->canCreate();

        return [
            ...($create ? [$this->botField(), Field::number('telegram_id', 'آیدی عددی تلگرام')->required()->rules('max:9999999999')->help('آیدی عددی تلگرام مشتری در همین ربات.')] : []),
            Field::toggle('is_active', 'دسترسی به ربات')->default(true), Field::text('block_reason', 'دلیل مسدود شدن')->showIf('is_active', false)->rules('max:200'), Field::money('credit_limit', 'سقف خرید اعتباری')->default(0)->suffix('تومان')->help('کاربر تا این مبلغ می‌تواند موجودی منفی داشته باشد.'),
            Field::text('phone', 'شماره تلفن')->ltr()->rules('max:20'), Field::tags('tags', 'برچسب‌ها')->help('برای پیام همگانی هدفمند هم استفاده می‌شود.'), Field::textarea('note', 'یادداشت داخلی')->full()->rules('max:2000'),
        ];
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام')->value(fn (User $u): string => $u->displayName()), Column::code('telegram_id', 'آیدی عددی'), Column::text('username', 'نام کاربری')->value(fn (User $u): ?string => $u->username ? '@'.$u->username : null)->secondary(), Column::money('balance', 'موجودی')->sortable(),
            Column::number('live_count', 'سرویس فعال')->value(fn (User $u): int => (int) $u->live_count), Column::money('spent', 'خرید کل')->value(fn (User $u): int => (int) $u->spent)->secondary(), Column::date('last_seen_at', 'آخرین فعالیت')->sortable()->secondary(), Column::date('created_at', 'عضویت')->sortable()->secondary(), $this->botColumn(),
        ];
    }

    public function query(Builder $query): void
    {
        $query->withCount(['services as live_count' => fn ($q) => $q->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])])->withSum(['orders as spent' => fn ($q) => $q->where('status', OrderStatus::Completed)], 'total');
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['first_name', 'last_name', 'username', 'telegram_id', 'phone', 'note'];
    }

    public function filters(): array
    {
        return [Filter::make('segment', 'گروه', self::segments(), fn ($q, string $v) => self::segment($q, $v)), $this->botFilter()];
    }

    private static function adminOnly(Admin $by): void
    {
        if (Reseller::query()->where('admin_id', $by->id)->exists()) {
            throw new ShopException('این کار فقط برای مدیر اصلی است.');
        }
    }

    /** @return array<string,string> */
    public static function segments(): array
    {
        return ['active' => 'سرویس فعال دارند', 'expired' => 'سرویس منقضی دارند', 'never' => 'هنوز خرید نکرده‌اند', 'test_only' => 'فقط تست گرفته‌اند', 'reseller' => 'نمایندگان', 'balance' => 'موجودی دارند', 'debt' => 'بدهکار', 'inactive' => '۳۰ روز غیرفعال', 'blocked_bot' => 'ربات را بلاک کرده‌اند'];
    }

    /**
     * بخش‌بندی مشترک فهرست کاربران و پیام همگانی.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $q
     */
    public static function segment(Builder $q, string $segment): void
    {
        match ($segment) {
            'active' => $q->whereHas('services', fn ($s) => $s->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])),
            'expired' => $q->whereHas('services', fn ($s) => $s->whereIn('status', [ServiceStatus::Expired, ServiceStatus::Limited]))->whereDoesntHave('services', fn ($s) => $s->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])),
            'never' => $q->whereDoesntHave('orders', fn ($o) => $o->where('status', OrderStatus::Completed)->where('total', '>', 0)),
            'test_only' => $q->whereNotNull('test_used_at')->whereDoesntHave('orders', fn ($o) => $o->where('status', OrderStatus::Completed)->where('total', '>', 0)),
            'reseller' => $q->whereIn('users.id', Reseller::query()->active()->select('user_id')), 'balance' => $q->where('balance', '>', 0), 'debt' => $q->where('balance', '<', 0),
            'inactive' => $q->where('last_seen_at', '<', now()->subDays(30)), 'blocked_bot' => $q->where('has_blocked_bot', true), default => null,
        };
    }

    public function actions(): array
    {
        return [
            Action::make('balance', 'تغییر موجودی', 'wallet', function (User $u, array $in, Admin $by): string {
                $amount = (int) $in['amount'] * ($in['direction'] === 'down' ? -1 : 1);
                $reason = trim((string) ($in['reason'] ?? '')) ?: 'تغییر توسط '.$by->name;
                $key = 'adjust:'.Str::uuid();
                $wallet = app(WalletService::class);
                $reseller = Reseller::query()->where('admin_id', $by->id)->first();
                if ($reseller === null) {
                    $wallet->apply($u, TxType::Adjust, $amount, $reason, $key, null, ['admin' => $by->id]);
                } else {
                    // افزایش موجودی مشتری از کیف پول نماینده کسر می‌شود و کاهش آن به کیف پول نماینده برمی‌گردد.
                    // اگر هر کدام از دو طرف کافی نباشد، هیچ‌کدام ثبت نمی‌شود.
                    DB::transaction(function () use ($u, $amount, $reason, $key, $by, $reseller, $wallet): void {
                        $payer = User::query()->findOrFail($reseller->user_id);
                        if ($amount > 0) {
                            $wallet->apply($payer, TxType::TransferOut, -$amount, 'شارژ مشتری '.$u->displayName().': '.$reason, 'reseller:'.$key, $u, ['admin' => $by->id]);
                            $wallet->apply($u, TxType::TransferIn, $amount, 'شارژ از کیف پول نماینده: '.$reason, $key, $payer, ['admin' => $by->id]);
                        } else {
                            $wallet->apply($u, TxType::TransferOut, $amount, 'کاهش موجودی مشتری توسط نماینده: '.$reason, $key, $payer, ['admin' => $by->id]);
                            $wallet->apply($payer, TxType::TransferIn, -$amount, 'بازگشت از موجودی مشتری: '.$reason, 'reseller:'.$key, $u, ['admin' => $by->id]);
                        }
                    });
                }
                if (! empty($in['notify'])) {
                    app(Notifier::class)->user($u->loadMissing('bot'), fn (): Screen => Screen::make(bt($amount > 0 ? 'wallet.admin_added' : 'wallet.admin_taken', ['amount' => Fa::money(abs($amount)), 'reason' => (string) ($in['reason'] ?? '') ?: '—', 'balance' => Fa::money($u->balance)])));
                }

                return 'موجودی جدید: '.Fa::money($u->balance);
            })->fields(Field::select('direction', 'نوع', ['up' => 'افزایش', 'down' => 'کاهش'])->required()->default('up'), Field::money('amount', 'مبلغ')->required()->rules('min:1')->suffix('تومان'), Field::text('reason', 'توضیح'), Field::toggle('notify', 'به کاربر اطلاع داده شود')->default(true))->permission('balance')->style('success')->bulk(),
            Action::make('message', 'ارسال پیام', 'paper-plane-tilt', function (User $u, array $in): string {
                $sent = app(Notifier::class)->user($u->loadMissing('bot'), fn (): Screen => Screen::make(bt('common.from_admin', ['text' => (string) $in['text']])));

                return $sent ? 'پیام فرستاده شد.' : throw new ShopException('پیام نرسید؛ کاربر ربات را بلاک کرده یا مسدود است.');
            })->fields(Field::textarea('text', 'متن پیام')->required()->rules('max:3500')->full())->permission('message')->bulk(),
            Action::make('grant', 'دادن سرویس رایگان', 'gift', function (User $u, array $in, Admin $by): string {
                $product = Product::query()->findOrFail((int) $in['product_id']);
                $orders = app(OrderService::class);
                $input = array_filter(['gb' => (int) ($in['gb'] ?? 0), 'days' => (int) ($in['days'] ?? 0), 'granted_by' => $by->id]);
                $order = $orders->create($u->loadMissing('bot'), OrderType::New, app(PricingService::class)->gift($u, $product, $by->name, $input), $input, $product);
                $orders->pay($order->load('user.bot'));

                return 'سفارش '.$order->code.' ثبت شد و سرویس برای کاربر فرستاده می‌شود.';
            })->fields(Field::relation('product_id', 'محصول', Product::class, 'name', fn ($q) => $q->active())->required(), Field::number('gb', 'حجم')->suffix('گیگ')->help('فقط برای پلن دلخواه'), Field::number('days', 'مدت')->suffix('روز')->help('فقط برای پلن دلخواه'))->permission('services.edit'),
            Action::make('reseller', 'تبدیل به نماینده', 'handshake', function (User $u, array $in, Admin $by): string {
                self::adminOnly($by);
                app(ResellerService::class)->create($u, ['tier_id' => $in['tier_id'] ?? null]);

                return 'کاربر نماینده شد.';
            })->fields(Field::relation('tier_id', 'سطح', ResellerTier::class))->permission('resellers.edit')->visible(fn (User $u): bool => ! Reseller::query()->where('user_id', $u->id)->exists()),
            Action::make('to_reseller', 'انتقال به نماینده', 'arrows-left-right', function (User $u, array $in, Admin $by): string {
                self::adminOnly($by);
                return app(ResellerService::class)->assignUser($u, Reseller::query()->findOrFail((int) $in['reseller_id']));
            })->fields(Field::relation('reseller_id', 'نماینده', Reseller::class, 'title')->required()->help('کاربر و سرویس‌هایش به ربات این نماینده می‌روند.'))->permission('resellers.edit')->bulk(),
            Action::make('reset_test', 'اجازه تست دوباره', 'flask', function (User $u): string {
                $u->update(['test_used_at' => null]);

                return 'کاربر می‌تواند دوباره سرویس تست بگیرد.';
            })->visible(fn (User $u): bool => $u->test_used_at !== null)->bulk(),
        ];
    }

    public function dependents(Model $record): array
    {
        return ['سرویس فعال' => Service::query()->where('user_id', $record->getKey())->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->count()];
    }

    public function title(Model $record): string
    {
        /** @var User $record */
        return $record->displayName();
    }
}
