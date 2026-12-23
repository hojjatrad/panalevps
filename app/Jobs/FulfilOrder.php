<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\Orders\OrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class FulfilOrder implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 0;

    public function __construct(public readonly int $orderId) {}

    public function handle(OrderService $orders): void
    {
        $order = Order::query()->with('user.bot', 'product', 'service')->find($this->orderId);
        if ($order === null) {
            return;
        }
        try {
            $orders->fulfil($order);
        } catch (Throwable $e) {
            report($e);
            $retries = max(1, (int) setting('shop.provision_retries', 3, $order->bot_id));
            if ($order->attempts >= $retries) {
                $orders->fail($order, $e->getMessage());

                return;
            }
            self::dispatch($this->orderId)->delay(now()->addSeconds(20 * $order->attempts));
        }
    }
}
