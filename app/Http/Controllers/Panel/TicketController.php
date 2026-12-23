<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Models\Admin;
use App\Models\CannedReply;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessage;
use App\Services\Support\TicketService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;

/** میز پشتیبانی: فهرست تیکت‌ها کنار گفتگو. */
final class TicketController extends Controller
{
    public function __construct(private readonly TicketService $tickets) {}

    public function index(Request $request, ?int $id = null): Response
    {
        $admin = $this->need('tickets.view');
        $status = (string) $request->query('status', 'pending');
        $search = trim((string) $request->query('search'));
        $list = $this->scope()->with('user', 'department')->withCount('messages')
            ->when($status === 'pending', fn (Builder $q) => $q->whereIn('status', ['open', 'waiting']))->when(in_array($status, ['answered', 'closed'], true), fn (Builder $q) => $q->where('status', $status))
            ->when($request->integer('department'), fn (Builder $q, int $d) => $q->where('department_id', $d))->when($status === 'mine', fn (Builder $q) => $q->where('assigned_to', $admin->id)->where('status', '!=', 'closed'))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('subject', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('id', (int) Fa::en($search))->orWhereHas('user', fn (Builder $u) => $u->where('first_name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('username', $search)->orWhere('telegram_id', (int) Fa::en($search)))))
            ->orderByRaw("case priority when 'high' then 0 when 'normal' then 1 else 2 end")->orderByDesc('last_reply_at')->paginate(30)->withQueryString();

        return Inertia::render('Tickets/Index', [
            'tickets' => array_map(fn (Ticket $t): array => ['id' => $t->id, 'subject' => $t->subject, 'user' => $t->user?->displayName(), 'department' => $t->department?->name, 'status' => $t->status, 'priority' => $t->priority, 'ago' => Fa::ago($t->last_reply_at), 'count' => (int) $t->getAttribute('messages_count')], $list->items()),
            'meta' => ['total' => $list->total(), 'page' => $list->currentPage(), 'pages' => $list->lastPage()],
            'params' => ['status' => $status, 'search' => $search, 'department' => $request->integer('department') ?: null],
            'departments' => TicketDepartment::query()->when(! empty($admin->bot_ids), fn ($q) => $q->where(fn ($q) => $q->whereNull('bot_id')->orWhereIn('bot_id', (array) $admin->bot_ids)))->orderBy('sort')->pluck('name', 'id')->all(),
            'statuses' => Ticket::STATUSES, 'priorities' => Ticket::PRIORITIES,
            'ticket' => $id !== null ? $this->detail($this->find($id)) : null,
            'canned' => $id !== null ? CannedReply::query()->active()->orderBy('sort')->get()->map(fn (CannedReply $c): array => ['id' => $c->id, 'title' => $c->title, 'body' => $c->body, 'department' => $c->department_id])->all() : [],
            'can_reply' => $admin->allowed('tickets.reply'),
        ]);
    }

    /** @return array<string,mixed> */
    private function detail(Ticket $t): array
    {
        $t->load('user.bot', 'department', 'service.server', 'messages');

        return [
            'id' => $t->id, 'subject' => $t->subject, 'status' => $t->status, 'priority' => $t->priority, 'department_id' => $t->department_id, 'department' => $t->department?->name, 'rating' => $t->rating, 'assigned' => $t->assigned_to !== null ? Admin::query()->withTrashed()->whereKey($t->assigned_to)->value('name') : null, 'created' => Jalali::format($t->created_at),
            'user' => ['id' => $t->user_id, 'name' => $t->user?->displayName(), 'telegram_id' => (string) $t->user?->telegram_id, 'bot' => $t->user?->bot?->name, 'balance' => Fa::money((int) $t->user?->balance), 'services' => $t->user?->services()->whereIn('status', ['active', 'on_hold'])->count()],
            'messages' => $t->messages->map(fn (TicketMessage $m): array => ['id' => $m->id, 'sender' => $m->sender, 'name' => $m->sender_name, 'body' => $m->body, 'internal' => $m->is_internal, 'file' => $m->file_id !== null || $m->file_path !== null ? ['type' => $m->file_type, 'url' => route('panel.file.ticket', $m->id)] : null, 'date' => Jalali::format($m->created_at)])->all(),
        ];
    }

    public function reply(Request $request, int $id): RedirectResponse
    {
        $admin = $this->need('tickets.reply');
        $data = $request->validate(['body' => ['nullable', 'required_without:file', 'string', 'max:3500'], 'file' => ['nullable', 'file', 'max:10240'], 'internal' => ['boolean'], 'close' => ['boolean']], [], ['body' => 'متن پاسخ']);
        $ticket = $this->find($id);
        $internal = (bool) ($data['internal'] ?? false);
        $file = $request->file('file');
        // پاسخ آماده می‌تواند {name} داشته باشد
        $this->tickets->adminReply($ticket, $admin, strtr((string) ($data['body'] ?? ''), ['{name}' => (string) $ticket->user?->displayName()]), $file instanceof UploadedFile ? $this->tickets->store($file) : null, $internal);
        if (($data['close'] ?? false) && ! $internal) {
            $this->tickets->close($ticket, 'admin');
        }

        return back()->with('message', $internal ? 'یادداشت داخلی ثبت شد.' : 'پاسخ برای کاربر فرستاده شد.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $admin = $this->need('tickets.reply');
        $data = $request->validate(['priority' => ['nullable', 'in:low,normal,high'], 'department_id' => ['nullable', 'integer', 'exists:ticket_departments,id'], 'assign' => ['nullable', 'boolean'], 'close' => ['nullable', 'boolean']]);
        $ticket = $this->find($id);
        if ($data['close'] ?? false) {
            $this->tickets->close($ticket, 'admin');

            return back()->with('message', 'تیکت بسته شد.');
        }
        $ticket->update(array_filter(['priority' => $data['priority'] ?? null, 'department_id' => $data['department_id'] ?? null, 'assigned_to' => ($data['assign'] ?? false) ? $admin->id : null], fn ($v): bool => $v !== null));

        return back()->with('message', 'ذخیره شد.');
    }

    /** @return Builder<Ticket> */
    private function scope(): Builder
    {
        $bots = $this->admin()->bot_ids;

        return Ticket::query()->when(! empty($bots), fn (Builder $q) => $q->whereIn('bot_id', (array) $bots));
    }

    private function find(int $id): Ticket
    {
        return $this->scope()->with('user.bot')->findOrFail($id);
    }
}
