<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Modules\ModuleManager;
use App\Models\Server;
use App\Services\Notify\Notifier;
use App\Services\Notify\ReminderService;
use App\Services\Orders\PaymentService;
use App\Services\Orders\ReservationService;
use App\Services\RateService;
use App\Services\Resellers\ResellerService;
use App\Services\System\BackupService;
use App\Services\System\HealthService;
use App\Services\System\MaintenanceService;
use App\Services\Vpn\RenewalService;
use App\Services\Vpn\ServerMonitor;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Support\Screen;
use App\Vpn\PanelException;
use Illuminate\Console\Command;
use Throwable;

/** اجرای یک کار دوره‌ای. زمان‌بندی در routes/console.php است و هر کار دستی هم قابل اجراست. */
final class RunTask extends Command
{
    protected $signature = 'panel:run {task : pulse، payments، recover، broadcasts، servers، usage، reminders، renew، reservations، rates، tiers، backup یا cleanup}';

    protected $description = 'اجرای یک کار دوره‌ای پنل';

    public function handle(): int
    {
        $task = (string) $this->argument('task');
        try {
            $count = match ($task) {
                'pulse' => $this->pulse(), 'payments' => app(PaymentService::class)->sweep(), 'recover' => app(MaintenanceService::class)->recoverOrders(), 'broadcasts' => app(MaintenanceService::class)->broadcasts(),
                'servers' => app(ServerMonitor::class)->checkAll(), 'usage' => $this->usage(), 'reminders' => app(ReminderService::class)->services() + app(ReminderService::class)->abandoned(), 'renew' => app(RenewalService::class)->run(),
                'reservations' => app(ReservationService::class)->run(), 'rates' => count(app(RateService::class)->refresh()), 'tiers' => app(ResellerService::class)->upgradeTiers(), 'backup' => app(BackupService::class)->scheduled() !== null ? 1 : 0, 'cleanup' => app(MaintenanceService::class)->cleanup() + $this->licenses(),
                default => null,
            };
        } catch (Throwable $e) {
            report($e);
            $this->error($task.': '.$e->getMessage());

            return self::FAILURE;
        }
        if ($count === null) {
            $this->error('کاری با این نام وجود ندارد.');

            return self::INVALID;
        }
        $this->info($task.': '.$count);

        return self::SUCCESS;
    }

    /** ماژول پولی که لایسنسش باطل شده خاموش می‌شود و مدیر خبردار می‌شود. */
    private function licenses(): int
    {
        $off = app(ModuleManager::class)->recheckLicenses();
        if ($off !== []) {
            app(Notifier::class)->admins(null, 'servers', fn (): Screen => Screen::make(bt('admin.license_ended', ['modules' => implode('، ', $off)])));
        }

        return count($off);
    }

    private function pulse(): int
    {
        HealthService::beat('schedule');
        dispatch(static fn () => HealthService::beat('queue'));

        return 1;
    }

    /** یک سرور قطع نباید همگام‌سازی بقیه را متوقف کند. */
    private function usage(): int
    {
        $count = 0;
        foreach (Server::query()->active()->where('driver', '!=', 'manual')->where('status', '!=', 'down')->orderBy('id')->get() as $server) {
            try {
                $count += app(ServiceManager::class)->syncServer($server);
            } catch (PanelException $e) {
                $this->warn($server->name.': '.$e->getMessage());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $count;
    }
}
