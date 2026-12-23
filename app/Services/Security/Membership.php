<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\RequiredChannel;
use App\Models\User;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** بررسی عضویت در کانال‌های اجباری؛ ربات و مینی‌اپ هر دو از همین استفاده می‌کنند. */
final class Membership
{
    /** @return list<RequiredChannel> کانال‌هایی که کاربر هنوز عضوشان نیست */
    public function missing(User $user, bool $fresh = false): array
    {
        return array_values(RequiredChannel::query()->active()->forBot($user->bot_id)->orderBy('sort')->get()->reject(fn (RequiredChannel $c): bool => $this->joined($user, $c, $fresh))->all());
    }

    public static function link(RequiredChannel $channel): string
    {
        return $channel->invite_link ?: 'https://t.me/'.ltrim($channel->chat_id, '@');
    }

    private function joined(User $user, RequiredChannel $channel, bool $fresh): bool
    {
        $key = "member:{$user->bot_id}:{$channel->id}:{$user->telegram_id}";
        if (! $fresh && Cache::get($key)) {
            return true;
        }
        try {
            $member = (array) TelegramClient::for($user->bot)->call('getChatMember', ['chat_id' => $channel->chat_id, 'user_id' => $user->telegram_id]);
        } catch (TelegramException $e) {
            if (str_contains(strtolower($e->getMessage()), 'user not found') || str_contains(strtolower($e->getMessage()), 'participant')) {
                return false;
            }
            // ربات در کانال ادمین نیست؛ نباید همه کاربران به‌خاطر تنظیم اشتباه پشت در بمانند
            Log::warning('forced join check failed', ['channel' => $channel->chat_id, 'error' => $e->getMessage()]);

            return true;
        }
        $joined = in_array($member['status'] ?? '', ['creator', 'administrator', 'member'], true) || (($member['status'] ?? '') === 'restricted' && ! empty($member['is_member']));
        if ($joined) {
            Cache::put($key, 1, 600);
        }

        return $joined;
    }
}
