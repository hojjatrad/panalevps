<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Bot;
use App\Telegram\Pipeline\UpdateProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessUpdate implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    /** @param array<string,mixed> $update */
    public function __construct(public readonly int $botId, public readonly array $update) {}

    public function handle(UpdateProcessor $processor): void
    {
        $bot = Bot::query()->find($this->botId);
        if ($bot !== null) {
            $processor->handle($bot, $this->update);
        }
    }
}
