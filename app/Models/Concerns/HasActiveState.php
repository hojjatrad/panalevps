<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** کلید فعال/غیرفعال به‌همراه زمان‌بندی خودکار (active_from و active_until). */
trait HasActiveState
{
    /** @param Builder<static> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where($this->qualifyColumn('is_active'), true);
        if ($this->hasSchedule()) {
            $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('active_from'))->orWhere($this->qualifyColumn('active_from'), '<=', now()))
                ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('active_until'))->orWhere($this->qualifyColumn('active_until'), '>', now()));
        }
    }

    public function isLive(): bool
    {
        if (! $this->getAttribute('is_active')) {
            return false;
        }

        return ! $this->hasSchedule() || (($this->getAttribute('active_from') === null || $this->getAttribute('active_from')->isPast())
            && ($this->getAttribute('active_until') === null || $this->getAttribute('active_until')->isFuture()));
    }

    public function hasSchedule(): bool
    {
        return isset($this->casts()['active_from']);
    }
}
