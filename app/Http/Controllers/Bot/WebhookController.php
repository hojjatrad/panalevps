<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bot;

use App\Jobs\ProcessUpdate;
use App\Models\Bot;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/** دریافت آپدیت از تلگرام. پاسخ بلافاصله بسته می‌شود تا تلگرام منتظر نماند و آپدیت را تکرار نکند. */
final class WebhookController
{
    public function __invoke(Request $request, string $uuid): Response
    {
        $bot = Bot::query()->where('uuid', $uuid)->first();
        // پاسخ ربات ناموجود و توکن اشتباه یکی است تا آدرس ربات‌ها قابل حدس زدن نباشد
        if ($bot === null || ! hash_equals($bot->webhook_secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            return response('', 404);
        }
        $update = $request->json()->all();
        $id = (int) ($update['update_id'] ?? 0);
        if ($id < 1 || ! Cache::add("tg-update:{$bot->id}:{$id}", 1, 3600)) {
            return response('', 200);
        }
        config('platform.telegram.processing') === 'queue'
            ? ProcessUpdate::dispatch($bot->id, $update)->onQueue('telegram')
            : ProcessUpdate::dispatchAfterResponse($bot->id, $update);

        return response('', 200);
    }
}
