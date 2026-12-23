<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Broadcast;
use App\Services\Marketing\BroadcastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** ارسال تکه‌تکه تا در کران یک‌دقیقه‌ای هاست هم جا شود؛ هر تکه، تکه بعدی را در صف می‌گذارد. */
final class SendBroadcast implements ShouldQueue
{
    use Queueable;

    public int $timeout = 110;

    public int $tries = 1;

    public function __construct(public readonly int $broadcastId) {}

    public function handle(BroadcastService $service): void
    {
        $lock = Cache::lock("broadcast:{$this->broadcastId}", 110);
        if (! $lock->get()) {
            return;
        }
        try {
            $broadcast = Broadcast::query()->find($this->broadcastId);
            $finished = $broadcast === null || $broadcast->status !== 'running' || $service->slice($broadcast);
        } finally {
            $lock->release();
        }
        // در صف sync ادامه کار با زمان‌بند است تا درخواست وب معطل نماند
        if (! $finished && config('queue.default') !== 'sync') {
            self::dispatch($this->broadcastId);
        }
    }
}
