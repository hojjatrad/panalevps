<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Services\System\EnvFile;
use App\Services\System\Installer;
use Illuminate\Console\Command;

final class ChangeDomain extends Command
{
    protected $signature = 'panel:domain {url : آدرس تازه سایت با https}';

    protected $description = 'عوض کردن آدرس سایت و ثبت دوباره وب‌هوک ربات‌ها';

    public function handle(EnvFile $env, Installer $installer): int
    {
        $argument = $this->argument('url');
        try {
            $url = $installer->url(is_string($argument) ? $argument : '');
            $env->set(['APP_URL' => $url, 'SESSION_SECURE_COOKIE' => str_starts_with($url, 'https://')]);
        } catch (ShopException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $installer->useUrl($url);
        $this->info('آدرس سایت: '.$url);

        return $this->call('panel:webhooks');
    }
}
