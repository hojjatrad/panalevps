<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Core\Settings\Settings;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\User;
use App\Telegram\Api\InputFile;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Support\BotText;
use App\Telegram\Support\Screen;
use App\Telegram\Support\Sender;
use Closure;
use Illuminate\Support\Facades\Cache;

/** ارسال پیام خودکار به کاربر و مدیران. شکست ارسال هیچ‌وقت خرید یا پرداخت را متوقف نمی‌کند. */
final class Notifier
{
    /** موضوع اعلان => [عنوان تاپیک، مجوز لازم برای دریافت شخصی] */
    public const TOPICS = [
        'sales' => ['🛒 فروش', 'orders.view'], 'payments' => ['💳 پرداخت‌ها', 'payments.view'], 'receipts' => ['🧾 رسیدها', 'payments.approve'], 'tickets' => ['🎫 تیکت‌ها', 'tickets.view'],
        'resellers' => ['🤝 نمایندگان', 'resellers.view'], 'servers' => ['🖥 سرورها', 'servers.view'], 'system' => ['⚙️ سیستم', 'system.view'],
        'backups' => ['📦 بکاپ‌ها', 'system.view'],
    ];

    /** @var array<int,int> کاربرانی که همین حالا نتیجه را روی صفحه می‌بینند */
    private array $quiet = [];

    public function __construct(private readonly Settings $settings, private readonly BotText $texts) {}

    /**
     * پیام با زبان، متن‌ها و تنظیمات ربات خود کاربر ساخته می‌شود.
     *
     * @param  Closure():(Screen|null)  $build
     */
    public function user(User $user, Closure $build): bool
    {
        if ($user->telegram_id === null || $user->has_blocked_bot || ! $user->is_active || $user->trashed() || $user->bot->trashed()) {
            return false;
        }

        return $this->inBot($user->bot, $user->locale, function () use ($user, $build): bool {
            $screen = $build();
            if ($screen === null) {
                return false;
            }
            try {
                Sender::send(TelegramClient::for($user->bot), (int) $user->telegram_id, $screen);

                return true;
            } catch (TelegramException $e) {
                if ($e->isUnreachable()) {
                    User::query()->whereKey($user->id)->toBase()->update(['has_blocked_bot' => true]);
                } else {
                    report($e);
                }

                return false;
            }
        });
    }

    /**
     * اعلان به گروه ادمین (با تاپیک جدا) یا اگر گروه تنظیم نشده، به چت شخصی مدیرهایی که مجوز دارند.
     *
     * @param  Closure():Screen  $build
     */
    public function admins(?Bot $bot, string $topic, Closure $build): int
    {
        $bot ??= Bot::query()->where('type', 'main')->where('is_active', true)->orderBy('id')->first();
        if ($bot === null) {
            return 0;
        }

        return $this->inBot($bot, $bot->locale, function () use ($bot, $topic, $build): int {
            $screen = $build();
            $tg = TelegramClient::for($bot);
            $chat = $this->adminChat($bot);
            if ($chat !== '') {
                return $this->toGroup($bot, $tg, $chat, $topic, $screen) ? 1 : 0;
            }
            $sent = 0;
            foreach ($this->recipients($bot, self::TOPICS[$topic][1] ?? 'system.view') as $id) {
                try {
                    Sender::send($tg, $id, $screen);
                    $sent++;
                } catch (TelegramException $e) {
                    $e->isUnreachable() || report($e); // مدیر هنوز ربات را استارت نکرده است
                }
            }

            return $sent;
        });
    }

    /**
     * هشدار تکراری (مثل قطعی سرور) در بازه مشخص فقط یک بار فرستاده می‌شود.
     *
     * @param  Closure():Screen  $build
     */
    public function adminsOnce(string $key, int $seconds, ?Bot $bot, string $topic, Closure $build): void
    {
        if (Cache::add('notify-once:'.$key, 1, $seconds)) {
            $this->admins($bot, $topic, $build);
        }
    }

    /** وقتی خود کاربر نتیجه را روی صفحه می‌بیند، پیام خودکار تکراری فرستاده نمی‌شود. */
    public function quietly(User $user, Closure $callback): mixed
    {
        $this->quiet[$user->id] = ($this->quiet[$user->id] ?? 0) + 1;
        try {
            return $callback();
        } finally {
            $this->quiet[$user->id]--;
        }
    }

    public function isQuiet(User $user): bool
    {
        return ($this->quiet[$user->id] ?? 0) > 0;
    }

    /** اجرای کار با زبان، متن‌ها و تنظیمات یک ربات مشخص. */
    public function inBot(Bot $bot, string $locale, Closure $callback): mixed
    {
        $previous = [$this->settings->currentBot(), app()->getLocale()];
        $this->settings->useBot($bot->id);
        $this->texts->useBot($bot->id);
        app()->setLocale($locale ?: 'fa');
        try {
            return $callback();
        } finally {
            $this->settings->useBot($previous[0]);
            $this->texts->useBot($previous[0] ?? 0);
            app()->setLocale($previous[1]);
        }
    }

    /**
     * فایل را در تاپیک موضوع گروه مدیریت می‌فرستد. اگر گروه تنظیم نشده باشد false برمی‌گرداند.
     */
    public function document(string $topic, InputFile $file, string $caption): bool
    {
        $bot = Bot::query()->where('type', 'main')->where('is_active', true)->orderBy('id')->first();
        $chat = $bot === null ? '' : $this->adminChat($bot);
        if ($bot === null || $chat === '') {
            return false;
        }

        return (bool) $this->inBot($bot, $bot->locale, function () use ($bot, $topic, $file, $caption, $chat): bool {
            $tg = TelegramClient::for($bot);
            $params = ['chat_id' => $chat, 'document' => $file, 'caption' => $caption, 'parse_mode' => 'HTML'];
            if (setting('notify.topics', false, $bot->id) && ($thread = $this->thread($bot, $tg, $chat, $topic)) !== null) {
                $params['message_thread_id'] = $thread;
            }
            $tg->call('sendDocument', $params);

            return true;
        });
    }

    /** گروه ادمین مجموعه اصلی برای ربات نماینده استفاده نمی‌شود؛ نماینده گروه خودش را تنظیم می‌کند. */
    private function adminChat(Bot $bot): string
    {
        $chat = $bot->isReseller() ? ($this->settings->stored($bot->id)['notify.chat'] ?? '') : setting('notify.chat', '', $bot->id);

        return trim((string) $chat);
    }

    /** @return list<int> */
    private function recipients(Bot $bot, string $permission): array
    {
        if ($bot->isReseller()) {
            $owner = Reseller::query()->with('user')->find($bot->reseller_id)?->user?->telegram_id;

            return $owner !== null ? [$owner] : [];
        }

        $ids = Admin::query()->with('role')->active()->whereNotNull('telegram_id')->get()->filter(fn (Admin $a): bool => $a->allowed($permission) && $a->canAccessBot($bot->id))->map(fn (Admin $a): int => (int) $a->telegram_id)->unique()->all();

        return array_values($ids);
    }

    private function toGroup(Bot $bot, TelegramClient $tg, string $chat, string $topic, Screen $screen): bool
    {
        $thread = setting('notify.topics', false, $bot->id) ? $this->thread($bot, $tg, $chat, $topic) : null;
        try {
            Sender::send($tg, $chat, $screen, ['message_thread_id' => $thread]);

            return true;
        } catch (TelegramException $e) {
            if ($thread !== null && str_contains(strtolower($e->getMessage()), 'thread')) {
                // تاپیک را کسی پاک کرده؛ یک بار دوباره ساخته می‌شود
                $this->rememberThread($bot, $chat, $topic, null);
                try {
                    Sender::send($tg, $chat, $screen, ['message_thread_id' => $this->thread($bot, $tg, $chat, $topic)]);

                    return true;
                } catch (TelegramException $e) {
                    report($e);

                    return false;
                }
            }
            report($e);

            return false;
        }
    }

    private function thread(Bot $bot, TelegramClient $tg, string $chat, string $topic): ?int
    {
        $known = (int) ($this->settings->stored($bot->id)['notify.topic_ids'][$chat][$topic] ?? 0);
        if ($known > 0) {
            return $known;
        }
        try {
            $created = (array) $tg->call('createForumTopic', ['chat_id' => $chat, 'name' => self::TOPICS[$topic][0] ?? $topic]);
        } catch (TelegramException) {
            return null; // گروه Topics ندارد یا ربات ادمین نیست؛ پیام در خود گروه می‌آید
        }
        $id = (int) ($created['message_thread_id'] ?? 0);
        if ($id > 0) {
            $this->rememberThread($bot, $chat, $topic, $id);
        }

        return $id ?: null;
    }

    private function rememberThread(Bot $bot, string $chat, string $topic, ?int $id): void
    {
        $all = (array) ($this->settings->stored($bot->id)['notify.topic_ids'] ?? []);
        $all[$chat][$topic] = $id;
        $this->settings->set('notify.topic_ids', $all, $bot->id);
    }
}
