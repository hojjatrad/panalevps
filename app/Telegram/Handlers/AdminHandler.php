<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Settings\Settings;
use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\PaymentStatus;
use App\Exceptions\ShopException;
use App\Listeners\BotEvents;
use App\Models\Admin;
use App\Models\Broadcast;
use App\Models\CannedReply;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ResellerRequest;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Panel\Resources\UserResource;
use App\Repositories\ServiceRepository;
use App\Repositories\UserRepository;
use App\Services\Marketing\BroadcastService;
use App\Services\Orders\PaymentService;
use App\Services\Reports\ReportService;
use App\Services\Resellers\ResellerService;
use App\Services\Support\TicketService;
use App\Services\System\BackupService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** پنل مدیریت سریع داخل ربات: گزارش، رسیدها، تیکت‌ها، جستجوی کاربر و پیام همگانی. */
final class AdminHandler
{
    private const REASONS = ['رسید خوانا نیست', 'مبلغ واریزی با فاکتور یکی نیست', 'واریز در حساب ما دیده نشد', 'رسید تکراری است'];

    public function __construct(private readonly ReportService $reports, private readonly PaymentService $payments, private readonly TicketService $tickets, private readonly ResellerService $resellers, private readonly Settings $settings, private readonly UserRepository $users, private readonly ServiceRepository $serviceRows) {}

    public function home(Ctx $ctx): void
    {
        $reports = $this->reports->forAdmin($ctx->admin());
        $now = $reports->now();
        $can = fn (string $p): bool => $ctx->adminCan($p);
        $today = $can('reports.view') ? $reports->summary(...ReportService::range('today')) : null;
        $lines = array_filter([
            $today !== null ? bt('admin.today', ['sales' => Fa::money($today['sales']), 'orders' => Fa::digits($today['orders']), 'users' => Fa::digits($today['users'])]) : null,
            bt('admin.now', ['services' => Fa::digits($now['services']), 'expiring' => Fa::digits($now['expiring'])]),
            $now['servers_down'] > 0 ? bt('admin.down', ['count' => Fa::digits($now['servers_down'])]) : null, $now['failed_orders'] > 0 && $can('orders.view') ? bt('admin.failed', ['count' => Fa::digits($now['failed_orders'])]) : null,
        ]);
        $badge = fn (string $text, int $count): string => $text.($count > 0 ? ' ('.Fa::digits($count).')' : '');
        $screen = Screen::make(bt('admin.home', ['name' => (string) $ctx->admin()?->name])."\n\n".implode("\n", $lines));
        $screen->row($can('payments.approve') ? Btn::cb($badge(bt('admin.receipts'), $now['receipts']), 'a.p', $now['receipts'] > 0 ? 'success' : null) : null, $can('tickets.view') ? Btn::cb($badge(bt('admin.tickets'), $now['tickets']), 'a.t', $now['tickets'] > 0 ? 'success' : null) : null)
            ->row($can('users.view') ? Btn::cb(bt('admin.find_user'), 'a.u') : null, $can('reports.view') ? Btn::cb(bt('admin.reports'), 'a.rp:today') : null)
            ->row($can('marketing.edit') ? Btn::cb(bt('admin.broadcast'), 'a.bc') : null, Btn::cb(bt('admin.manage'), 'a.m'))
            ->row($can('settings.edit') ? Btn::cb(bt(setting('general.maintenance', false) ? 'admin.maintenance_on' : 'admin.maintenance_off'), 'a.mt') : null, Btn::url(bt('admin.panel_login'), ResellerHandler::loginUrl((int) $ctx->admin()?->id)));
        $ctx->show($screen->back());
    }

    public function maintenance(Ctx $ctx): void
    {
        $this->can($ctx, 'settings.edit');
        // مدیر محدود به یک ربات فقط همان ربات را به حالت تعمیر می‌برد
        $this->settings->set('general.maintenance', ! setting('general.maintenance', false), ($ctx->admin()->bot_ids ?? []) === [] ? 0 : $ctx->bot->id);
        $this->home($ctx);
    }

    public function report(Ctx $ctx): void
    {
        $this->can($ctx, 'reports.view');
        $periods = ['today' => 'امروز', 'yesterday' => 'دیروز', 'week' => '۷ روز', 'month' => '۳۰ روز'];
        $period = isset($periods[$ctx->args[0] ?? '']) ? $ctx->args[0] : 'today';
        [$from, $to] = ReportService::range($period);
        $reports = $this->reports->forAdmin($ctx->admin());
        $s = $reports->summary($from, $to);
        $top = $reports->byProduct($from, $to, 5)->map(fn (array $p): string => '• '.e((string) $p['name']).': '.Fa::money($p['sales']).' ('.Fa::digits($p['orders']).')')->implode("\n");
        $gateways = $reports->byGateway($from, $to)->map(fn (array $p): string => '• '.e((string) $p['name']).': '.Fa::money($p['sales']))->implode("\n");
        $ctx->show(Screen::make(bt('admin.report', [
            'period' => $periods[$period], 'sales' => Fa::money($s['sales']), 'orders' => Fa::digits($s['orders']), 'profit' => Fa::money($s['profit']), 'deposits' => Fa::money($s['deposits']), 'refunds' => Fa::money($s['refunds']), 'users' => Fa::digits($s['users']), 'buyers' => Fa::digits($s['buyers']),
        ]).($top !== '' ? "\n\n<b>".bt('admin.top_products')."</b>\n".$top : '').($gateways !== '' ? "\n\n<b>".bt('admin.by_gateway')."</b>\n".$gateways : ''))
            ->row(...array_map(fn (string $key, string $label): array => Btn::cb(($key === $period ? '✅ ' : '').$label, 'a.rp:'.$key), array_keys($periods), $periods))
            ->row(Btn::cb(bt('admin.reseller_report_button'), 'a.rr:'.$period))->back('a'));
    }

    /** @return array<string,string> */
    private function periods(): array
    {
        return ['today' => 'امروز', 'yesterday' => 'دیروز', 'week' => '۷ روز', 'month' => '۳۰ روز'];
    }

    public function resellerReport(Ctx $ctx): void
    {
        $this->can($ctx, 'reports.view');
        $periods = $this->periods();
        $period = isset($periods[$ctx->args[0] ?? '']) ? (string) $ctx->args[0] : 'month';
        [$from, $to] = ReportService::range($period);
        $rows = $this->reports->resellers($from, $to);
        $lines = $rows->map(fn (array $r): string => '• '.e((string) $r['name']).': فروش '.Fa::money($r['sales']).' • سود '.Fa::money($r['profit']).' • واریزی '.Fa::money($r['deposits']).' • بدهی '.Fa::money($r['debt']))->implode("\n");
        $ctx->show(Screen::make(bt('admin.reseller_report', ['period' => $periods[$period]]).($lines !== '' ? "\n\n".$lines : "\n\n".bt('admin.reseller_none')))
            ->grid($rows->map(fn (array $r): array => Btn::cb((string) $r['name'], 'a.rrv:'.$r['id'].':'.$period)), 1)
            ->row(...array_map(fn (string $key, string $label): array => Btn::cb(($key === $period ? '✅ ' : '').$label, 'a.rr:'.$key), array_keys($periods), $periods))
            ->back('a.rp:'.$period));
    }

    public function resellerView(Ctx $ctx): void
    {
        $this->can($ctx, 'reports.view');
        $periods = $this->periods();
        $period = isset($periods[$ctx->args[1] ?? '']) ? (string) $ctx->args[1] : 'month';
        $reseller = $this->reports->reseller((int) ($ctx->args[0] ?? 0)) ?? throw new ShopException(bt('admin.reseller_gone'));
        [$from, $to] = ReportService::range($period);
        $r = $this->reports->resellerRow($reseller, $from, $to);
        $text = bt('admin.reseller_view', [
            'name' => e((string) $r['name']), 'period' => $periods[$period], 'sales' => Fa::money($r['sales']), 'orders' => Fa::digits($r['orders']),
            'profit' => Fa::money($r['profit']), 'deposits' => Fa::money($r['deposits']), 'purchases' => Fa::money($r['purchases']),
            'balance' => Fa::money($r['balance']), 'debt' => Fa::money($r['debt']), 'services' => Fa::digits($r['services']), 'products' => Fa::digits($r['products']),
        ]);
        $ctx->show(Screen::make($text)->row(Btn::cb(bt('admin.reseller_backup_button'), 'a.rrb:'.$reseller->id.':'.$period))->back('a.rr:'.$period));
    }

    public function resellerBackup(Ctx $ctx): void
    {
        $this->can($ctx, 'system.view');
        $period = isset($this->periods()[$ctx->args[1] ?? '']) ? (string) $ctx->args[1] : 'month';
        $reseller = $this->reports->reseller((int) ($ctx->args[0] ?? 0)) ?? throw new ShopException(bt('admin.reseller_gone'));
        $sent = app(BackupService::class)->sendReseller($reseller);
        $ctx->show(Screen::make(bt($sent ? 'admin.reseller_backup_sent' : 'admin.reseller_backup_failed'))->back('a.rrv:'.$reseller->id.':'.$period));
    }

    // ---------- رسیدها

    public function receipts(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $rows = $this->scoped($ctx, Payment::query())->with('user')->where('status', PaymentStatus::Review)->orderBy('id')->limit(20)->get();
        $ctx->show(Screen::make(bt($rows->isEmpty() ? 'admin.no_receipts' : 'admin.receipt_list'))->grid($rows->map(fn (Payment $p): array => Btn::cb(Fa::money($p->payableToman()).' • '.$p->user->displayName(), 'a.pv:'.$p->id)), 1)->back('a'));
    }

    public function receipt(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $payment = $this->payment($ctx);
        $ctx->show(BotEvents::receiptScreen($payment, (bool) ($payment->meta['duplicate_receipt'] ?? false))->row(Btn::cb(bt('common.back'), 'a.p')));
    }

    public function approve(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $payment = $this->payment($ctx);
        $this->payments->approve($payment, $ctx->admin());
        $this->mark($ctx, $payment, bt('admin.approved_by', ['name' => (string) $ctx->admin()?->name]));
    }

    /** دلیل‌های آماده روی همان پیام نشان داده می‌شوند تا در گروه هم با یک لمس رد شود. */
    public function askReject(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $payment = $this->payment($ctx);
        $rows = array_map(fn (string $r, int $i): array => [Btn::cb($r, 'a.prx:'.$payment->id.':'.$i, 'danger')], self::REASONS, array_keys(self::REASONS));
        if (! $ctx->isGroup()) {
            $ctx->ask('admin_reject', ['payment' => $payment->id]);
            $ctx->toast(bt('admin.reject_hint'));
        }
        $message = $ctx->message();
        $ctx->attempt('editMessageReplyMarkup', ['chat_id' => $message['chat']['id'] ?? 0, 'message_id' => $message['message_id'] ?? 0, 'reply_markup' => ['inline_keyboard' => [...$rows, [Btn::cb(bt('common.cancel'), 'a.prc:'.$payment->id)]]]]);
    }

    public function cancelReject(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $payment = $this->payment($ctx);
        $message = $ctx->message();
        $ctx->attempt('editMessageReplyMarkup', ['chat_id' => $message['chat']['id'] ?? 0, 'message_id' => $message['message_id'] ?? 0, 'reply_markup' => BotEvents::receiptScreen($payment)->keyboard()]);
    }

    public function reject(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $payment = $this->payment($ctx);
        $reason = self::REASONS[$ctx->arg(1)] ?? '';
        $this->payments->reject($payment, $ctx->admin(), $reason);
        $this->mark($ctx, $payment, bt('admin.rejected_by', ['name' => (string) $ctx->admin()?->name, 'reason' => $reason]));
    }

    public function rejectTyped(Ctx $ctx): void
    {
        $this->can($ctx, 'payments.approve');
        $ctx->args = [(string) $ctx->stateData('payment')];
        $payment = $this->payment($ctx);
        $this->payments->reject($payment, $ctx->admin(), Str::limit($ctx->text(), 300));
        $ctx->clearState();
        $ctx->say(Screen::make(bt('admin.rejected_by', ['name' => (string) $ctx->admin()?->name, 'reason' => $ctx->text()]))->row(Btn::cb(bt('admin.receipts'), 'a.p')));
    }

    /** نتیجه زیر همان رسید نوشته می‌شود تا بقیه مدیران در گروه ببینند چه کسی بررسی کرده است. */
    private function mark(Ctx $ctx, Payment $payment, string $result): void
    {
        $message = $ctx->message();
        $text = BotEvents::receiptScreen($payment)->text."\n\n".$result;
        $media = isset($message['photo']) || isset($message['document']);
        $ctx->attempt($media ? 'editMessageCaption' : 'editMessageText', ['chat_id' => $message['chat']['id'] ?? 0, 'message_id' => $message['message_id'] ?? 0, $media ? 'caption' : 'text' => $text, 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $ctx->isGroup() ? [] : [[Btn::cb(bt('admin.receipts'), 'a.p'), Btn::cb(bt('admin.open'), 'a')]]]]);
        $ctx->toast(strip_tags($result));
    }

    private function payment(Ctx $ctx): Payment
    {
        return $this->scoped($ctx, Payment::query())->with('user.bot', 'order.product', 'order.service', 'method', 'bankCard')->find($ctx->arg(0)) ?? throw new ShopException(bt('payment.unknown'));
    }

    // ---------- کاربر و سفارش

    public function askUser(Ctx $ctx): void
    {
        $this->can($ctx, 'users.view');
        $ctx->ask('admin_user');
        $ctx->show(Screen::make(bt('admin.ask_user'))->back('a'));
    }

    public function userTyped(Ctx $ctx): void
    {
        $this->can($ctx, 'users.view');
        // فوروارد پیام کاربر هم او را پیدا می‌کند
        $forwarded = (int) ($ctx->update['message']['forward_origin']['sender_user']['id'] ?? 0);
        $bots = array_values(array_map('intval', $ctx->admin()->bot_ids ?? []));
        $users = $forwarded > 0 ? $this->users->inBots($bots)->where('telegram_id', $forwarded)->limit(10)->get() : $this->users->search($ctx->text(), $bots);
        if ($users->isEmpty()) {
            throw new ShopException(bt('admin.no_user'));
        }
        $ctx->clearState();
        if ($users->count() === 1) {
            $ctx->args = [(string) $users[0]->id];
            $this->user($ctx);

            return;
        }
        $ctx->show(Screen::make(bt('admin.user_list'))->grid($users->map(fn (User $u): array => Btn::cb('👤 '.$u->displayName(), 'a.uv:'.$u->id)), 1)->back('a'));
    }

    public function user(Ctx $ctx): void
    {
        $this->can($ctx, 'users.view');
        $u = $this->scoped($ctx, User::query())->with('bot')->find($ctx->arg(0)) ?? throw new ShopException(bt('admin.no_user'));
        $spent = (int) $u->orders()->where('status', 'completed')->sum('total');
        $services = $this->serviceRows->recent($u, 8);
        $actions = array_values(array_filter([
            $ctx->adminCan('users.balance') ? Btn::cb('💰 '.bt('admin.balance'), 'a.ra:users:'.$u->id.':balance') : null, $ctx->adminCan('users.message') ? Btn::cb('✉️ '.bt('admin.message'), 'a.ra:users:'.$u->id.':message') : null,
            $ctx->adminCan('services.edit') ? Btn::cb('🎁 '.bt('admin.grant'), 'a.ra:users:'.$u->id.':grant') : null, $ctx->adminCan('users.edit') ? Btn::cb(bt($u->is_active ? 'admin.block' : 'admin.unblock'), 'a.rt:users:'.$u->id, $u->is_active ? 'danger' : 'success') : null,
        ]));
        $screen = Screen::make(bt('admin.user', [
            'name' => $u->displayName(), 'id' => (string) $u->telegram_id, 'username' => $u->username ? '@'.$u->username : '—', 'phone' => $u->phone ?? '—', 'bot' => $u->bot->name, 'balance' => Fa::money($u->balance), 'spent' => Fa::money($spent), 'joined' => Jalali::format($u->created_at), 'seen' => Fa::ago($u->last_seen_at),
            'status' => bt($u->is_active ? ($u->has_blocked_bot ? 'admin.user_blocked_bot' : 'admin.user_ok') : 'admin.user_blocked'), 'note' => $u->note ? "\n📝 ".$u->note : '',
        ]))->grid($actions);
        foreach ($services as $s) {
            $screen->row(Btn::cb($s->status->emoji().' '.$s->name.($s->volume_bytes > 0 ? ' • '.Fa::digits($s->usagePercent()).'٪' : ''), 'a.rv:services:'.$s->id));
        }
        $ctx->show($screen->back('a'));
    }

    public function order(Ctx $ctx): void
    {
        $this->can($ctx, 'orders.view');
        $o = $this->scoped($ctx, Order::query())->with('user', 'product', 'service')->find($ctx->arg(0)) ?? throw new ShopException(bt('order.closed'));
        $ctx->args = ['orders', (string) $o->id];
        app(AdminResourceHandler::class)->view($ctx);
    }

    public function server(Ctx $ctx): void
    {
        $ctx->args = ['servers', (string) $ctx->arg(0)];
        app(AdminResourceHandler::class)->view($ctx);
    }

    // ---------- تیکت

    public function tickets(Ctx $ctx): void
    {
        $this->can($ctx, 'tickets.view');
        $rows = $this->scoped($ctx, Ticket::query())->with('user')->whereIn('status', ['open', 'waiting'])->orderByRaw("case priority when 'high' then 0 when 'normal' then 1 else 2 end")->orderBy('last_reply_at')->limit(20)->get();
        $ctx->show(Screen::make(bt($rows->isEmpty() ? 'admin.no_tickets' : 'admin.ticket_list'))->grid($rows->map(fn (Ticket $t): array => Btn::cb(($t->priority === 'high' ? '🔴 ' : '🟡 ').'#'.Fa::digits($t->id).' '.$t->subject.' • '.$t->user->displayName(), 'a.tv:'.$t->id)), 1)->back('a'));
    }

    public function ticket(Ctx $ctx, ?string $notice = null): void
    {
        $this->can($ctx, 'tickets.view');
        $t = $this->findTicket($ctx, $ctx->arg(0));
        $body = $t->messages()->orderByDesc('id')->limit(6)->get()->reverse()->map(fn (TicketMessage $m): string => ($m->sender === 'admin' ? '💬 <b>' : '👤 <b>').e((string) $m->sender_name).'</b> <i>'.Jalali::format($m->created_at, 'm/d H:i').'</i>'.($m->is_internal ? ' 🔒' : '')."\n".e(mb_strimwidth((string) $m->body, 0, 500, '…')).($m->file_id ? ' 📎' : ''))->implode("\n\n");
        $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').'<b>#T'.$t->id.' '.e($t->subject)."</b>\n".e($t->user->displayName()).' • '.e($t->department->name ?? '—').' • '.Ticket::STATUSES[$t->status]."\n\n".$body);
        if ($ctx->adminCan('tickets.reply')) {
            $screen->row(Btn::cb(bt('admin.reply'), 'a.tr:'.$t->id, 'success'), Btn::cb(bt('admin.canned'), 'a.tq:'.$t->id))->row($t->status !== 'closed' ? Btn::cb(bt('admin.close_ticket'), 'a.tc:'.$t->id) : null, Btn::cb(bt('admin.view_user'), 'a.uv:'.$t->user_id));
        }
        $ctx->show($screen->back('a.t'));
    }

    public function askTicketReply(Ctx $ctx): void
    {
        $this->can($ctx, 'tickets.reply');
        $t = $this->findTicket($ctx, $ctx->arg(0));
        if ($ctx->isGroup()) {
            $ctx->toast(bt('admin.reply_in_group'), true);

            return;
        }
        $ctx->ask('admin_ticket', ['ticket' => $t->id]);
        $ctx->show(Screen::make(bt('admin.ask_reply', ['id' => (string) $t->id, 'user' => $t->user->displayName()]))->back('a.tv:'.$t->id));
    }

    public function ticketReplyTyped(Ctx $ctx): void
    {
        $this->can($ctx, 'tickets.reply');
        $t = $this->findTicket($ctx, (int) $ctx->stateData('ticket'));
        $this->tickets->adminReply($t, $ctx->admin(), $ctx->text(), $ctx->media());
        $ctx->clearState();
        $ctx->args = [(string) $t->id];
        $this->ticket($ctx, bt('admin.reply_sent'));
    }

    public function closeTicket(Ctx $ctx): void
    {
        $this->can($ctx, 'tickets.reply');
        $t = $this->findTicket($ctx, $ctx->arg(0));
        $this->tickets->close($t, 'admin');
        $ctx->toast(bt('admin.ticket_closed'));
        $ctx->isGroup() || $this->tickets($ctx);
    }

    public function canned(Ctx $ctx): void
    {
        $this->can($ctx, 'tickets.reply');
        $t = $this->findTicket($ctx, $ctx->arg(0));
        if ($ctx->arg(1) > 0) {
            $reply = CannedReply::query()->active()->findOrFail($ctx->arg(1));
            $this->tickets->adminReply($t, $ctx->admin(), strtr($reply->body, ['{name}' => $t->user->first_name ?? '']));
            $this->ticket($ctx, bt('admin.reply_sent'));

            return;
        }
        $replies = CannedReply::query()->active()->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $t->department_id))->orderBy('sort')->limit(20)->get();
        $ctx->show(Screen::make(bt($replies->isEmpty() ? 'admin.no_canned' : 'admin.canned_list'))->grid($replies->map(fn (CannedReply $r): array => Btn::cb($r->title, 'a.tq:'.$t->id.':'.$r->id)), 1)->back('a.tv:'.$t->id));
    }

    private function findTicket(Ctx $ctx, int $id): Ticket
    {
        return $this->scoped($ctx, Ticket::query())->with('user', 'department')->find($id) ?? throw new ShopException(bt('ticket.gone'));
    }

    // ---------- نمایندگی

    public function approveRequest(Ctx $ctx): void
    {
        $this->can($ctx, 'resellers.edit');
        $request = $this->scoped($ctx, ResellerRequest::query())->with('user.bot')->findOrFail($ctx->arg(0));
        $this->resellers->approve($request, $ctx->admin());
        $this->stamp($ctx, bt('admin.approved_by', ['name' => (string) $ctx->admin()?->name]));
    }

    public function rejectRequest(Ctx $ctx): void
    {
        $this->can($ctx, 'resellers.edit');
        $request = $this->scoped($ctx, ResellerRequest::query())->with('user.bot')->findOrFail($ctx->arg(0));
        $this->resellers->reject($request, $ctx->admin());
        $this->stamp($ctx, bt('admin.rejected_by', ['name' => (string) $ctx->admin()?->name, 'reason' => '']));
    }

    private function stamp(Ctx $ctx, string $result): void
    {
        $message = $ctx->message();
        $ctx->attempt('editMessageText', ['chat_id' => $message['chat']['id'] ?? 0, 'message_id' => $message['message_id'] ?? 0, 'text' => e((string) ($message['text'] ?? ''))."\n\n".$result, 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => []]]);
        $ctx->toast(strip_tags($result));
    }

    // ---------- پیام همگانی

    public function askBroadcast(Ctx $ctx): void
    {
        $this->can($ctx, 'marketing.edit');
        $ctx->ask('admin_broadcast');
        $ctx->show(Screen::make(bt('admin.ask_broadcast'))->back('a'));
    }

    public function broadcastTyped(Ctx $ctx): void
    {
        $this->can($ctx, 'marketing.edit');
        $media = $ctx->media();
        if ($ctx->text() === '' && $media === null) {
            throw new ShopException(bt('admin.ask_broadcast'));
        }
        $broadcast = Broadcast::query()->create(['bot_id' => $ctx->bot->id, 'title' => Str::limit($ctx->text() ?: 'پیام همگانی', 60), 'body' => $ctx->html(), 'media_type' => $media !== null ? (in_array($media['type'], ['photo', 'video'], true) ? $media['type'] : 'document') : null, 'media' => $media['id'] ?? null, 'status' => 'draft']);
        $ctx->clearState();
        $this->broadcastPreview($ctx, $broadcast);
    }

    /** a.bs:شناسه:گروه */
    public function broadcastSegment(Ctx $ctx): void
    {
        $this->can($ctx, 'marketing.edit');
        $broadcast = $this->scoped($ctx, Broadcast::query())->where('status', 'draft')->findOrFail($ctx->arg(0));
        $segment = (string) ($ctx->args[1] ?? '');
        $broadcast->update(['filters' => [...($broadcast->filters ?? []), 'segment' => isset(UserResource::segments()[$segment]) ? $segment : '']]);
        $this->broadcastPreview($ctx, $broadcast);
    }

    private function broadcastPreview(Ctx $ctx, Broadcast $broadcast): void
    {
        $segments = ['' => 'همه کاربران', ...array_diff_key(UserResource::segments(), ['blocked_bot' => 1])];
        $current = (string) ($broadcast->filters['segment'] ?? '');
        $ctx->show(Screen::make(bt('admin.broadcast_preview', ['segment' => $segments[$current], 'count' => Fa::number(app(BroadcastService::class)->audience($broadcast)->count()), 'text' => Str::limit(strip_tags((string) $broadcast->body), 300)]))
            ->grid(array_map(fn (string $key, string $label): array => Btn::cb(($key === $current ? '✅ ' : '').$label, 'a.bs:'.$broadcast->id.':'.$key), array_keys($segments), $segments))
            ->row(Btn::cb(bt('admin.broadcast_test'), 'a.bt:'.$broadcast->id), Btn::cb(bt('admin.broadcast_send'), 'a.bg:'.$broadcast->id, 'success'))->back('a'));
    }

    public function broadcastTest(Ctx $ctx): void
    {
        $this->can($ctx, 'marketing.edit');
        /** @var Admin $admin */
        $admin = $ctx->admin();
        $ctx->toast(app(BroadcastService::class)->test($this->scoped($ctx, Broadcast::query())->findOrFail($ctx->arg(0)), $admin));
    }

    public function broadcastSend(Ctx $ctx): void
    {
        $this->can($ctx, 'marketing.edit');
        $message = app(BroadcastService::class)->start($this->scoped($ctx, Broadcast::query())->findOrFail($ctx->arg(0)));
        $ctx->show(Screen::make('✅ '.$message)->back('a'));
    }

    private function can(Ctx $ctx, string $permission): void
    {
        if (! $ctx->adminCan($permission)) {
            throw new ShopException(bt('admin.not_allowed'));
        }
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function scoped(Ctx $ctx, Builder $query): Builder
    {
        $bots = $ctx->admin()?->bot_ids;

        return empty($bots) ? $query : $query->whereIn('bot_id', array_map('intval', $bots));
    }
}
