<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Hooks\Hooks;
use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\Service;
use App\Services\Vpn\ServiceManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** انتقال گروهی کاربران بین دو سرور، حتی با نوع پنل متفاوت. هر بار یک دسته کوچک منتقل می‌شود تا روی هاست هم کامل شود. */
final class MigrateServer implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public function __construct(public readonly int $from, public readonly int $to, public readonly int $cursor = 0, public readonly int $done = 0, public readonly int $failed = 0) {}

    public function handle(ServiceManager $manager, Hooks $hooks): void
    {
        $source = Server::query()->find($this->from);
        $target = Server::query()->active()->find($this->to);
        $lock = Cache::lock("migrate-server:{$this->from}", 150);
        if ($source === null || $target === null || ! $lock->get()) {
            return;
        }
        [$cursor, $done, $failed] = [$this->cursor, $this->done, $this->failed];
        $deadline = microtime(true) + 45;
        try {
            $services = Service::query()->with('user', 'product', 'server')->where('server_id', $source->id)->where('id', '>', $cursor)->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold, ServiceStatus::Disabled, ServiceStatus::Limited])->orderBy('id')->limit(50)->get();
            foreach ($services as $service) {
                if (microtime(true) > $deadline) {
                    break;
                }
                $cursor = $service->id;
                try {
                    $manager->migrate($service, $target);
                    $done++;
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                }
            }
        } finally {
            $lock->release();
        }
        if ($services->isEmpty()) {
            $hooks->fire('server.migrated', $source, $target, $done, $failed);

            return;
        }
        self::dispatch($this->from, $this->to, $cursor, $done, $failed);
    }
}
