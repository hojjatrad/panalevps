<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Models\Reseller;
use App\Models\Ticket;
use App\Models\User;
use App\Panel\ResourceManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class UserController extends Controller
{
    public function __construct(private readonly ResourceManager $manager) {}

    public function show(int $id): Response
    {
        $admin = $this->admin();
        $resource = $this->manager->open('users', $admin);
        /** @var User $user */
        $user = $this->manager->find($resource, $id)->load('bot', 'referrer');
        $list = function (string $key, string $permission) use ($admin, $user): ?array {
            if (! $admin->allowed($permission)) {
                return null;
            }
            $r = $this->manager->open($key, $admin);
            $rows = $this->manager->query($r)->where('user_id', $user->id)->latest('id')->limit(50)->get();

            return ['schema' => $this->manager->schema($r), 'rows' => $rows->map(fn (Model $m): array => $this->manager->row($r, $m))->all()];
        };
        $reseller = Reseller::query()->with('tier')->where('user_id', $user->id)->first();

        return Inertia::render('Users/Show', [
            'schema' => $this->manager->schema($resource), 'row' => $this->manager->row($resource, $user),
            'user' => [
                'id' => $user->id, 'name' => $user->displayName(), 'telegram_id' => (string) $user->telegram_id, 'username' => $user->username, 'phone' => $user->phone, 'bot' => $user->bot?->name, 'active' => $user->is_active, 'block_reason' => $user->block_reason, 'blocked_bot' => $user->has_blocked_bot,
                'balance' => Fa::money($user->balance), 'credit' => $user->credit_limit > 0 ? Fa::money($user->credit_limit) : null, 'points' => Fa::number($user->points), 'spent' => Fa::money((int) $user->orders()->where('status', 'completed')->sum('total')), 'orders' => Fa::number($user->orders()->where('status', 'completed')->count()),
                'joined' => Jalali::format($user->created_at), 'seen' => Fa::ago($user->last_seen_at), 'note' => $user->note, 'tags' => $user->tags ?? [], 'referrer' => $user->referrer !== null ? ['id' => $user->referrer->id, 'name' => $user->referrer->displayName()] : null, 'referrals' => Fa::number($user->referrals()->count()),
                'reseller' => $reseller !== null ? ['title' => $reseller->title, 'tier' => $reseller->tier?->name] : null,
            ],
            'services' => $list('services', 'services.view'), 'orders' => Inertia::defer(fn (): ?array => $list('orders', 'orders.view')), 'payments' => Inertia::defer(fn (): ?array => $list('payments', 'payments.view')), 'transactions' => Inertia::defer(fn (): ?array => $list('transactions', 'payments.view')),
            'tickets' => $admin->allowed('tickets.view') ? Inertia::defer(fn (): array => Ticket::query()->where('user_id', $user->id)->latest('id')->limit(30)->get()->map(fn (Ticket $t): array => ['id' => $t->id, 'subject' => $t->subject, 'status' => Ticket::STATUSES[$t->status], 'date' => Jalali::format($t->created_at)])->all()) : null,
        ]);
    }

    /** انتخابگر کاربر در فرم‌ها؛ فقط کاربران ربات‌های مجاز همین مدیر. */
    public function pick(Request $request): JsonResponse
    {
        $resource = $this->manager->open('users', $this->admin());
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids'))));
        $users = $ids !== [] ? $this->manager->query($resource)->whereKey($ids)->get() : collect($this->manager->list($resource, ['search' => (string) $request->query('q')], 15)->items());

        return response()->json($users->map(fn (Model $u): array => ['value' => $u->getKey(), 'label' => $u instanceof User ? $u->displayName().' • '.$u->telegram_id : '#'.$u->getKey()])->values());
    }
}
