<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\Integrations\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /** فاصله تلاش‌ها به ثانیه */
    private const BACKOFF = [30, 300, 1800, 7200];

    public int $timeout = 30;

    public int $tries = 1;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(WebhookDispatcher $dispatcher): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
        if ($delivery === null || $delivery->endpoint === null || ! $delivery->endpoint->is_active || $delivery->delivered_at !== null) {
            return;
        }
        if (! $dispatcher->deliver($delivery) && isset(self::BACKOFF[$delivery->attempts - 1]) && config('queue.default') !== 'sync') {
            self::dispatch($this->deliveryId)->delay(now()->addSeconds(self::BACKOFF[$delivery->attempts - 1]));
        }
    }
}
