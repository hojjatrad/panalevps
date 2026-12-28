<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Core\Support\Jalali;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Server;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** گزارش فروش و سود. مرز روزها با ساعت محلی حساب می‌شود، نه UTC. */
final class ReportService
{
    /** @var list<int>|null ربات‌های مجاز؛ null یعنی همه */
    private ?array $bots = null;

    /** محدود کردن گزارش به ربات‌های یک مدیر یا یک ربات خاص. */
    public function forAdmin(?Admin $admin, ?int $botId = null): self
    {
        $copy = clone $this;
        $allowed = $admin !== null && ! empty($admin->bot_ids) ? array_values(array_map('intval', $admin->bot_ids)) : null;
        $copy->bots = $botId !== null ? ($allowed === null || in_array($botId, $allowed, true) ? [$botId] : [0]) : $allowed;

        return $copy;
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable} */
    public static function range(string $period, ?string $from = null, ?string $to = null): array
    {
        $now = CarbonImmutable::now((string) config('platform.display_timezone'));
        $today = $now->startOfDay();
        [$start, $end] = match ($period) {
            'yesterday' => [$today->subDay(), $today], 'week' => [$today->subDays(6), $now], 'month' => [$today->subDays(29), $now], 'quarter' => [$today->subDays(89), $now], 'year' => [$today->subDays(364), $now],
            'custom' => [Jalali::parse($from) ?? $today, (Jalali::parse($to) ?? $today)->addDay()], default => [$today, $now],
        };

        return [$start->utc(), $end->utc()];
    }

    /** @return array<string,int> */
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $orders = fn (): Builder => $this->scope(Order::query())->where('status', OrderStatus::Completed)->where('total', '>', 0)->whereBetween('completed_at', [$from, $to]);
        $sum = fn (TxType $type): int => (int) $this->scope(WalletTransaction::query())->where('type', $type)->whereBetween('created_at', [$from, $to])->sum('amount');
        $sales = (int) $orders()->sum('total');
        $cost = (int) $orders()->sum('cost') + (int) $this->serverCost($from, $to);
        $commission = $sum(TxType::Commission);
        $gifts = $sum(TxType::Gift);

        return [
            'sales' => $sales, 'orders' => $orders()->count(), 'discount' => (int) $orders()->sum('discount'), 'cost' => $cost, 'commission' => $commission, 'gifts' => $gifts, 'profit' => $sales - $cost - $commission - $gifts,
            'deposits' => (int) $this->scope(Payment::query())->where('status', PaymentStatus::Paid)->whereBetween('paid_at', [$from, $to])->sum('amount'), 'refunds' => $sum(TxType::Refund),
            'users' => $this->scope(User::query())->whereBetween('created_at', [$from, $to])->count(), 'buyers' => $orders()->distinct()->count('user_id'),
        ];
    }

    /**
     * وضعیت همین لحظه.
     *
     * @return array<string,int>
     */
    public function now(): array
    {
        return [
            'users' => $this->scope(User::query())->count(), 'services' => $this->scope(Service::query())->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->count(),
            'expiring' => $this->scope(Service::query())->where('status', ServiceStatus::Active)->whereBetween('expires_at', [now(), now()->addDays(3)])->count(), 'online' => $this->scope(Service::query())->where('online_at', '>=', now()->subMinutes(5))->count(),
            'receipts' => $this->scope(Payment::query())->where('status', PaymentStatus::Review)->count(), 'tickets' => $this->scope(Ticket::query())->whereIn('status', ['open', 'waiting'])->count(),
            'failed_orders' => $this->scope(Order::query())->where('status', OrderStatus::Failed)->where('created_at', '>=', now()->subDays(7))->count(), 'servers_down' => $this->bots === null ? Server::query()->active()->where('status', 'down')->count() : 0,
            'wallets' => (int) $this->scope(User::query())->where('balance', '>', 0)->sum('balance'),
        ];
    }

    /**
     * نمودار روزانه با روزهای خالی.
     *
     * @return list<array{day:string,label:string,sales:int,orders:int,users:int}>
     */
    public function daily(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $minutes = intdiv(now((string) config('platform.display_timezone'))->getOffset(), 60);
        $shift = $this->sqlite() ? $minutes.' minutes' : $minutes;
        $orders = $this->scope(Order::query())->where('status', OrderStatus::Completed)->whereBetween('completed_at', [$from, $to])->toBase()->selectRaw($this->day('completed_at').' as d, sum(total) as s, count(*) as c', [$shift])->groupBy('d')->get()->keyBy('d');
        $users = $this->scope(User::query())->whereBetween('created_at', [$from, $to])->toBase()->selectRaw($this->day('created_at').' as d, count(*) as c', [$shift])->groupBy('d')->pluck('c', 'd');
        $zone = (string) config('platform.display_timezone');
        $out = [];
        for ($day = $from->setTimezone($zone)->startOfDay(); $day->lt($to); $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $out[] = ['day' => $key, 'label' => Jalali::format($day, 'm/d'), 'sales' => (int) ($orders[$key]->s ?? 0), 'orders' => (int) ($orders[$key]->c ?? 0), 'users' => (int) ($users[$key] ?? 0)];
        }

        return $out;
    }

    /** @return Collection<int, covariant array<string,mixed>> */
    public function byProduct(CarbonImmutable $from, CarbonImmutable $to, int $limit = 10): Collection
    {
        return $this->completed($from, $to)->toBase()->leftJoin('products', 'products.id', '=', 'orders.product_id')->selectRaw('coalesce(products.name, ?) as name, sum(orders.total) as sales, sum(orders.total - orders.cost) as profit, count(*) as orders', ['بدون محصول'])
            ->groupBy('products.name')->orderByDesc('sales')->limit($limit)->get()->map(fn ($r): array => ['name' => $r->name, 'sales' => (int) $r->sales, 'profit' => (int) $r->profit, 'orders' => (int) $r->orders]);
    }

    /** @return Collection<int, covariant array<string,mixed>> */
    public function byBot(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $names = Bot::query()->withTrashed()->pluck('name', 'id');

        return $this->completed($from, $to)->toBase()->selectRaw('orders.bot_id, sum(orders.total) as sales, sum(orders.cost) as cost, count(*) as orders')->groupBy('orders.bot_id')->orderByDesc('sales')->get()
            ->map(fn ($r): array => ['name' => $names[$r->bot_id] ?? '—', 'sales' => (int) $r->sales, 'profit' => (int) $r->sales - (int) $r->cost, 'orders' => (int) $r->orders]);
    }

    /** @return Collection<int, covariant array<string,mixed>> */
    public function byGateway(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->scope(Payment::query(), 'payments')->where('payments.status', PaymentStatus::Paid)->whereBetween('payments.paid_at', [$from, $to])->toBase()->leftJoin('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->selectRaw('coalesce(payment_methods.title, payments.gateway) as name, sum(payments.amount) as sales, count(*) as orders')->groupByRaw('coalesce(payment_methods.title, payments.gateway)')->orderByDesc('sales')->get()->map(fn ($r): array => ['name' => $r->name, 'sales' => (int) $r->sales, 'orders' => (int) $r->orders]);
    }

    /**
     * سود هر سرور: فروش سرویس‌های آن منهای هزینه ماهانه به نسبت بازه.
     *
     * @return Collection<int, covariant array<string,mixed>>
     */
    public function byServer(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $sales = $this->completed($from, $to)->toBase()->join('services', 'services.id', '=', 'orders.service_id')->selectRaw('services.server_id as id, sum(orders.total) as sales, count(*) as orders')->groupBy('services.server_id')->get()->keyBy('id');
        $days = max(1, (int) ceil($from->diffInHours($to) / 24));

        return Server::query()->withCount(['services as live' => fn ($q) => $q->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])])->orderBy('sort')->get()->map(function (Server $s) use ($sales, $days): array {
            $cost = intdiv($s->monthly_cost * $days, 30);
            $revenue = (int) ($sales[$s->id]->sales ?? 0);

            return ['name' => $s->name, 'sales' => $revenue, 'profit' => $revenue - $cost, 'orders' => (int) ($sales[$s->id]->orders ?? 0), 'live' => (int) $s->getAttribute('live')];
        })->sortByDesc('sales')->values();
    }

    /** @return Collection<int, covariant array<string,mixed>> */
    public function byReseller(CarbonImmutable $from, CarbonImmutable $to, int $limit = 20): Collection
    {
        return Reseller::query()->with('user')->get()->map(function (Reseller $r) use ($from, $to): array {
            $own = (int) Order::query()->where('user_id', $r->user_id)->where('status', OrderStatus::Completed)->whereBetween('completed_at', [$from, $to])->sum('total');
            $bot = Order::query()->where('reseller_id', $r->id)->where('status', OrderStatus::Completed)->whereBetween('completed_at', [$from, $to]);

            return ['name' => $r->title, 'sales' => $own + (int) (clone $bot)->sum('cost'), 'profit' => (int) (clone $bot)->sum('total') - (int) (clone $bot)->sum('cost'), 'orders' => (clone $bot)->count(), 'debt' => $r->debt()];
        })->sortByDesc('sales')->take($limit)->values();
    }

    /**
     * خلاصهٔ همه نمایندگان در بازه: فروش، سود، واریزی، خرید عمده، بدهی و موجودی.
     *
     * @return Collection<int, array{id:int,name:string,sales:int,profit:int,orders:int,deposits:int,purchases:int,balance:int,debt:int,services:int,products:int}>
     */
    public function resellers(CarbonImmutable $from, CarbonImmutable $to, int $limit = 20): Collection
    {
        return Reseller::query()->with('user')->get()->map(fn (Reseller $r): array => $this->resellerRow($r, $from, $to))->sortByDesc('sales')->take($limit)->values();
    }

    public function reseller(int $id): ?Reseller
    {
        return Reseller::query()->with('user')->find($id);
    }

    /** @return array{id:int,name:string,sales:int,profit:int,orders:int,deposits:int,purchases:int,balance:int,debt:int,services:int,products:int} */
    public function resellerRow(Reseller $r, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $own = (int) Order::query()->where('user_id', $r->user_id)->where('status', OrderStatus::Completed)->whereBetween('completed_at', [$from, $to])->sum('total');
        $sold = Order::query()->where('reseller_id', $r->id)->where('status', OrderStatus::Completed)->whereBetween('completed_at', [$from, $to]);
        $cost = (int) (clone $sold)->sum('cost');
        $wallet = WalletTransaction::query()->where('user_id', $r->user_id)->whereBetween('created_at', [$from, $to]);

        return [
            'id' => (int) $r->id,
            'name' => (string) $r->title,
            'sales' => $own + $cost,
            'profit' => (int) (clone $sold)->sum('total') - $cost,
            'orders' => (int) (clone $sold)->count(),
            'deposits' => (int) (clone $wallet)->where('type', TxType::Deposit)->sum('amount'),
            'purchases' => abs((int) (clone $wallet)->where('type', TxType::Wholesale)->sum('amount')),
            'balance' => (int) User::query()->whereKey($r->user_id)->value('balance'),
            'debt' => $r->debt(),
            'services' => Service::query()->where('reseller_id', $r->id)->count(),
            'products' => Product::query()->where('owner_reseller_id', $r->id)->count(),
        ];
    }

    private function serverCost(CarbonImmutable $from, CarbonImmutable $to): int
    {
        // هزینه سرورها فقط در نمای کل مجموعه حساب می‌شود
        return $this->bots === null ? (int) (Server::query()->sum('monthly_cost') * max(1, $from->diffInHours($to)) / 720) : 0;
    }

    /** @return Builder<Order> */
    private function completed(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->scope(Order::query(), 'orders')->where('orders.status', OrderStatus::Completed)->where('orders.total', '>', 0)->whereBetween('orders.completed_at', [$from, $to]);
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function scope(Builder $query, ?string $table = null): Builder
    {
        return $this->bots === null ? $query : $query->whereIn(($table !== null ? $table.'.' : '').'bot_id', $this->bots);
    }

    /**
     * روز محلی در MySQL و SQLite؛ به جدول منطقه زمانی دیتابیس نیاز ندارد و یک پارامتر (اختلاف ساعت) می‌گیرد.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    private function day(string $column): string
    {
        return $this->sqlite() ? 'date('.$column.', ?)' : 'date(date_add('.$column.', interval ? minute))';
    }

    private function sqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }
}
