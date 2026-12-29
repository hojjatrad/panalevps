<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\ApiKey;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\ResellerInvoice;
use App\Models\ResellerTier;
use App\Services\Orders\Checkout;
use App\Services\Orders\PaymentService;
use App\Services\Orders\PricingService;
use App\Services\Reports\ReportService;
use App\Services\Resellers\ResellerService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;

/** نمایندگی: معرفی و درخواست برای کاربر عادی، داشبورد و ربات اختصاصی برای نماینده. */
final class ResellerHandler
{
    public function __construct(private readonly PricingService $pricing, private readonly ResellerService $resellers, private readonly ReportService $reports, private readonly PaymentService $payments) {}

    public function open(Ctx $ctx): void
    {
        $reseller = $this->pricing->resellerOf($ctx->user);
        if ($reseller !== null) {
            $this->dashboard($ctx, $reseller);

            return;
        }
        $tiers = ResellerTier::query()->active()->orderBy('min_sales')->get()->map(fn (ResellerTier $t): string => bt('reseller.tier_line', ['name' => trim($t->emoji.' '.$t->name), 'discount' => Fa::digits((float) $t->discount_percent), 'min' => $t->min_sales > 0 ? Fa::money($t->min_sales) : bt('reseller.no_min')]))->implode("\n");
        $intro = trim((string) setting('reseller.intro', ''));
        $ctx->show(Screen::make(bt('reseller.intro', ['intro' => $intro !== '' ? $intro : bt('reseller.default_intro'), 'tiers' => new HtmlString($tiers !== '' ? "\n\n".$tiers : '')]))->row(setting('reseller.requests', true) ? Btn::cb(bt('reseller.apply'), 'rsa', 'success') : null)->back());
    }

    private function dashboard(Ctx $ctx, Reseller $reseller): void
    {
        $user = $ctx->user;
        $bots = Bot::query()->where('reseller_id', $reseller->id)->count();
        $ctx->show(Screen::make(bt('reseller.main', [
            'title' => $reseller->title, 'tier' => trim($reseller->tier?->emoji.' '.$reseller->tier?->name) ?: '—', 'discount' => Fa::digits((float) ($reseller->tier->discount_percent ?? 0)), 'sales' => Fa::money($this->resellers->monthlySales($reseller)),
            'balance' => Fa::money($user->balance), 'credit' => new HtmlString($reseller->billing === 'postpaid' ? "\n".bt('reseller.credit', ['debt' => Fa::money($reseller->debt()), 'limit' => Fa::money($user->credit_limit)]) : ''),
            'services' => Fa::digits($user->services()->count()), 'bots' => Fa::digits($bots),
        ]))->row(Btn::cb(bt('shop.open'), 'shop', 'success'), Btn::cb(bt('wallet.top_up'), 'wt'))
            ->row(Btn::cb(bt('reseller.charge'), 'rsw', 'success'))
            ->row($reseller->can_have_bot ? Btn::cb(bt('reseller.bots'), 'rsb') : null, $reseller->can_have_sub ? Btn::cb(bt('reseller.subs'), 'rss') : null)
            ->row(ResellerInvoice::query()->where('reseller_id', $reseller->id)->whereNull('paid_at')->exists() ? Btn::cb(bt('reseller.invoices'), 'rsi') : null, $bots > 0 && $reseller->admin_id !== null ? Btn::cb(bt('reseller.panel'), 'rsl') : null)
            ->row(Btn::cb(bt('reseller.report'), 'rsr'))
            ->row(setting('reseller.api', true) ? Btn::cb(bt('reseller.api'), 'rsk') : null)->back());
    }

    /** کلید API نماینده؛ خریدهایش با قیمت نمایندگی از همین کیف پول کم می‌شود. */
    /** نام کاربری نماینده و یک رمز جدید؛ فقط همین بار نشان داده می‌شود و رمز قبلی باطل است. */
    public function panelLogin(Ctx $ctx): void
    {
        $login = $this->resellers->panelPassword($this->own($ctx));
        $ctx->show(Screen::make(bt('reseller.panel_text', [
            'url' => route('panel.login'), 'login' => $login['login'], 'password' => $login['password'],
        ]))->row(Btn::url(bt('reseller.panel_open'), route('panel.login')))->back('rs'));
    }

    public function apiKey(Ctx $ctx): void
    {
        $key = $this->keyOf($ctx);
        $base = rtrim((string) config('app.url'), '/');
        $ctx->show(Screen::make(bt('reseller.api_text', [
            'url' => $base.'/api/v1', 'key' => $key !== null ? $key->prefix.'••••••' : bt('reseller.api_none'), 'state' => bt($key !== null && ! $key->is_active ? 'reseller.api_off' : 'reseller.api_on'),
        ]))->row(Btn::cb(bt($key === null ? 'reseller.api_create' : 'reseller.api_rotate'), 'rskn', $key === null ? 'success' : 'danger'))->row(Btn::url(bt('reseller.api_docs'), $base.'/docs/api'))->back('rs'));
    }

    public function newApiKey(Ctx $ctx): void
    {
        $key = $this->keyOf($ctx);
        $plain = $key?->rotate() ?? ApiKey::issue(['name' => 'نماینده '.$this->own($ctx)->title, 'bot_id' => $ctx->user->bot_id, 'user_id' => $ctx->user->id, 'abilities' => ['shop.sell']])[1];
        $ctx->show(Screen::make(bt('reseller.api_ready', ['key' => $plain]))->row(Btn::copy(bt('reseller.api_copy'), $plain))->back('rsk'));
    }

    private function keyOf(Ctx $ctx): ?ApiKey
    {
        $this->own($ctx);
        if (! setting('reseller.api', true)) {
            throw new ShopException(bt('service.not_allowed'));
        }

        return ApiKey::query()->where('user_id', $ctx->user->id)->orderByDesc('id')->first();
    }

    public function askApply(Ctx $ctx): void
    {
        if (! setting('reseller.requests', true)) {
            throw new ShopException(bt('service.not_allowed'));
        }
        $ctx->ask('reseller_request');
        $ctx->show(Screen::make(bt('reseller.ask'))->back('rs'));
    }

    public function applyTyped(Ctx $ctx): void
    {
        $this->resellers->request($ctx->user, $ctx->text());
        $ctx->clearState();
        $ctx->show(Screen::make(bt('reseller.sent'))->back());
    }

    public function bots(Ctx $ctx): void
    {
        $reseller = $this->own($ctx);
        $bots = Bot::query()->where('reseller_id', $reseller->id)->orderBy('id')->get();
        $screen = Screen::make(bt($bots->isEmpty() ? 'reseller.no_bot' : 'reseller.bot_list'));
        foreach ($bots as $bot) {
            $screen->row(Btn::url(($bot->is_active ? '🟢 ' : '⚪️ ').'@'.$bot->username, $bot->link()), Btn::cb(bt($bot->is_active ? 'common.turn_off' : 'common.turn_on'), 'rst:'.$bot->id));
        }
        $ctx->show($screen->row($reseller->can_have_bot ? Btn::cb(bt('reseller.add_bot'), 'rsn', 'success') : null)->back('rs'));
    }

    public function askToken(Ctx $ctx): void
    {
        $this->own($ctx);
        $ctx->ask('reseller_token');
        $ctx->show(Screen::make(bt('reseller.ask_token'))->back('rsb'));
    }

    public function tokenTyped(Ctx $ctx): void
    {
        $token = $ctx->text();
        $ctx->attempt('deleteMessage', ['chat_id' => $ctx->user->telegram_id, 'message_id' => $ctx->message()['message_id'] ?? 0]); // توکن در تاریخچه چت نماند
        $bot = $this->resellers->connectBot($this->own($ctx), $token);
        $ctx->clearState();
        $ctx->show(Screen::make(bt('reseller.bot_ready', ['username' => $bot->username]))->row(Btn::url(bt('reseller.open_bot'), $bot->link()))->back('rsb'));
    }

    public function toggleBot(Ctx $ctx): void
    {
        $bot = Bot::query()->where('reseller_id', $this->own($ctx)->id)->find($ctx->arg(0)) ?? throw new ShopException(bt('service.not_allowed'));
        $bot->update(['is_active' => ! $bot->is_active]);
        $this->bots($ctx);
    }

    public function subs(Ctx $ctx): void
    {
        $reseller = $this->own($ctx);
        $subs = $reseller->children()->with('user')->limit(50)->get();
        $text = $subs->map(fn (Reseller $s): string => bt('reseller.sub_line', ['name' => $s->title, 'sales' => Fa::money($this->resellers->monthlySales($s))]))->implode("\n");
        $ctx->show(Screen::make(bt('reseller.subs_text', ['percent' => Fa::digits((float) ($reseller->tier->commission_percent ?? 0)), 'list' => new HtmlString($text !== '' ? $text : bt('reseller.no_subs'))]))->back('rs'));
    }

    /** گزارش خود نماینده: فروش، سود، واریزی، خرید عمده، تراز و بدهی در بازه انتخابی. */
    /** شارژ کیف فروش: مبلغ را انتخاب می‌کند. این پول فقط برای کسر هزینه‌ی فروش نمایندگی استفاده می‌شود. */
    public function chargeSales(Ctx $ctx): void
    {
        $this->own($ctx);
        $min = (int) setting('wallet.min', 10000);
        $max = (int) setting('wallet.max', 50000000);
        $presets = collect([100000, 200000, 500000, 1000000, 2000000, 5000000])->filter(fn (int $a): bool => $a >= $min && $a <= $max);
        $ctx->show(Screen::make(bt('reseller.charge_ask', ['min' => Fa::money($min), 'max' => Fa::money($max)]))
            ->grid($presets->map(fn (int $a): array => Btn::cb(Fa::money($a), 'rswm:'.$a)))->back('rs'));
    }

    /** روش پرداخت برای مبلغ انتخاب‌شده. */
    public function chargeMethods(Ctx $ctx): void
    {
        $this->own($ctx);
        $amount = $ctx->arg(0);
        Checkout::assertAmount($amount);
        $methods = $this->payments->methodsFor($ctx->user, $amount);
        $screen = Screen::make(bt($methods->isEmpty() ? 'order.no_method' : 'reseller.charge_methods', ['amount' => Fa::money($amount)]));
        foreach ($methods as $method) {
            $screen->row(Btn::cb($method->caption(), "rswp:{$method->id}:{$amount}", 'success'));
        }
        $ctx->show($screen->back('rsw'));
    }

    /** شروع پرداخت با هدف «کیف فروش نماینده»؛ بعد از پرداخت همان مبلغ به کیف فروش اضافه می‌شود. */
    public function chargePay(Ctx $ctx): void
    {
        $this->own($ctx);
        app(PaymentHandler::class)->topUpWith($ctx, ['purpose' => 'reseller_sales']);
    }

    public function report(Ctx $ctx): void
    {
        $reseller = $this->own($ctx);
        $periods = ['today' => 'امروز', 'yesterday' => 'دیروز', 'week' => '۷ روز', 'month' => '۳۰ روز'];
        $period = isset($periods[$ctx->args[0] ?? '']) ? (string) $ctx->args[0] : 'month';
        [$from, $to] = ReportService::range($period);
        $r = $this->reports->resellerRow($reseller, $from, $to);
        $text = bt('reseller.report_text', [
            'period' => $periods[$period], 'sales' => Fa::money($r['sales']), 'orders' => Fa::digits($r['orders']), 'profit' => Fa::money($r['profit']),
            'deposits' => Fa::money($r['deposits']), 'purchases' => Fa::money($r['purchases']), 'balance' => Fa::money($r['balance']),
            'debt' => Fa::money($r['debt']), 'services' => Fa::digits($r['services']), 'products' => Fa::digits($r['products']),
        ]);
        $ctx->show(Screen::make($text)
            ->row(...array_map(fn (string $key, string $label): array => Btn::cb(($key === $period ? '✅ ' : '').$label, 'rsr:'.$key), array_keys($periods), $periods))
            ->back('rs'));
    }

    public function invoices(Ctx $ctx): void
    {
        $text = ResellerInvoice::query()->where('reseller_id', $this->own($ctx)->id)->whereNull('paid_at')->orderBy('due_at')->limit(20)->get()
            ->map(fn (ResellerInvoice $i): string => bt('reseller.invoice_line', ['title' => $i->title, 'left' => Fa::money($i->amount - $i->paid_amount), 'due' => $i->due_at !== null ? Jalali::format($i->due_at, 'Y/m/d') : '—']))->implode("\n");
        $ctx->show(Screen::make(bt('reseller.invoice_text')."\n\n".$text)->row(Btn::cb(bt('wallet.top_up'), 'wt', 'success'))->back('rs'));
    }

    /** ورود یک‌بارمصرف به پنل وب؛ پنج دقیقه اعتبار دارد. */
    public static function loginUrl(int $adminId): string
    {
        // امضا روی مسیر نسبی است تا پشت پروکسی یا با تغییر http و https هم معتبر بماند
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('panel.telegram', now()->addMinutes(5), ['admin' => $adminId, 'nonce' => bin2hex(random_bytes(8))], false);
    }

    private function own(Ctx $ctx): Reseller
    {
        return $this->pricing->resellerOf($ctx->user) ?? throw new ShopException(bt('service.not_allowed'));
    }
}
