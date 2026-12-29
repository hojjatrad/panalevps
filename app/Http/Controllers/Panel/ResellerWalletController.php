<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\TxType;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\WalletTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * کیف پول نمایندگان: شارژ کیف فروش، کسر هر فروش و صورت‌حساب کامل.
 * هر نماینده کیف پول خودش را دارد (موجودی کاربرش)؛ این صفحه‌ها فقط نمایش و مدیریت آن را انجام می‌دهند.
 */
final class ResellerWalletController extends Controller
{
    public function index(): Response
    {
        $own = $this->scope();
        $resellers = Reseller::query()->with(['user', 'tier'])
            ->when($own !== null, fn ($q) => $q->whereKey($own->id))
            ->orderByDesc('id')->limit(300)->get();
        $sums = $this->sums($resellers->pluck('user_id')->all());

        $rows = $resellers->map(fn (Reseller $r): array => [
            'id' => $r->id,
            'name' => $r->title,
            'user' => $r->user?->displayName(),
            'tier' => $r->tier?->name ?? '—',
            'billing' => $r->billing === 'postpaid' ? 'پس‌پرداخت' : 'پیش‌پرداخت',
            'is_active' => (bool) $r->is_active,
            'balance' => (int) ($r->user?->balance ?? 0),
            'charged' => (int) ($sums[$r->user_id]->charged ?? 0),
            'deducted' => (int) ($sums[$r->user_id]->deducted ?? 0),
            'balance_text' => Fa::money((int) ($r->user?->balance ?? 0)),
            'charged_text' => Fa::money((int) ($sums[$r->user_id]->charged ?? 0)),
            'deducted_text' => Fa::money((int) ($sums[$r->user_id]->deducted ?? 0)),
        ]);

        return Inertia::render('Resellers/Wallets', ['rows' => $rows->values()]);
    }

    public function show(int $id): Response
    {
        $own = $this->scope();
        $reseller = Reseller::query()->with(['user', 'tier'])->findOrFail($id);
        if ($own !== null && $own->id !== $reseller->id) {
            throw new AuthorizationException('فقط صورت‌حساب خودتان را می‌توانید ببینید.');
        }
        $user = $reseller->user ?? abort(404);

        $base = WalletTransaction::query()->where('user_id', $user->id);
        $summary = [
            'balance' => (int) $user->balance,
            'credit' => (int) $user->credit_limit,
            'spendable' => $user->spendable(),
            'charged' => (int) (clone $base)->where('type', TxType::Deposit->value)->where('meta', 'like', '%"purpose":"reseller_sales"%')->sum('amount'),
            'other_deposits' => (int) (clone $base)->where('type', TxType::Deposit->value)->where(fn ($q) => $q->whereNull('meta')->orWhere('meta', 'not like', '%"purpose":"reseller_sales"%'))->sum('amount'),
            'deducted' => -(int) (clone $base)->where('type', TxType::Wholesale->value)->sum('amount'),
            'settled' => (int) (clone $base)->where('type', TxType::Settlement->value)->sum('amount'),
            'adjusted' => (int) (clone $base)->where('type', TxType::Adjust->value)->sum('amount'),
        ];

        $transactions = (clone $base)->orderByDesc('id')->paginate(40)->withQueryString();
        $orders = Order::query()->with(['product', 'service', 'bot'])
            ->whereIn('id', (clone $base)->where('type', TxType::Wholesale->value)->where('reference_type', 'order')->pluck('reference_id'))
            ->get()->keyBy('id');

        $line = fn (WalletTransaction $t): array => [
            'id' => $t->id,
            'date' => Jalali::format($t->created_at, 'Y/m/d H:i'),
            'type' => $t->type->label(),
            'color' => $t->type->color(),
            'description' => $t->description,
            'amount' => (int) $t->amount,
            'amount_text' => Fa::money(abs((int) $t->amount)),
            'sign' => $t->amount >= 0 ? '+' : '−',
            'balance_after' => Fa::money((int) $t->balance_after),
        ];

        // فاکتور فروش: هر فروش با سرویس و کد سفارش و مبلغ کسرشده
        $invoice = (clone $base)->where('type', TxType::Wholesale->value)->orderByDesc('id')->limit(300)->get()
            ->map(function (WalletTransaction $t) use ($orders, $line): array {
                $order = $t->reference_id !== null ? $orders->get($t->reference_id) : null;

                return $line($t) + [
                    'order_code' => $order?->code ?? '—',
                    'service' => $order !== null ? $order->title() : $t->description,
                    'bot' => $order?->bot?->username ? '@'.$order->bot->username : '—',
                ];
            });

        return Inertia::render('Resellers/Statement', [
            'reseller' => [
                'id' => $reseller->id,
                'name' => $reseller->title,
                'user' => $user->displayName(),
                'tier' => $reseller->tier?->name ?? '—',
                'billing' => $reseller->billing === 'postpaid' ? 'پس‌پرداخت (با سقف بدهی)' : 'پیش‌پرداخت (از موجودی)',
                'is_active' => (bool) $reseller->is_active,
                'printed_at' => Jalali::format(now(), 'Y/m/d H:i'),
            ],
            'summary' => array_map(fn ($v) => ['raw' => $v, 'text' => Fa::money((int) $v)], $summary),
            'invoice' => $invoice->values(),
            'transactions' => $transactions->through($line),
        ]);
    }

    /**
     * مدیر دارای دسترسی نمایندگان همه را می‌بیند (null)؛ نماینده فقط صورت‌حساب خودش را.
     */
    private function scope(): ?Reseller
    {
        $admin = $this->admin();
        if ($admin->allowed('resellers.view')) {
            return null;
        }

        return Reseller::query()->where('admin_id', $admin->id)->first()
            ?? throw new AuthorizationException('به این بخش دسترسی ندارید.');
    }

    /**
     * جمع شارژ کیف فروش و کسر فروش برای هر کاربر نماینده، در یک کوئری.
     *
     * @param  list<int>  $userIds
     * @return array<int, object{charged:int, deducted:int}>
     */
    private function sums(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return WalletTransaction::query()->toBase()
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, sum(case when type = ? and meta like ? then amount else 0 end) as charged, sum(case when type = ? then -amount else 0 end) as deducted', [TxType::Deposit->value, '%"purpose":"reseller_sales"%', TxType::Wholesale->value])
            ->groupBy('user_id')
            ->get()->keyBy('user_id')->all();
    }
}
