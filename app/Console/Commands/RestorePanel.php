<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Services\System\BackupService;
use Illuminate\Console\Command;

/** برگرداندن بکاپ؛ برای جابه‌جایی از هاست به سرور یا برعکس هم همین دستور کافی است. */
final class RestorePanel extends Command
{
    protected $signature = 'panel:restore {file : مسیر فایل ZIP بکاپ} {--password= : رمز فایل، یا BACKUP_PASSWORD}';

    protected $description = 'برگرداندن بکاپ (همه داده‌های فعلی جایگزین می‌شود)';

    public function handle(BackupService $backups): int
    {
        $password = $this->option('password');
        $password = is_string($password) && $password !== '' ? $password : (string) (getenv('BACKUP_PASSWORD') ?: '');
        $argument = $this->argument('file');
        $file = is_string($argument) ? $argument : '';
        try {
            $info = $backups->inspect($file, $password);
            $this->line('بکاپ نسخه '.($info['version'] ?? '؟').'، '.($info['created_at'] ?? ''));
            $backups->restore($file, $password);
        } catch (ShopException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('بکاپ برگشت. آدرس سایت و وب‌هوک ربات‌ها را با panel:webhooks بررسی کنید.');

        return self::SUCCESS;
    }
}
