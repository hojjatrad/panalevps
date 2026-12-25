<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Services\System\BackupService;
use Illuminate\Console\Command;

final class BackupPanel extends Command
{
    protected $signature = 'panel:backup {--password= : رمز فایل، یا BACKUP_PASSWORD} {--path : فقط مسیر فایل چاپ شود}';

    protected $description = 'ساخت بکاپ کامل از دیتابیس، فایل‌ها و کلید برنامه';

    public function handle(BackupService $backups): int
    {
        $password = $this->option('password');
        $password = is_string($password) && $password !== '' ? $password : (string) (getenv('BACKUP_PASSWORD') ?: '');
        try {
            $path = $backups->path($backups->create('manual', $password !== '' ? $password : null));
        } catch (ShopException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->option('path') ? $this->line($path) : $this->info('بکاپ ساخته شد: '.$path);

        return self::SUCCESS;
    }
}
