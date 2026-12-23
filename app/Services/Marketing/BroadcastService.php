<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Jobs\SendBroadcast;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Broadcast;
use App\Models\User;
use App\Panel\Resources\UserResource;
use App\Services\Notify\Notifier;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use App\Telegram\Support\Sender;
use Illuminate\Database\Eloquent\Builder;

/** پیام همگانی: گیرندگان، شروع و توقف، و ارسال تدریجی با رعایت محدودیت تلگرام. */
final class BroadcastService
{
    public function __construct(private readonly Notifier $notifier) {}

    /** @return Builder<User> */
    public function audience(Broadcast $broadcast): Builder
    {
        $filters = $broadcast->filters ?? [];
        $query = User::query()->where('users.is_active', true)->where('has_blocked_bot', false)->whereNotNull('users.telegram_id')->when($broadcast->bot_id !== null, fn (Builder $q) => $q->where('users.bot_id', $broadcast->bot_id), fn (Builder $q) => $q->whereIn('users.bot_id', Bot::query()->where('type', '!=', 'reseller')->where('is_active', true)->select('id')));
        if (($segment = (string) ($filters['segment'] ?? '')) !== '') {
            UserResource::segment($query, $segment);
        }
        if (! empty($filters['product_id'])) {
            $query->whereHas('services', fn ($q) => $q->where('product_id', (int) $filters['product_id']));
        }
        if (! empty($filters['server_id'])) {
            $query->whereHas('services', fn ($q) => $q->where('server_id', (int) $filters['server_id']));
        }
        if (! empty($filters['tag'])) {
            $query->whereJsonContains('tags', (string) $filters['tag']);
        }

        return $query;
    }

    public function start(Broadcast $broadcast): string
    {
        if (! in_array($broadcast->status, ['draft', 'scheduled', 'paused'], true)) {
            throw new ShopException('این پیام قبلاً فرستاده شده است.');
        }
        $total = $broadcast->total ?: $this->audience($broadcast)->count();
        if ($total === 0) {
            throw new ShopException('با این شرایط هیچ گیرنده‌ای پیدا نشد.');
        }
        $broadcast->update(['status' => 'running', 'total' => $total, 'started_at' => $broadcast->started_at ?? now(), 'scheduled_at' => $broadcast->scheduled_at]);
        SendBroadcast::dispatch($broadcast->id);

        return 'ارسال برای '.Fa::number($total).' نفر شروع شد.';
    }

    public function pause(Broadcast $broadcast): string
    {
        $broadcast->update(['status' => 'paused']);

        return 'ارسال متوقف شد. هر وقت خواستید ادامه دهید.';
    }

    public function cancel(Broadcast $broadcast): string
    {
        $broadcast->update(['status' => 'cancelled', 'finished_at' => now()]);

        return 'ارسال لغو شد.';
    }

    public function test(Broadcast $broadcast, Admin $admin): string
    {
        if ($admin->telegram_id === null) {
            throw new ShopException('آیدی عددی تلگرام شما در پروفایل مدیر ثبت نشده است.');
        }
        $chat = $admin->telegram_id;
        $bot = $broadcast->bot ?? Bot::query()->active()->orderBy('id')->firstOrFail();
        $fake = new User(['bot_id' => $bot->id, 'telegram_id' => $chat, 'first_name' => $admin->name, 'locale' => $bot->locale]);
        try {
            $this->notifier->inBot($bot, $bot->locale, fn () => Sender::send(TelegramClient::for($bot), $chat, $this->screen($broadcast, $fake->setRelation('bot', $bot))));
        } catch (TelegramException $e) {
            throw new ShopException('ارسال نشد: '.$e->getMessage());
        }

        return 'نمونه پیام برای شما فرستاده شد.';
    }

    /** یک بازه زمانی از ارسال. خروجی true یعنی کار تمام شده است. */
    public function slice(Broadcast $broadcast, int $seconds = 40): bool
    {
        $deadline = microtime(true) + $seconds;
        $gap = 1 / max(1, min(28, $broadcast->per_second));
        /** @var array<string,int> $counts */
        $counts = ['sent' => 0, 'failed' => 0, 'blocked' => 0];
        $flush = function () use (&$counts, $broadcast): void {
            foreach (array_filter($counts) as $column => $n) {
                Broadcast::query()->whereKey($broadcast->id)->toBase()->increment($column, $n);
            }
            Broadcast::query()->whereKey($broadcast->id)->toBase()->update(['cursor' => $broadcast->cursor, 'updated_at' => now()]);
            $counts = ['sent' => 0, 'failed' => 0, 'blocked' => 0];
        };
        while (microtime(true) < $deadline) {
            // توقف یا لغو از پنل، حداکثر بعد از یک دسته اعمال می‌شود
            if (Broadcast::query()->whereKey($broadcast->id)->value('status') !== 'running') {
                return true;
            }
            $users = $this->audience($broadcast)->with('bot')->where('users.id', '>', $broadcast->cursor)->orderBy('users.id')->limit(30)->get();
            if ($users->isEmpty()) {
                $broadcast->update(['status' => 'done', 'finished_at' => now()]);

                return true;
            }
            foreach ($users as $user) {
                $started = microtime(true);
                $counts[$this->sendTo($broadcast, $user)]++;
                $broadcast->cursor = $user->id;
                usleep((int) max(0, ($gap - (microtime(true) - $started)) * 1_000_000));
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
            $flush();
        }

        return false;
    }

    private function sendTo(Broadcast $broadcast, User $user, bool $retry = true): string
    {
        try {
            $message = $this->notifier->inBot($user->bot, $user->locale, fn () => Sender::send(TelegramClient::for($user->bot), (int) $user->telegram_id, $this->screen($broadcast, $user)));
            if ($broadcast->pin && isset($message['message_id'])) {
                TelegramClient::for($user->bot)->call('pinChatMessage', ['chat_id' => $user->telegram_id, 'message_id' => $message['message_id'], 'disable_notification' => true]);
            }

            return 'sent';
        } catch (TelegramException $e) {
            if ($e->isUnreachable()) {
                User::query()->whereKey($user->id)->toBase()->update(['has_blocked_bot' => true]);

                return 'blocked';
            }
            if ($retry && $e->retryAfter > 0) {
                sleep(min(30, $e->retryAfter)); // تلگرام خواسته صبر کنیم

                return $this->sendTo($broadcast, $user, false);
            }

            return 'failed';
        }
    }

    private function screen(Broadcast $broadcast, User $user): Screen
    {
        $screen = Screen::make(strtr((string) $broadcast->body, ['{name}' => e($user->first_name ?: 'دوست عزیز'), '{balance}' => Fa::money((int) $user->balance)]));
        if ($broadcast->media_type !== null && ! empty($broadcast->media)) {
            $screen->media($broadcast->media_type, $broadcast->media);
        }
        foreach ($broadcast->buttons ?? [] as $button) {
            $target = trim((string) ($button['target'] ?? ''));
            $text = (string) ($button['text'] ?? '');
            if ($target === '' || $text === '') {
                continue;
            }
            $internal = ['shop' => 'shop', 'wallet' => 'w', 'services' => 's', 'support' => 't', 'test' => 'test', 'rewards' => 'cp'][$target] ?? (preg_match('/^p_(\d+)$/', $target, $m) === 1 ? 'p:'.$m[1] : null);
            $screen->row($internal !== null ? Btn::cb($text, $internal) : (preg_match('#^(https?|tg)://#', $target) === 1 ? Btn::url($text, $target) : null));
        }

        return $screen;
    }
}
