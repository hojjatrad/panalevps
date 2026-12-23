<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\Admin;
use App\Models\Bot;
use App\Models\User;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Support\EntityHtml;
use App\Telegram\Support\Screen;
use App\Telegram\Support\Sender;

/** زمینه یک آپدیت: ربات، کاربر، ورودی و ابزار پاسخ. */
final class Ctx
{
    /** @var list<string> */
    public array $args = [];

    /**
     * مرحله گفتگویی که با زدن دکمه پاک شد؛ فرم‌های چندمرحله‌ای از آن ادامه می‌دهند.
     *
     * @var array<string,mixed>|null
     */
    public ?array $previous = null;

    private bool $answered = false;

    private Admin|false|null $admin = null;

    /** @param array<string,mixed> $update */
    public function __construct(public readonly Bot $bot, public readonly User $user, public readonly TelegramClient $tg, public readonly array $update) {}

    /** @return array<string,mixed> */
    public function message(): array
    {
        return $this->update['message'] ?? $this->update['callback_query']['message'] ?? [];
    }

    public function text(): string
    {
        return trim((string) ($this->update['message']['text'] ?? $this->update['message']['caption'] ?? ''));
    }

    /** متن پیام با قالب‌بندی (پررنگ، لینک، ایموجی ویژه) به شکل HTML. */
    public function html(): string
    {
        $message = $this->update['message'] ?? [];

        return EntityHtml::render((string) ($message['text'] ?? $message['caption'] ?? ''), array_values((array) ($message['entities'] ?? $message['caption_entities'] ?? [])));
    }

    public function isGroup(): bool
    {
        return ! in_array($this->message()['chat']['type'] ?? 'private', ['private', ''], true);
    }

    public function isCallback(): bool
    {
        return isset($this->update['callback_query']);
    }

    public function arg(int $index, int $default = 0): int
    {
        return (int) ($this->args[$index] ?? $default);
    }

    /**
     * شناسه بزرگ‌ترین نسخه عکس یا فایل ارسالی کاربر.
     *
     * @return array{type:string,id:string}|null
     */
    public function media(): ?array
    {
        $message = $this->update['message'] ?? [];
        if (! empty($message['photo'])) {
            return ['type' => 'photo', 'id' => (string) end($message['photo'])['file_id']];
        }
        foreach (['document', 'video', 'voice', 'animation'] as $type) {
            if (! empty($message[$type]['file_id'])) {
                return ['type' => $type, 'id' => (string) $message[$type]['file_id']];
            }
        }

        return null;
    }

    public function say(string|Screen $screen): void
    {
        Sender::send($this->tg, (int) $this->user->telegram_id, is_string($screen) ? Screen::make($screen) : $screen);
    }

    /** در جابه‌جایی بین منوها همان پیام ویرایش می‌شود تا چت شلوغ نشود. */
    public function show(Screen $screen): void
    {
        if ($this->isGroup()) {
            // پیام‌های گروه مدیران گزارش هستند و نباید با جزئیات عوض شوند؛ جزئیات به چت خصوصی همان مدیر می‌رود
            try {
                $this->say($screen);
                $this->toast(bt('admin.sent_private'));
            } catch (TelegramException) {
                $this->toast(bt('admin.start_first'), true);
            }

            return;
        }
        $message = $this->update['callback_query']['message'] ?? null;
        if ($message === null || $screen->isReplyKeyboard()) {
            $this->say($screen);

            return;
        }
        $isMedia = isset($message['photo']) || isset($message['video']) || isset($message['document']);
        try {
            if ($screen->photo === null && ! $isMedia) {
                $this->tg->call('editMessageText', [
                    'chat_id' => $message['chat']['id'], 'message_id' => $message['message_id'], 'text' => $screen->text, 'parse_mode' => 'HTML',
                    'reply_markup' => $screen->keyboard() ?? ['inline_keyboard' => []], 'link_preview_options' => ['is_disabled' => true],
                ]);

                return;
            }
        } catch (TelegramException $e) {
            if ($e->isNotModified()) {
                return;
            }
        }
        // ویرایش متن به عکس (یا برعکس) ممکن نیست؛ پیام قبلی حذف و پیام جدید فرستاده می‌شود
        $this->attempt('deleteMessage', ['chat_id' => $message['chat']['id'], 'message_id' => $message['message_id']]);
        $this->say($screen);
    }

    public function toast(string $text, bool $alert = false): void
    {
        if ($this->isCallback() && ! $this->answered) {
            $this->answered = true;
            $this->attempt('answerCallbackQuery', ['callback_query_id' => $this->update['callback_query']['id'], 'text' => mb_substr(strip_tags($text), 0, 200), 'show_alert' => $alert]);
        } elseif ($text !== '' && ! $this->isCallback()) {
            $this->say($text);
        }
    }

    public function finish(): void
    {
        if ($this->isCallback() && ! $this->answered) {
            $this->answered = true;
            $this->attempt('answerCallbackQuery', ['callback_query_id' => $this->update['callback_query']['id']]);
        }
    }

    /**
     * اجرای بی‌خطر متدی که شکستش مهم نیست.
     *
     * @param  array<string,mixed>  $params
     */
    public function attempt(string $method, array $params): mixed
    {
        try {
            return $this->tg->call($method, $params);
        } catch (TelegramException) {
            return null;
        }
    }

    /** @param array<string,mixed> $data */
    public function ask(string $state, array $data = []): void
    {
        $this->user->forceFill(['state' => ['name' => $state, 'data' => $data, 'at' => time()]])->saveQuietly();
    }

    public function clearState(): void
    {
        if ($this->user->state !== null) {
            $this->previous = $this->user->state;
            $this->user->forceFill(['state' => null])->saveQuietly();
        }
    }

    public function stateData(string $key, mixed $default = null): mixed
    {
        return data_get($this->user->state, 'data.'.$key, $default);
    }

    public function admin(): ?Admin
    {
        $this->admin ??= Admin::forTelegram($this->user->telegram_id, $this->bot->id) ?? false;

        return $this->admin ?: null;
    }

    public function adminCan(string $permission): bool
    {
        return $this->admin()?->allowed($permission) ?? false;
    }
}
