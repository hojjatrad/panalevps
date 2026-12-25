<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Core\Hooks\Hooks;
use App\Exceptions\ShopException;
use App\Models\Server;
use App\Vpn\Detect\SmartConnector;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** پایش سلامت سرورها: پینگ، نسخه و قطعی. با ارتقای پنل، قابلیت‌ها خودکار دوباره خوانده می‌شوند. */
final class ServerMonitor
{
    /** یک خطای گذرای شبکه نباید سرور را قطع اعلام کند. */
    private const FAILURES_BEFORE_DOWN = 2;

    /** فاصله خواندن دوباره اینباندها، ثانیه */
    private const STRUCTURE_EVERY = 3600;

    public function __construct(private readonly PanelRegistry $panels, private readonly SmartConnector $connector, private readonly Hooks $hooks, private readonly InboundService $inbounds) {}

    public function check(Server $server): void
    {
        $before = $server->status;
        $started = microtime(true);
        try {
            $stats = $this->panels->for($server)->stats();
            $version = $stats['version'] ?? null;
            $upgraded = $version !== null && $server->driver_version !== null && $version !== $server->driver_version;
            $server->forceFill(['status' => 'up', 'failures' => 0, 'last_error' => null, 'checked_at' => now(), 'ping_ms' => $server->driver === 'manual' ? null : (int) round((microtime(true) - $started) * 1000), 'driver_version' => $version ?? $server->driver_version])->saveQuietly();
            if ($upgraded) {
                $this->redetect($server);
            } elseif ($server->driver !== 'manual' && Cache::add('inbounds:'.$server->id, 1, self::STRUCTURE_EVERY)) {
                $this->inbounds->refresh($server); // اینباندی که مدیر روی پنل ساخته یا خاموش کرده، ساعتی یک بار خودش می‌آید
            }
        } catch (Throwable $e) {
            $failures = $server->failures + 1;
            $server->forceFill(['failures' => min(65000, $failures), 'last_error' => Str::limit($e->getMessage(), 480), 'checked_at' => now(), 'status' => $failures >= self::FAILURES_BEFORE_DOWN ? 'down' : $before])->saveQuietly();
            $e instanceof PanelException || report($e);
        }
        if ($before !== $server->status) {
            $this->hooks->fire('server.status', $server, $before);
        }
    }

    public function checkAll(): int
    {
        $down = 0;
        foreach (Server::query()->active()->orderBy('checked_at')->get() as $server) {
            $this->check($server);
            $down += $server->status === 'down' ? 1 : 0;
        }

        return $down;
    }

    /** تشخیص دوباره پس از ارتقای پنل؛ نوع پنل ثابت می‌ماند و نسخه، ساختار و قابلیت‌ها تازه می‌شوند. */
    public function redetect(Server $server): void
    {
        $result = $this->connector->connect([...($server->credentials ?? []), 'url' => $server->base_url, 'driver' => $server->driver, 'insecure_tls' => (bool) $server->option('insecure_tls')]);
        if (! $result['ok']) {
            throw new ShopException(trim($result['message'].' '.($result['hint'] ?? '')));
        }
        $server->forceFill(['capabilities' => $result['capabilities'], 'structure' => $result['structure'], 'driver_version' => $result['version'] ?? $server->driver_version, 'status' => 'up', 'failures' => 0, 'last_error' => null, 'checked_at' => now()])->save();
        $this->inbounds->sync($server);
    }
}
