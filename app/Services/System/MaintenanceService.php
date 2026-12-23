<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\OrderStatus;
use App\Enums\ServiceStatus;
use App\Jobs\FulfilOrder;
use App\Jobs\SendBroadcast;
use App\Models\ActivityLog;
use App\Models\AppLoginLog;
use App\Models\BankSms;
use App\Models\Broadcast;
use App\Models\Order;
use App\Models\Service;
use App\Models\WebhookDelivery;
use App\Services\Marketing\BroadcastService;
use App\Services\Vpn\ServiceManager;
use App\Vpn\PanelException;
use Illuminate\Support\Facades\File;

/** کارهای نگهداری: ادامه کارهای نیمه‌تمام و پاک‌سازی داده‌های قدیمی. */
final class MaintenanceService
{
    public function __construct(private readonly ServiceManager $services, private readonly BroadcastService $broadcasts) {}

    /** سفارشی که کارگر صف وسط آن کشته شده (مثلاً محدودیت زمان هاست) دوباره به صف می‌رود. ساخت سرویس تکرارپذیر است. */
    public function recoverOrders(): int
    {
        $stuck = Order::query()->whereIn('status', [OrderStatus::Paid, OrderStatus::Processing])->where('updated_at', '<', now()->subMinutes(10))->where('paid_at', '>', now()->subDays(3))->limit(50)->pluck('id');
        foreach ($stuck as $id) {
            FulfilOrder::dispatch((int) $id);
        }

        return $stuck->count();
    }

    public function broadcasts(): int
    {
        $count = 0;
        foreach (Broadcast::query()->where('status', 'scheduled')->where('scheduled_at', '<=', now())->get() as $broadcast) {
            $this->broadcasts->start($broadcast);
            $count++;
        }
        // ارسالی که به‌خاطر محدودیت زمان یا خاموش شدن سرور نیمه‌کاره مانده، از همان کاربر ادامه پیدا می‌کند
        foreach (Broadcast::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(3))->pluck('id') as $id) {
            SendBroadcast::dispatch((int) $id);
            $count++;
        }

        return $count;
    }

    public function cleanup(): int
    {
        $deleted = $this->expiredServices();
        ActivityLog::query()->where('created_at', '<', now()->subDays(180))->limit(20000)->delete();
        AppLoginLog::query()->where('created_at', '<', now()->subDays(90))->limit(20000)->delete();
        BankSms::query()->where('created_at', '<', now()->subDays(90))->limit(20000)->delete();
        WebhookDelivery::query()->where('created_at', '<', now()->subDays(14))->limit(20000)->delete();
        foreach (glob(storage_path('app/tmp/*')) ?: [] as $path) {
            if (filemtime($path) < time() - 86400) {
                is_dir($path) ? File::deleteDirectory($path) : File::delete($path);
            }
        }

        return $deleted;
    }

    /** سرویسی که مدت‌ها پیش تمام شده، طبق تنظیم هر ربات از پنل VPN پاک می‌شود تا سرور سبک بماند. */
    private function expiredServices(): int
    {
        $deleted = 0;
        foreach (Service::query()->with('server', 'user', 'product')->whereIn('status', [ServiceStatus::Expired, ServiceStatus::Limited])->where('updated_at', '<', now()->subDay())->lazyById(100) as $service) {
            $days = (int) setting('services.delete_after', 0, $service->bot_id);
            $since = $service->status === ServiceStatus::Expired ? $service->expires_at : $service->updated_at;
            if ($days < 1 || $since === null || $since->gt(now()->subDays($days))) {
                continue;
            }
            try {
                $this->services->delete($service);
                $deleted++;
            } catch (PanelException $e) {
                report($e); // سرور شاید موقتاً قطع باشد؛ فردا دوباره امتحان می‌شود
            }
        }

        return $deleted;
    }
}
