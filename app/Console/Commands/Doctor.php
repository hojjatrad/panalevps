<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Environment\Environment;
use App\Core\Modules\ModuleManager;
use App\Payments\GatewayRegistry;
use App\Services\System\HealthService;
use App\Services\System\Installer;
use App\Vpn\PanelRegistry;
use Illuminate\Console\Command;

/** بررسی سلامت از خط فرمان؛ در ساخت بسته نصب، منوی سرور و هنگام پشتیبانی استفاده می‌شود. */
final class Doctor extends Command
{
    protected $signature = 'panel:doctor {--package : فقط درستی خود بسته بررسی شود}';

    protected $description = 'بررسی پیش‌نیازها، ماژول‌ها، صف، کران و وب‌هوک';

    public function handle(ModuleManager $modules, GatewayRegistry $gateways, PanelRegistry $panels): int
    {
        $bad = 0;
        foreach ($modules->failures as $id => $message) {
            $this->error("ماژول {$id}: {$message}");
            $bad++;
        }
        $this->info(count($modules->enabled()).' ماژول روشن، '.count($gateways->all()).' درگاه پرداخت و '.count($panels->all()).' نوع پنل VPN');
        if ($this->option('package')) {
            // هر کلاسی که ماژول معرفی کرده باید واقعاً در بسته باشد
            foreach ($modules->all() as $manifest) {
                foreach ([...$manifest->gateways, ...$manifest->panels] as $class) {
                    if (! class_exists($class)) {
                        $this->error("کلاس {$class} در بسته نیست.");
                        $bad++;
                    }
                }
            }

            return $bad === 0 ? self::SUCCESS : self::FAILURE;
        }
        $rows = Environment::requirements();
        if (Installer::installed()) {
            $rows = [...$rows, ...app(HealthService::class)->checks()];
        }
        foreach ($rows as $row) {
            $mark = match ($row['status']) {
                'ok' => '<info>✔</info>', 'warning', 'warn' => '<comment>!</comment>', default => '<error>✘</error>',
            };
            $this->line("{$mark} {$row['label']}: {$row['value']}".($row['status'] !== 'ok' && $row['hint'] !== '' ? "\n    ".$row['hint'] : ''));
            $bad += in_array($row['status'], ['error', 'fail'], true) ? 1 : 0;
        }

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }
}
