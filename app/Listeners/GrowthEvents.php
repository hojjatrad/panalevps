<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Marketing\CampaignService;
use App\Services\Marketing\LoyaltyService;
use App\Services\Notify\Notifier;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;

/** امتیاز، کمپین و هشدار موجودی انبار بعد از خرید. */
final class GrowthEvents
{
    public static function register(Hooks $hooks): void
    {
        $hooks->on('order.completed', function (Order $order, array $services): void {
            app(self::class)->completed($order, array_values($services));
        }, 20);
        $hooks->on('order.refunded', function (Order $order): void {
            app(LoyaltyService::class)->reverse($order);
        }, 20);
        $hooks->on('user.registered', function (User $user): void {
            app(CampaignService::class)->welcome($user);
        }, 20);
    }

    public function __construct(private readonly LoyaltyService $loyalty, private readonly CampaignService $campaigns, private readonly Notifier $notify) {}

    /** @param list<Service> $services */
    public function completed(Order $order, array $services): void
    {
        $this->loyalty->reward($order);
        $this->campaigns->afterOrder($order);
        foreach ($services as $service) {
            if ($service->server?->driver === 'manual' && $order->product !== null) {
                $this->stock($order->product, (int) $service->server->option('low_stock', 5));
            }
        }
    }

    private function stock(Product $product, int $limit): void
    {
        $left = StockItem::query()->active()->where('product_id', $product->id)->where('status', 'available')->count();
        if ($left <= $limit) {
            $this->notify->adminsOnce("low-stock:{$product->id}:{$left}", 86400, null, 'system', fn (): Screen => Screen::make(bt('admin.note_low_stock', ['name' => $product->name, 'count' => Fa::digits($left)]))->row(Btn::cb(bt('admin.manage'), 'a.r:stock')));
        }
    }
}
