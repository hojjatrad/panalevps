<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Services\System\UpdateProgress;
use App\Services\System\UpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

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
        $file = $this->option('file');
        $progress = app(UpdateProgress::class);
        try {
            if (is_string($file) && $file !== '') {
                try {
                    $done = $updates->installFromFile($file);
                } finally {
                    @unlink($file);
                }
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
        } catch (Throwable $e) {
            // خطاهای پیش از شروع نصب (مثلاً بررسی نسخه) هم در وضعیت ثبت شوند، وگرنه صفحه منتظر می‌ماند
            $progress->fail(Str::limit($e->getMessage(), 300));
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("از نسخه {$done->from_version} به {$done->to_version} به‌روز شد.");

        return self::SUCCESS;
    }
}
