<?php

declare(strict_types=1);

namespace App\Telegram\Pipeline;

use App\Core\Support\Fa;
use App\Services\Security\Membership;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\Facades\Cache;

/** شرط‌های ورود به ربات. خروجی null یعنی آزاد، Screen یعنی نمایش این صفحه و true یعنی همین آپدیت مصرف شده است. */
final class Gatekeeper
{
    private const FRUITS = ['🍎' => 'سیب', '🍌' => 'موز', '🍇' => 'انگور', '🍉' => 'هندوانه', '🍓' => 'توت‌فرنگی', '🍋' => 'لیمو', '🥕' => 'هویج', '🍒' => 'گیلاس'];

    private bool $justPassed = false;

    public function __construct(private readonly Membership $membership) {}

    public function check(Ctx $ctx): Screen|bool|null
    {
        $user = $ctx->user;
        if (! $user->is_active) {
            return Screen::make(bt('gate.blocked', ['reason' => $user->block_reason ?: bt('gate.no_reason')]));
        }
        if (! $ctx->bot->is_active || setting('general.maintenance', false)) {
            if ($ctx->admin() === null) {
                return Screen::make(bt('gate.maintenance'));
            }
        }
        // پرداخت ستاره پس از پرداخت کاربر نباید پشت هیچ دروازه‌ای بماند
        if (isset($ctx->update['pre_checkout_query']) || isset($ctx->update['message']['successful_payment'])) {
            return null;
        }

        $this->justPassed = false;

        return $this->captcha($ctx) ?? $this->channels($ctx) ?? $this->phone($ctx) ?? ($this->justPassed ? true : null);
    }

    /** همین آپدیت آخرین دروازه را باز کرد و هنوز صفحه‌ای نشان داده نشده است. */
    public function justPassed(): bool
    {
        return $this->justPassed;
    }

    private function captcha(Ctx $ctx): ?Screen
    {
        if ($ctx->user->captcha_passed_at !== null || ! setting('bot.captcha', false) || $ctx->admin() !== null) {
            return null;
        }
        $key = "captcha:{$ctx->user->id}";
        $data = (string) ($ctx->update['callback_query']['data'] ?? '');
        $expected = (string) Cache::get($key);
        if (str_starts_with($data, 'captcha:') && $expected !== '') {
            Cache::forget($key);
            if (hash_equals($expected, substr($data, 8))) {
                $ctx->user->forceFill(['captcha_passed_at' => now()])->saveQuietly();
                $ctx->toast(bt('gate.captcha_ok'));
                $this->justPassed = true;

                return null;
            }
            $ctx->toast(bt('gate.captcha_wrong'), true);
        }
        $fruits = array_rand(self::FRUITS, 6);
        shuffle($fruits);
        $answer = $fruits[array_rand($fruits)];
        // کد دکمه‌ها تصادفی است تا ربات‌ها نتوانند جواب را از روی داده دکمه حدس بزنند
        /** @var array<string,string> $codes */
        $codes = [];
        foreach ($fruits as $fruit) {
            $codes[$fruit] = bin2hex(random_bytes(6));
        }
        Cache::put($key, $codes[$answer], 600);

        return Screen::make(bt('gate.captcha', ['name' => self::FRUITS[$answer]]))->grid(array_map(fn (string $f): array => Btn::cb($f, 'captcha:'.$codes[$f]), $fruits), 3);
    }

    private function channels(Ctx $ctx): ?Screen
    {
        if (! setting('bot.forced_join', false) || $ctx->admin() !== null) {
            return null;
        }
        $recheck = ($ctx->update['callback_query']['data'] ?? '') === 'join';
        $missing = $this->membership->missing($ctx->user, $recheck);
        if ($missing === []) {
            if ($recheck) {
                $ctx->toast(bt('gate.join_ok'));
                $this->justPassed = true;
            }

            return null;
        }
        if ($recheck) {
            $ctx->toast(bt('gate.join_missing'), true);
        }
        $screen = Screen::make(bt('gate.join', ['count' => Fa::digits(count($missing))]));
        foreach ($missing as $channel) {
            $screen->row(Btn::url('📢 '.$channel->title, Membership::link($channel)));
        }

        return $screen->row(Btn::cb(bt('gate.join_check'), 'join', 'success'));
    }

    private function phone(Ctx $ctx): Screen|bool|null
    {
        if (! setting('bot.phone_required', false) || $ctx->user->phone_verified_at !== null || $ctx->admin() !== null) {
            return null;
        }
        if (isset($ctx->update['message']['contact'])) {
            if (! $this->savePhone($ctx)) {
                return true;
            }
            $this->justPassed = true;

            return null;
        }

        return $this->phoneScreen('gate.phone');
    }

    public function phoneScreen(string $text): Screen
    {
        return Screen::make(bt($text))->markup(['keyboard' => [[['text' => bt('gate.phone_button'), 'request_contact' => true]]], 'resize_keyboard' => true, 'one_time_keyboard' => true]);
    }

    /** فقط شماره خود کاربر پذیرفته می‌شود، نه مخاطبی که فوروارد شده است. */
    public function savePhone(Ctx $ctx): bool
    {
        $contact = $ctx->update['message']['contact'] ?? [];
        if ((int) ($contact['user_id'] ?? 0) !== $ctx->user->telegram_id) {
            $ctx->say(bt('gate.phone_other'));

            return false;
        }
        $phone = '+'.ltrim((string) preg_replace('/\D/', '', Fa::en((string) $contact['phone_number'])), '0');
        if (setting('bot.phone_iran_only', false) && preg_match('/^\+989\d{9}$/', $phone) !== 1) {
            $ctx->say(bt('gate.phone_iran'));

            return false;
        }
        $ctx->user->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();
        $ctx->say(Screen::make(bt('gate.phone_ok'))->markup(['remove_keyboard' => true]));

        return true;
    }
}
