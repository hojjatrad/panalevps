<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Environment\Environment;
use App\Exceptions\ShopException;
use App\Services\System\Installer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/** نصب از خط فرمان؛ اسکریپت VPS و داکر از همین استفاده می‌کنند. رمزها از متغیر محیطی هم خوانده می‌شوند تا در فهرست پردازه‌ها دیده نشوند. */
final class InstallPanel extends Command
{
    protected $signature = 'panel:install
        {--url= : آدرس کامل سایت با https} {--brand= : نام فروشگاه} {--panel-path=panel : مسیر ورود پنل} {--proxied : سایت پشت Cloudflare یا پروکسی است}
        {--db-host=127.0.0.1} {--db-port=3306} {--db-name=} {--db-user=} {--db-pass= : یا INSTALL_DB_PASSWORD}
        {--admin= : نام کاربری مدیر کل} {--password= : یا INSTALL_ADMIN_PASSWORD؛ خالی یعنی رمز تصادفی} {--name=مدیر کل} {--telegram= : آیدی عددی تلگرام مدیر}
        {--token= : توکن ربات، یا INSTALL_BOT_TOKEN} {--api-base= : آدرس Local Bot API} {--proxy= : پروکسی اتصال به تلگرام}
        {--worker=cron : cron یا supervisor} {--fresh : پاک کردن جدول‌های قبلی}';

    protected $description = 'نصب کامل سیستم از خط فرمان';

    public function handle(Installer $installer): int
    {
        if (Installer::installed() && ! $this->option('fresh')) {
            $this->error('سیستم قبلاً نصب شده است. برای نصب دوباره گزینه --fresh را بزنید (همه داده‌ها پاک می‌شود).');

            return self::FAILURE;
        }
        $bad = array_filter(Environment::requirements(), fn (array $r): bool => $r['status'] === 'error');
        if ($bad !== []) {
            foreach ($bad as $row) {
                $this->error($row['label'].': '.$row['value'].' — '.$row['hint']);
            }

            return self::FAILURE;
        }
        $ask = function (string $option, string $label, string $default = ''): string {
            $given = $this->given($option);

            return $given !== '' ? $given : ($this->input->isInteractive() ? text($label, default: $default, required: true) : $default);
        };
        $secret = fn (string $option, string $env): string => $this->given($option) ?: (string) (getenv($env) ?: '');
        $adminPassword = $secret('password', 'INSTALL_ADMIN_PASSWORD');
        $generated = $adminPassword === '';
        $adminPassword = $generated ? Str::password(16, symbols: false) : $adminPassword;
        $brand = $ask('brand', 'نام فروشگاه', 'فروشگاه من');
        try {
            $input = [
                'url' => $ask('url', 'آدرس سایت (https://shop.example.com)'), 'brand' => $brand, 'panel_path' => (string) $this->option('panel-path'), 'proxied' => (bool) $this->option('proxied'), 'worker' => (string) $this->option('worker'), 'api_base' => (string) $this->option('api-base'), 'proxy' => (string) $this->option('proxy'),
                'db' => ['host' => (string) $this->option('db-host'), 'port' => (int) $this->option('db-port'), 'database' => $ask('db-name', 'نام دیتابیس'), 'username' => $ask('db-user', 'کاربر دیتابیس'), 'password' => $secret('db-pass', 'INSTALL_DB_PASSWORD') ?: ($this->input->isInteractive() ? password('رمز دیتابیس') : '')],
                'fresh' => (bool) $this->option('fresh'), 'email' => $ask('admin', 'نام کاربری مدیر', 'admin'), 'password' => $adminPassword, 'name' => (string) $this->option('name'), 'telegram_id' => (string) $this->option('telegram'), 'token' => $secret('token', 'INSTALL_BOT_TOKEN'),
            ];
            foreach (Installer::STEPS as $step => $label) {
                do {
                    $result = $installer->run($step, $input);
                    $input['fresh'] = false;
                } while (! empty($result['again']));
                empty($result['warning']) ? $this->info('✔ '.$label.': '.$result['message']) : $this->warn('! '.$label.': '.$result['message']);
            }
        } catch (ShopException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->newLine();
        $this->line('پنل: '.$result['panel']);
        $this->line('نام کاربری: '.$input['email']);
        $generated && $this->line('رمز: '.$adminPassword);
        $this->option('worker') === 'cron' && $this->line('کران‌جاب: '.$result['cron']);

        return self::SUCCESS;
    }

    private function given(string $option): string
    {
        $value = $this->option($option);

        return is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
    }
}
