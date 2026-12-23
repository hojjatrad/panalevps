<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Services\Bots\BotManager;
use Illuminate\Console\Command;

final class RegisterWebhooks extends Command
{
    protected $signature = 'panel:webhooks';

    protected $description = 'ثبت دوباره وب‌هوک همه ربات‌های فعال؛ بعد از عوض شدن دامنه یا SSL';

    public function handle(BotManager $bots): int
    {
        $failed = 0;
        foreach (Bot::query()->where('is_active', true)->orderBy('id')->get() as $bot) {
            try {
                $bots->setWebhook($bot);
                $this->info('✔ @'.$bot->username);
            } catch (ShopException $e) {
                $failed++;
                $this->error('✘ @'.$bot->username.': '.$e->getMessage());
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
