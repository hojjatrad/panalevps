<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Services\System\UpdateService;
use Illuminate\Console\Command;

/** به‌روزرسانی از خط فرمان؛ همان مسیر دکمه پنل: بکاپ، جایگزینی، migration و در صورت خطا برگشت کامل. */
final class UpdatePanel extends Command
{
    protected $signature = 'panel:update {--check : فقط بررسی نسخه تازه} {--beta : نسخه‌های آزمایشی هم دیده شوند} {--file= : نصب از فایل ZIP}';

    protected $description = 'به‌روزرسانی سیستم به آخرین نسخه';

    public function handle(UpdateService $updates): int
    {
        if ($this->option('beta')) {
            config(['platform.update.channel' => 'beta']);
        }
        try {
            $file = $this->option('file');
            if (is_string($file) && $file !== '') {
                $done = $updates->installFromFile($file);
            } else {
                $release = $updates->check(true);
                if ($release['error'] !== null) {
                    throw new ShopException($release['error']);
                }
                if (! $release['available']) {
                    $this->info('آخرین نسخه ('.$release['current'].') نصب است.');

                    return self::SUCCESS;
                }
                $this->line("نسخه {$release['latest']} آماده است (نسخه شما {$release['current']}).\n".$release['notes']);
                if ($this->option('check')) {
                    return self::SUCCESS;
                }
                $done = $updates->install();
            }
        } catch (ShopException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("از نسخه {$done->from_version} به {$done->to_version} به‌روز شد.");

        return self::SUCCESS;
    }
}
