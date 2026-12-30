<?php

declare(strict_types=1);

namespace App\Services\Resellers;

use App\Core\Hooks\Hooks;
use App\Enums\OrderStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerRequest;
use App\Models\ResellerTier;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Services\Bots\BotManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** چرخه نمایندگی: درخواست، تأیید، سطح، ربات اختصاصی و دسترسی پنل. */
final class ResellerService
{
    /** کارهایی که نماینده در پنل خودش و فقط روی ربات‌های خودش انجام می‌دهد. */
    public const PERMISSIONS = ['reports.view', 'users.view', 'users.edit', 'users.balance', 'users.message', 'users.delete', 'orders.view', 'payments.view', 'payments.approve', 'payments.edit', 'services.view', 'services.edit', 'discounts.*', 'tickets.*', 'marketing.*', 'bots.view', 'bots.edit', 'settings.view', 'settings.edit'];

    /**
     * دسترسی‌هایی که مدیر می‌تواند جداگانه به یک نماینده بدهد؛ جز پیش‌فرض نقش نماینده هستند.
     *
     * @return list<string>
     */
    public static function grantable(): array
    {
        return [...self::PERMISSIONS, 'catalog.*'];
    }

    public function __construct(private readonly BotManager $bots, private readonly Hooks $hooks) {}

    public function request(User $user, string $text): ResellerRequest
    {
        if (Reseller::query()->where('user_id', $user->id)->exists()) {
            throw new ShopException('شما همین حالا نماینده هستید.');
        }
        if (ResellerRequest::query()->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            throw new ShopException('درخواست قبلی شما در حال بررسی است.');
        }
        if (mb_strlen(trim($text)) < 10) {
            throw new ShopException('لطفاً کمی بیشتر درباره خودتان و روش فروشتان بنویسید.');
        }
        $request = ResellerRequest::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'answers' => ['text' => Str::limit(trim($text), 1500)], 'status' => 'pending']);
        $this->hooks->fire('reseller.requested', $request->setRelation('user', $user));

        return $request;
    }

    public function approve(ResellerRequest $request, ?Admin $by, ?int $tierId = null): Reseller
    {
        if ($request->status !== 'pending') {
            throw new ShopException('این درخواست قبلاً بررسی شده است.');
        }
        $reseller = $this->create($request->user, ['tier_id' => $tierId]);
        $request->update(['status' => 'approved', 'reviewed_by' => $by?->id]);
        $this->hooks->fire('reseller.approved', $reseller);

        return $reseller;
    }

    public function reject(ResellerRequest $request, ?Admin $by, string $reason = ''): void
    {
        if ($request->status !== 'pending') {
            throw new ShopException('این درخواست قبلاً بررسی شده است.');
        }
        $request->update(['status' => 'rejected', 'reply' => Str::limit($reason, 480), 'reviewed_by' => $by?->id]);
        $this->hooks->fire('reseller.rejected', $request, $reason);
    }

    /** @param array<string,mixed> $attributes */
    public function create(User $user, array $attributes = []): Reseller
    {
        return DB::transaction(function () use ($user, $attributes): Reseller {
            $reseller = Reseller::query()->withTrashed()->firstOrNew(['user_id' => $user->id]);
            $reseller->fill(['title' => Str::limit($user->displayName(), 75, ''), ...array_filter($attributes, fn ($v): bool => $v !== null), 'is_active' => true]);
            $reseller->tier_id ??= ResellerTier::query()->active()->orderBy('min_sales')->orderBy('sort')->value('id');
            $reseller->admin_id ??= $this->account($user)->id;
            $reseller->trashed() ? $reseller->restore() : $reseller->save();
            $this->syncAccess($reseller);

            return $reseller->refresh();
        });
    }

    /** ربات اختصاصی با توکن خود نماینده؛ برند، قیمت و درگاهش جداست. */
    public function connectBot(Reseller $reseller, string $token): Bot
    {
        if (! $reseller->is_active || ! $reseller->can_have_bot) {
            throw new ShopException('ساخت ربات اختصاصی برای حساب شما فعال نیست.');
        }
        $bot = $this->bots->register($token, 'reseller', $reseller);
        $this->bots->setWebhook($bot);
        $this->syncAccess($reseller);

        return $bot;
    }

    /**
     * کاربر و سرویس‌هایش را به ربات نماینده منتقل می‌کند. از این به بعد تمدید، فروش و پشتیبانی آن‌ها
     * از ربات نماینده انجام می‌شود و پنل نماینده هم همین کاربران را می‌بیند.
     */
    public function assignUser(User $user, Reseller $reseller): string
    {
        $bot = Bot::query()->where('reseller_id', $reseller->id)->where('type', 'reseller')->where('is_active', true)->orderBy('id')->first()
            ?? throw new ShopException('این نماینده هنوز ربات فعال ندارد. اول ربات اختصاصی او را ثبت کنید.');
        if ((int) $user->bot_id === (int) $bot->id) {
            return 'این کاربر از قبل در ربات همین نماینده است.';
        }
        if ($user->telegram_id !== null && User::query()->withTrashed()->where('bot_id', $bot->id)->where('telegram_id', $user->telegram_id)->exists()) {
            throw new ShopException('این حساب تلگرام از قبل در ربات نماینده ثبت شده است و انتقال انجام نشد.');
        }
        DB::transaction(function () use ($user, $bot, $reseller): void {
            Service::query()->where('user_id', $user->id)->update(['bot_id' => $bot->id, 'reseller_id' => $reseller->id]);
            $user->forceFill(['bot_id' => $bot->id])->save();
        });

        return 'کاربر به ربات «'.$bot->name.'» منتقل شد.';
    }

    /** پنل نماینده فقط ربات‌های خودش را می‌بیند. فهرست خالی یعنی «همه»، پس بدون ربات مقدار صفر گذاشته می‌شود. */
    public function syncAccess(Reseller $reseller): void
    {
        $ids = Bot::query()->where('reseller_id', $reseller->id)->pluck('id')->all();
        Admin::query()->whereKey($reseller->admin_id)->update(['bot_ids' => json_encode($ids ?: [0]), 'is_active' => $reseller->is_active]);
    }

    /**
     * نام کاربری و رمز جدید ورود به پنل نماینده. رمز قبلی باطل می‌شود و رمز فقط همین بار برگردانده می‌شود.
     *
     * @return array{login:string,password:string}
     */
    public function panelPassword(Reseller $reseller, bool $regenerate = false): array
    {
        $admin = Admin::query()->findOrFail($reseller->admin_id);
        $password = $admin->panel_password;
        if ($regenerate || $password === null || $password === '') {
            $password = Str::random(12);
            $admin->forceFill(['password' => $password, 'panel_password' => $password])->save();
        }

        return ['login' => (string) $admin->email, 'password' => $password];
    }

    /** فروش عمده ۳۰ روز اخیر؛ معیار ارتقای سطح. */
    public function monthlySales(Reseller $reseller): int
    {
        $recent = fn () => Order::query()->where('status', OrderStatus::Completed)->where('completed_at', '>=', now()->subDays(30));
        // خرید خود نماینده از ربات اصلی با مبلغ پرداختی و فروش ربات او با قیمت عمده حساب می‌شود
        $own = (int) $recent()->where('user_id', $reseller->user_id)->where(fn ($q) => $q->whereNull('reseller_id')->orWhere('reseller_id', '!=', $reseller->id))->sum('total');

        return $own + (int) $recent()->where('reseller_id', $reseller->id)->sum('cost');
    }

    /** سطح فقط بالا می‌رود؛ پایین آوردن تصمیم مدیر است. */
    public function upgradeTiers(): int
    {
        if (! setting('reseller.auto_tier', true)) {
            return 0;
        }
        $tiers = ResellerTier::query()->active()->where('min_sales', '>', 0)->orderByDesc('min_sales')->get();
        $changed = 0;
        foreach (Reseller::query()->active()->where('auto_tier', true)->with('tier', 'user.bot')->lazyById(100) as $reseller) {
            $best = $tiers->first(fn (ResellerTier $t): bool => $this->monthlySales($reseller) >= $t->min_sales);
            if ($best !== null && $best->min_sales > (int) $reseller->tier?->min_sales) {
                $reseller->update(['tier_id' => $best->id]);
                $this->hooks->fire('reseller.upgraded', $reseller->refresh(), $best);
                $changed++;
            }
        }

        return $changed;
    }

    /** بدهی کل نمایندگان پس‌پرداخت. */
    public function totalDebt(): int
    {
        return -(int) User::query()->whereIn('id', Reseller::query()->select('user_id'))->where('balance', '<', 0)->sum('balance');
    }

    /** @return list<TxType> */
    public static function walletTypes(): array
    {
        return [TxType::Wholesale, TxType::Purchase, TxType::Commission, TxType::Settlement];
    }

    private function account(User $user): Admin
    {
        $role = Role::query()->withTrashed()->firstOrCreate(['slug' => 'reseller'], ['name' => 'نماینده', 'permissions' => self::PERMISSIONS, 'is_system' => true]);
        $existing = $user->telegram_id !== null ? Admin::query()->withTrashed()->where('telegram_id', $user->telegram_id)->where('role_id', $role->id)->first() : null;
        if ($existing !== null) {
            $existing->trashed() && $existing->restore();

            return $existing;
        }

        return Admin::query()->create(['role_id' => $role->id, 'name' => Str::limit($user->displayName(), 75, ''), 'email' => 'reseller-'.$user->id.'-'.Str::lower(Str::random(6)).'@panel.local', 'password' => Str::random(40), 'telegram_id' => $user->telegram_id, 'bot_ids' => [0], 'is_active' => true]);
    }
}
