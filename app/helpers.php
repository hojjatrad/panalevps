<?php

declare(strict_types=1);

use App\Core\Settings\Settings;
use App\Telegram\Support\BotText;

if (! function_exists('setting')) {
    function setting(string $key, mixed $default = null, ?int $botId = null): mixed
    {
        return app(Settings::class)->get($key, $default, $botId);
    }
}

if (! function_exists('bt')) {
    /**
     * متن ربات با متغیر؛ مقدار متغیرها برای HTML تلگرام امن می‌شود.
     *
     * @param  array<string,mixed>  $vars
     */
    function bt(string $key, array $vars = []): string
    {
        return app(BotText::class)->get($key, $vars);
    }
}
