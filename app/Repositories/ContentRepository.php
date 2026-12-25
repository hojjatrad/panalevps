<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Faq;
use App\Models\Notice;
use App\Models\Tutorial;
use Illuminate\Database\Eloquent\Collection;

/** خواندن آموزش‌ها و سؤالات متداول. */
final class ContentRepository
{
    /** @return list<string> سیستم‌عامل‌هایی که آموزش دارند */
    public function systems(int $botId): array
    {
        return array_values(Tutorial::query()->active()->forBot($botId)->distinct()->pluck('os')->all());
    }

    /** @return Collection<int, Tutorial> */
    public function tutorials(int $botId, ?string $os = null): Collection
    {
        return Tutorial::query()->active()->forBot($botId)->when($os !== null, fn ($q) => $q->where('os', $os))->orderBy('sort')->orderBy('id')->get();
    }

    public function tutorial(int $botId, int $id): ?Tutorial
    {
        return Tutorial::query()->active()->forBot($botId)->find($id);
    }

    /** @return Collection<int, Notice> اطلاعیه‌های نرم‌افزار و مینی‌اپ، تازه‌ترین اول */
    public function notices(int $botId): Collection
    {
        return Notice::query()->active()->forBot($botId)->orderByRaw('coalesce(active_from, created_at) desc')->orderByDesc('id')->limit(30)->get();
    }

    /** @return Collection<int, Faq> */
    public function faqs(int $botId): Collection
    {
        return Faq::query()->active()->forBot($botId)->orderBy('sort')->limit(30)->get();
    }

    public function faq(int $botId, int $id): ?Faq
    {
        return Faq::query()->active()->forBot($botId)->find($id);
    }
}
