<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Bot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToBot
{
    /**
     * رباتی که در سطل زباله است هم دیده می‌شود تا پرداخت و سرویس‌های قبلی آن بی‌صاحب نمانند.
     *
     * @return BelongsTo<Bot, $this>
     */
    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class)->withTrashed();
    }

    /**
     * موارد مخصوص این ربات به‌همراه موارد مشترک (bot_id خالی).
     *
     * @param  Builder<static>  $query
     */
    public function scopeForBot(Builder $query, int $botId): void
    {
        $column = $this->qualifyColumn('bot_id');
        $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $botId));
    }
}
