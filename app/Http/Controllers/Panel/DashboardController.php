<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Models\Bot;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Server;
use App\Services\Reports\ReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function __invoke(Request $request, ReportService $reports): Response
    {
        $admin = $this->admin();
        $bot = $request->integer('bot') ?: null;
        $bot !== null && $this->needBot($bot);
        $reports = $reports->forAdmin($admin, $bot);
        $finance = $admin->allowed('reports.view');
        $period = in_array($request->query('period'), ['week', 'month', 'quarter'], true) ? (string) $request->query('period') : 'month';

        return Inertia::render('Dashboard', [
            'bot' => $bot, 'period' => $period, 'bots' => $this->bots(), 'layout' => $admin->preferences['dashboard'] ?? null,
            'now' => $reports->now(),
            'today' => $finance ? $reports->summary(...ReportService::range('today')) : null,
            'yesterday' => $finance ? $reports->summary(...ReportService::range('yesterday')) : null,
            'chart' => $finance ? Inertia::defer(fn (): array => $reports->daily(...ReportService::range($period)), 'finance') : null,
            'products' => $finance ? Inertia::defer(fn (): Collection => $reports->byProduct(ReportService::range($period)[0], ReportService::range($period)[1], 6), 'finance') : null,
            'gateways' => $finance ? Inertia::defer(fn (): Collection => $reports->byGateway(...ReportService::range($period)), 'finance') : null,
            'orders' => $admin->allowed('orders.view') ? Inertia::defer(fn (): array => Order::query()->with('user', 'product', 'service', 'bot')->when($bot !== null || ! empty($admin->bot_ids), fn ($q) => $q->whereIn('bot_id', $bot !== null ? [$bot] : (array) $admin->bot_ids))->latest('id')->limit(7)->get()->map(fn (Order $o): array => ['id' => $o->id, 'title' => $o->title(), 'user' => $o->user?->displayName(), 'amount' => Fa::money($o->total), 'status' => $o->status->label(), 'color' => $o->status->color(), 'date' => Fa::ago($o->created_at)])->all()) : null,
            'servers' => $admin->allowed('servers.view') && empty($admin->bot_ids) ? Inertia::defer(fn (): array => Server::query()->with('location')->active()->orderBy('sort')->limit(12)->get()->map(fn (Server $s): array => ['id' => $s->id, 'name' => $s->name, 'location' => $s->location?->label(), 'status' => $s->status, 'ping' => $s->ping_ms, 'capacity' => $s->capacity, 'live' => $s->services()->whereIn('status', ['active', 'on_hold'])->count()])->all()) : null,
            'steps' => empty($admin->bot_ids) && $admin->isSuper() ? $this->steps() : [],
            'date' => Jalali::format(now(), 'l j F Y'),
        ]);
    }

    /**
     * راهنمای شروع؛ تا وقتی فروشگاه آماده فروش نشده نمایش داده می‌شود.
     *
     * @return list<array{key:string,title:string,text:string,done:bool,url:string,icon:string}>
     */
    private function steps(): array
    {
        $base = '/'.config('platform.panel_path');
        $steps = [
            ['key' => 'bot', 'title' => 'ربات را وصل کنید', 'text' => 'توکن را از @BotFather بگیرید.', 'done' => Bot::query()->whereNotNull('webhook_set_at')->exists(), 'url' => $base.'/r/bots/create', 'icon' => 'robot'],
            ['key' => 'server', 'title' => 'سرور VPN اضافه کنید', 'text' => 'فقط آدرس پنل و اطلاعات ورود لازم است.', 'done' => Server::query()->active()->exists(), 'url' => $base.'/servers/connect', 'icon' => 'hard-drives'],
            ['key' => 'product', 'title' => 'اولین محصول را بسازید', 'text' => 'حجم، مدت، قیمت و سرور آن را مشخص کنید.', 'done' => Product::query()->active()->whereHas('servers')->exists(), 'url' => $base.'/r/products/create', 'icon' => 'package'],
            ['key' => 'pay', 'title' => 'روش پرداخت را فعال کنید', 'text' => 'کارت به کارت، زرین‌پال یا رمزارز.', 'done' => PaymentMethod::query()->active()->exists(), 'url' => $base.'/r/payment-methods/create', 'icon' => 'credit-card'],
        ];

        return array_filter($steps, fn (array $s): bool => ! $s['done']) === [] ? [] : $steps;
    }

    /** ترتیب و نمایش ویجت‌ها برای هر مدیر جدا ذخیره می‌شود. */
    public function layout(Request $request): RedirectResponse
    {
        $data = $request->validate(['order' => ['array', 'max:20'], 'order.*' => ['string', 'max:30'], 'hidden' => ['array', 'max:20'], 'hidden.*' => ['string', 'max:30']]);
        $this->admin()->forceFill(['preferences' => [...($this->admin()->preferences ?? []), 'dashboard' => $data]])->saveQuietly();

        return back();
    }

    public function preference(Request $request): RedirectResponse
    {
        $data = $request->validate(['theme' => ['nullable', 'in:light,dark,auto'], 'sidebar' => ['nullable', 'boolean']]);
        $this->admin()->forceFill(['preferences' => [...($this->admin()->preferences ?? []), ...array_filter($data, fn ($v): bool => $v !== null)]])->saveQuietly();

        return back();
    }
}
