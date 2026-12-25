<?php

declare(strict_types=1);

namespace App\Telegram\Pipeline;

use App\Core\Hooks\Hooks;
use App\Models\Bot;
use App\Models\TrackingLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/** ساخت یا به‌روزرسانی کاربر از داده تلگرام، همراه معرف و لینک تبلیغ. */
final class UserRegistrar
{
    public function __construct(private readonly Hooks $hooks) {}

    /** @param array<string,mixed> $from */
    public function resolve(Bot $bot, array $from, string $payload = '', bool $create = true): User
    {
        $user = User::query()->withTrashed()->where('bot_id', $bot->id)->where('telegram_id', (int) $from['id'])->first();
        if ($user === null) {
            return $create ? $this->create($bot, $from, $payload) : $this->guest($bot, $from);
        }
        if ($user->trashed()) {
            $user->restore(); // حذف‌شده‌ها با استارت دوباره برمی‌گردند؛ برای جلوگیری از ورود باید مسدود شوند
        }
        $values = ['username' => $from['username'] ?? null, 'first_name' => Str::limit((string) ($from['first_name'] ?? ''), 110, ''), 'last_name' => isset($from['last_name']) ? Str::limit((string) $from['last_name'], 110, '') : null];
        if ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinutes(5)) || $user->has_blocked_bot || $user->username !== $values['username']) {
            $user->forceFill([...$values, 'last_seen_at' => now(), 'has_blocked_bot' => false])->saveQuietly();
        }

        return $user->setRelation('bot', $bot);
    }

    /**
     * کاربر ربات را بلاک یا دوباره فعال کرده است.
     *
     * @param  array<string,mixed>  $event
     */
    public function membership(Bot $bot, array $event): void
    {
        if (($event['chat']['type'] ?? '') === 'private') {
            User::query()->where('bot_id', $bot->id)->where('telegram_id', (int) $event['chat']['id'])->toBase()->update(['has_blocked_bot' => ($event['new_chat_member']['status'] ?? '') === 'kicked']);
        }
    }

    /** @param array<string,mixed> $from */
    private function create(Bot $bot, array $from, string $payload): User
    {
        [$referrer, $link] = $this->origin($bot, $payload);
        try {
            $user = User::query()->create([
                'bot_id' => $bot->id, 'telegram_id' => (int) $from['id'], 'username' => $from['username'] ?? null, 'first_name' => Str::limit((string) ($from['first_name'] ?? ''), 110, ''), 'last_name' => isset($from['last_name']) ? Str::limit((string) $from['last_name'], 110, '') : null,
                'locale' => $bot->locale, 'referrer_id' => $referrer?->id, 'tracking_link_id' => $link?->id, 'last_seen_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return User::query()->where('bot_id', $bot->id)->where('telegram_id', (int) $from['id'])->firstOrFail()->setRelation('bot', $bot);
        }
        $link?->increment('joins');
        $user->setRelation('bot', $bot);
        $this->hooks->fire('user.registered', $user);

        return $user;
    }

    /**
     * مدیری که هنوز ربات را استارت نکرده ولی در گروه ادمین دکمه می‌زند؛ در دیتابیس ذخیره نمی‌شود.
     *
     * @param  array<string,mixed>  $from
     */
    private function guest(Bot $bot, array $from): User
    {
        $user = new User(['bot_id' => $bot->id, 'telegram_id' => (int) $from['id'], 'first_name' => (string) ($from['first_name'] ?? '')]);

        return $user->setRelation('bot', $bot);
    }

    /** @return array{0:?User,1:?TrackingLink} */
    private function origin(Bot $bot, string $payload): array
    {
        if (str_starts_with($payload, 'ref_')) {
            return [User::query()->where('bot_id', $bot->id)->where('referral_code', substr($payload, 4))->first(), null];
        }
        if (str_starts_with($payload, 'ad_')) {
            $link = TrackingLink::query()->active()->where('bot_id', $bot->id)->where('code', substr($payload, 3))->first();
            $link?->increment('clicks');

            return [null, $link];
        }

        return [null, null];
    }
}
