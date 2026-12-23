<?php

declare(strict_types=1);

namespace App\Services\Bots;

use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Reseller;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Pipeline\MenuService;

/** ثبت ربات با توکن و مدیریت وب‌هوک آن. */
final class BotManager
{
    /** فقط همین آپدیت‌ها خواسته می‌شوند تا بار اضافه نیاید. */
    private const UPDATES = ['message', 'callback_query', 'pre_checkout_query', 'my_chat_member'];

    /** @return array{id:int,username:string,name:string} */
    public function inspect(string $token): array
    {
        $token = trim($token);
        if (preg_match('/^\d{6,12}:[A-Za-z0-9_-]{30,50}$/', $token) !== 1) {
            throw new ShopException('شکل توکن درست نیست. توکن را کامل از @BotFather کپی کنید.');
        }
        try {
            $me = (array) TelegramClient::token($token)->call('getMe');
        } catch (TelegramException $e) {
            throw new ShopException($e->getCode() === 401 || $e->getCode() === 404 ? 'تلگرام این توکن را قبول نکرد. شاید توکن عوض یا باطل شده باشد.' : 'اتصال به تلگرام برقرار نشد: '.$e->getMessage());
        }

        return ['id' => (int) $me['id'], 'username' => (string) ($me['username'] ?? ''), 'name' => (string) ($me['first_name'] ?? '')];
    }

    /** @param array<string,mixed> $attributes */
    public function register(string $token, string $type = 'main', ?Reseller $reseller = null, array $attributes = []): Bot
    {
        $token = trim($token);
        $me = $this->inspect($token);
        $existing = Bot::query()->withTrashed()->where('telegram_id', $me['id'])->first();
        if ($existing !== null && ($existing->type !== $type || $existing->reseller_id !== $reseller?->id)) {
            throw new ShopException('این ربات قبلاً در سیستم ثبت شده است.');
        }
        $bot = $existing ?? new Bot(['type' => $type, 'reseller_id' => $reseller?->id, 'name' => $me['name']]);
        $bot->fill([...$attributes, 'token' => $token, 'telegram_id' => $me['id'], 'username' => $me['username'], 'is_active' => true]);
        $bot->trashed() ? $bot->restore() : $bot->save();

        return $bot->refresh();
    }

    public function setWebhook(Bot $bot): void
    {
        $url = $this->webhookUrl($bot);
        if (! str_starts_with($url, 'https://')) {
            throw new ShopException('تلگرام فقط آدرس HTTPS را برای وب‌هوک قبول می‌کند. اول SSL دامنه را فعال کنید.');
        }
        $tg = TelegramClient::for($bot);
        try {
            $tg->call('setWebhook', ['url' => $url, 'secret_token' => $bot->webhook_secret, 'allowed_updates' => self::UPDATES, 'max_connections' => 40, 'drop_pending_updates' => false]);
        } catch (TelegramException $e) {
            throw new ShopException('ثبت وب‌هوک ناموفق بود: '.$e->getMessage());
        }
        $bot->forceFill(['webhook_set_at' => now()])->saveQuietly();
        $this->publishCommands($bot);
        $this->publishMiniApp($bot);
    }

    /** دکمه مینی‌اپ کنار کادر پیام؛ با خاموش شدن مینی‌اپ، فهرست دستورها جای آن را می‌گیرد. */
    public function publishMiniApp(Bot $bot): void
    {
        $text = trim((string) setting('mini.button', '', $bot->id)) ?: 'پنل من';
        $url = MenuService::miniAppUrl($bot->id);
        $show = setting('mini.enabled', true, $bot->id) && setting('mini.menu', true, $bot->id) && str_starts_with($url, 'https://');
        try {
            TelegramClient::for($bot)->call('setChatMenuButton', ['menu_button' => $show ? ['type' => 'web_app', 'text' => $text, 'web_app' => ['url' => $url]] : ['type' => 'commands']]);
        } catch (TelegramException $e) {
            report($e); // ربات بدون این دکمه هم کامل کار می‌کند
        }
    }

    public function removeWebhook(Bot $bot): void
    {
        try {
            TelegramClient::for($bot)->call('deleteWebhook');
        } catch (TelegramException $e) {
            report($e); // توکن شاید دیگر معتبر نباشد؛ نباید جلوی حذف ربات را بگیرد
        }
        $bot->forceFill(['webhook_set_at' => null])->saveQuietly();
    }

    /** @return array{url:string,ok:bool,pending:int,error:?string,error_at:?int} */
    public function webhookInfo(Bot $bot): array
    {
        $info = (array) TelegramClient::for($bot)->call('getWebhookInfo');

        return ['url' => (string) ($info['url'] ?? ''), 'ok' => ($info['url'] ?? '') === $this->webhookUrl($bot), 'pending' => (int) ($info['pending_update_count'] ?? 0), 'error' => $info['last_error_message'] ?? null, 'error_at' => $info['last_error_date'] ?? null];
    }

    public function webhookUrl(Bot $bot): string
    {
        return route('bot.webhook', ['uuid' => $bot->uuid]);
    }

    private function publishCommands(Bot $bot): void
    {
        try {
            TelegramClient::for($bot)->call('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'منوی اصلی'], ['command' => 'services', 'description' => 'سرویس‌های من'], ['command' => 'wallet', 'description' => 'کیف پول'], ['command' => 'support', 'description' => 'پشتیبانی']]]);
        } catch (TelegramException $e) {
            report($e); // فهرست دستورها ضروری نیست
        }
    }
}
