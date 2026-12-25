<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessage;
use App\Repositories\TicketRepository;
use App\Services\Support\TicketService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;

/** پشتیبانی: تیکت با دپارتمان، پیوست، پاسخ مدیر از گروه تلگرام و نظرسنجی پایان. */
final class TicketHandler
{
    public function __construct(private readonly TicketService $tickets, private readonly TicketRepository $rows) {}

    public function index(Ctx $ctx): void
    {
        $tickets = $this->rows->recent($ctx->user);
        $screen = Screen::make(bt($tickets->isEmpty() ? 'ticket.none' : 'ticket.list'));
        foreach ($tickets as $t) {
            $screen->row(Btn::cb(['open' => '🟡', 'answered' => '🟢', 'waiting' => '🟠', 'closed' => '⚪️'][$t->status].' #'.Fa::digits($t->id).' '.$t->subject, 'tv:'.$t->id));
        }
        $screen->row(Btn::cb(bt('ticket.new'), 'tn', 'success'));
        $support = ltrim((string) setting('general.support', ''), '@');
        $screen->row($support !== '' ? Btn::url(bt('ticket.direct'), 'https://t.me/'.$support) : null, Btn::cb(bt('help.faq'), 'q'));
        $ctx->show($screen->back());
    }

    public function create(Ctx $ctx): void
    {
        $departments = $this->rows->departments($ctx->bot->id);
        if ($departments->count() > 1) {
            $ctx->show(Screen::make(bt('ticket.departments'))->grid($departments->map(fn (TicketDepartment $d): array => Btn::cb('🗂 '.$d->name, 'td:'.$d->id)))->back('t'));

            return;
        }
        $ctx->args = [(string) ($departments->first()->id ?? 0)];
        $this->department($ctx);
    }

    public function department(Ctx $ctx): void
    {
        $ctx->ask('ticket_new', ['department' => $ctx->arg(0)]);
        $ctx->show(Screen::make(bt('ticket.ask_message'))->back('t'));
    }

    public function createTyped(Ctx $ctx): void
    {
        $ticket = $this->tickets->open($ctx->user, (int) $ctx->stateData('department') ?: null, $ctx->text(), $ctx->media());
        $ctx->clearState();
        $ctx->say(Screen::make(bt('ticket.created', ['id' => Fa::digits($ticket->id)]))->row(Btn::cb(bt('ticket.view'), 'tv:'.$ticket->id), Btn::cb(bt('common.home'), 'menu')));
    }

    public function view(Ctx $ctx): void
    {
        $t = $this->own($ctx, $ctx->arg(0));
        $messages = $this->rows->messages($t, 6);
        $body = $messages->map(fn (TicketMessage $m): string => bt($m->sender === 'admin' ? 'ticket.from_support' : 'ticket.from_user', ['date' => Jalali::format($m->created_at), 'text' => mb_strimwidth((string) $m->body, 0, 600, '…').($m->file_id || $m->file_path ? ' 📎' : '')]))->implode("\n\n");
        $screen = Screen::make(bt('ticket.header', ['id' => Fa::digits($t->id), 'subject' => $t->subject, 'status' => Ticket::STATUSES[$t->status]])."\n\n".$body);
        if ($t->status !== 'closed') {
            $screen->row(Btn::cb(bt('ticket.reply'), 'tr:'.$t->id, 'success'), Btn::cb(bt('ticket.close'), 'tc:'.$t->id));
        } elseif ($t->rating === null) {
            $screen->row(...array_map(fn (int $n): array => Btn::cb(str_repeat('⭐️', $n), "tt:{$t->id}:{$n}"), [1, 2, 3]))->row(...array_map(fn (int $n): array => Btn::cb(str_repeat('⭐️', $n), "tt:{$t->id}:{$n}"), [4, 5]));
        }
        $ctx->show($screen->back('t'));
    }

    public function askReply(Ctx $ctx): void
    {
        $t = $this->own($ctx, $ctx->arg(0));
        $ctx->ask('ticket_reply', ['ticket' => $t->id]);
        $ctx->show(Screen::make(bt('ticket.ask_reply'))->back('tv:'.$t->id));
    }

    public function replyTyped(Ctx $ctx): void
    {
        $t = $this->own($ctx, (int) $ctx->stateData('ticket'));
        $this->tickets->userReply($t, $ctx->user, $ctx->text(), $ctx->media());
        $ctx->clearState();
        $ctx->say(Screen::make(bt('ticket.reply_sent'))->row(Btn::cb(bt('ticket.view'), 'tv:'.$t->id), Btn::cb(bt('common.home'), 'menu')));
    }

    public function close(Ctx $ctx): void
    {
        $t = $this->own($ctx, $ctx->arg(0));
        $this->tickets->close($t, 'user');
        $this->view($ctx);
    }

    public function rate(Ctx $ctx): void
    {
        $t = $this->own($ctx, $ctx->arg(0));
        $this->tickets->rate($t, $ctx->arg(1));
        $ctx->toast(bt('ticket.rated'));
        $this->view($ctx);
    }

    /** مدیر در گروه روی پیام تیکت Reply می‌زند و متن برای کاربر می‌رود. */
    public function groupReply(Ctx $ctx): void
    {
        $replied = $ctx->update['message']['reply_to_message'] ?? null;
        $text = $ctx->text();
        if (! is_array($replied) || $ctx->admin() === null || ! $ctx->adminCan('tickets.reply') || ($text === '' && $ctx->media() === null)) {
            return;
        }
        // شماره تیکت در متن پیام ربات است؛ پیام‌های بعدی همان گفتگو هم شناخته می‌شوند
        if (preg_match('/#T(\d+)/', (string) ($replied['text'] ?? $replied['caption'] ?? ''), $m) !== 1) {
            return;
        }
        $ticket = $this->rows->inBot($ctx->bot->id, (int) $m[1]);
        if ($ticket === null) {
            return;
        }
        $this->tickets->adminReply($ticket, $ctx->admin(), $text, $ctx->media());
        $ctx->attempt('setMessageReaction', ['chat_id' => $ctx->message()['chat']['id'], 'message_id' => $ctx->message()['message_id'], 'reaction' => [['type' => 'emoji', 'emoji' => '👍']]]);
    }

    private function own(Ctx $ctx, int $id): Ticket
    {
        return $this->rows->own($ctx->user, $id) ?? throw new ShopException(bt('ticket.gone'));
    }
}
