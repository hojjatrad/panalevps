<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** خواندن تیکت‌ها. پیام داخلی مدیرها هیچ‌وقت به مشتری داده نمی‌شود. */
final class TicketRepository
{
    /** @return Collection<int, Ticket> */
    public function recent(User $user, int $limit = 10): Collection
    {
        return Ticket::query()->where('user_id', $user->id)->orderByDesc('last_reply_at')->orderByDesc('id')->limit($limit)->get();
    }

    public function own(User $user, int $id): ?Ticket
    {
        return Ticket::query()->where('user_id', $user->id)->find($id)?->setRelation('user', $user);
    }

    public function inBot(int $botId, int $id): ?Ticket
    {
        return Ticket::query()->where('bot_id', $botId)->find($id);
    }

    /** @return Collection<int, TicketMessage> آخرین پیام‌ها، قدیمی به جدید */
    public function messages(Ticket $ticket, int $limit): Collection
    {
        return $ticket->messages()->where('is_internal', false)->orderByDesc('id')->limit($limit)->get()->reverse()->values();
    }

    /** @return Collection<int, TicketDepartment> */
    public function departments(int $botId): Collection
    {
        return TicketDepartment::query()->active()->forBot($botId)->orderBy('sort')->get();
    }
}
