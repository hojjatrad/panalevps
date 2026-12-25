<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Telegram\Api\InputFile;
use App\Telegram\Api\Transport;
use RuntimeException;

/**
 * سرور تلگرام ساختگی و سخت‌گیر. همان محدودیت‌های واقعی Bot API را اعمال می‌کند (HTML معتبر، طول متن و کپشن،
 * ۶۴ بایت داده دکمه، ویرایش نشدن متن به عکس و …) تا صفحه‌ای که تلگرام رد می‌کند، در تست هم رد شود.
 */
final class TelegramSimulator implements Transport
{
    /** @var array<string, array<int, array{id:int,text:string,media:?string,keyboard:array<string,mixed>|null}>> پیام‌های هر چت */
    public array $chats = [];

    /** @var list<string> درخواست‌هایی که تلگرام واقعی رد می‌کرد */
    public array $violations = [];

    /** @var list<array{token:string,method:string,params:array<string,mixed>}> */
    public array $calls = [];

    /** @var array<string,string> وضعیت عضویت؛ کلید «چت:کاربر» */
    public array $members = [];

    /** @var array<string,string> محتوای فایل‌های ارسالی کاربر */
    public array $files = [];

    /** @var array<string, array{text:string, alert:bool}|null> پاسخ هر دکمه */
    public array $answers = [];

    /** @var array<string,true> چت‌هایی که ربات را بلاک کرده‌اند */
    public array $blocked = [];

    private int $nextId = 100;

    private int $nextTopic = 10;

    private const TAGS = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'span', 'tg-spoiler', 'a', 'tg-emoji', 'code', 'pre', 'blockquote'];

    public function send(string $baseUrl, string $token, string $method, array $params): array
    {
        $this->calls[] = ['token' => $token, 'method' => $method, 'params' => $params];
        try {
            return ['ok' => true, 'result' => $this->handle($method, $params)];
        } catch (RuntimeException $e) {
            $expected = in_array($e->getMessage(), ['message is not modified', 'bot was blocked by the user', 'there is no text in the message to edit', 'message to delete not found'], true);
            if (! $expected) {
                $this->violations[] = $method.': '.$e->getMessage().' | '.mb_substr((string) json_encode(array_map(fn ($v) => $v instanceof InputFile ? 'file' : $v, $params), JSON_UNESCAPED_UNICODE), 0, 700);
            }

            return ['ok' => false, 'error_code' => $e->getCode() ?: 400, 'description' => ($e->getCode() === 403 ? 'Forbidden: ' : 'Bad Request: ').$e->getMessage()];
        }
    }

    /** @param array<string,mixed> $p */
    private function handle(string $method, array $p): mixed
    {
        $chat = (string) ($p['chat_id'] ?? '');
        if ($chat !== '' && isset($this->blocked[$chat])) {
            throw new RuntimeException('bot was blocked by the user', 403);
        }

        return match ($method) {
            'sendMessage' => $this->store($chat, $this->text((string) ($p['text'] ?? ''), 4096, $p), null, $p),
            'sendPhoto', 'sendVideo', 'sendDocument', 'sendAnimation', 'sendVoice' => $this->media($chat, strtolower(substr($method, 4)), $p),
            'editMessageText' => $this->editText($chat, $p),
            'editMessageCaption' => $this->editCaption($chat, $p),
            'editMessageMedia' => $this->editMedia($chat, $p),
            'editMessageReplyMarkup' => $this->editKeyboard($chat, $p),
            'deleteMessage' => $this->delete($chat, (int) $p['message_id']),
            'copyMessage' => $this->store($chat, 'copy', null, $p),
            'answerCallbackQuery' => $this->answer($p),
            'answerPreCheckoutQuery' => ($p['ok'] ?? false) || ! empty($p['error_message']) ? true : throw new RuntimeException('error_message is required'),
            'sendInvoice' => $this->invoice($chat, $p),
            'sendDice' => in_array($p['emoji'] ?? '🎲', ['🎲', '🎯', '🏀', '⚽', '🎳', '🎰'], true) ? $this->store($chat, 'dice', 'dice', []) : throw new RuntimeException('dice emoji is invalid'),
            'getMe' => ['id' => crc32((string) end($this->calls)['token']), 'is_bot' => true, 'username' => 'bot'.substr(md5((string) end($this->calls)['token']), 0, 8).'_bot', 'first_name' => 'ربات تازه'],
            'getChatMember' => ['status' => $this->members[$chat.':'.$p['user_id']] ?? 'left'],
            'getFile' => $this->file((string) $p['file_id']),
            'createForumTopic' => ['message_thread_id' => ++$this->nextTopic, 'name' => $p['name']],
            'getWebhookInfo' => ['url' => 'https://shop.test/bot', 'pending_update_count' => 0],
            'setChatMenuButton' => match ($p['menu_button']['type'] ?? '') {
                'commands', 'default' => true,
                'web_app' => str_starts_with((string) ($p['menu_button']['web_app']['url'] ?? ''), 'https://') && ($p['menu_button']['text'] ?? '') !== '' ? true : throw new RuntimeException('BUTTON_URL_INVALID'),
                default => throw new RuntimeException('menu button type is invalid'),
            },
            'setWebhook', 'deleteWebhook', 'setMyCommands', 'sendChatAction', 'pinChatMessage', 'refundStarPayment', 'setMessageReaction' => true,
            default => throw new RuntimeException('method not found: '.$method, 404),
        };
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function store(string $chat, string $text, ?string $media, array $p): array
    {
        if ($chat === '' || $chat === '0') {
            throw new RuntimeException('chat not found');
        }
        $id = ++$this->nextId;
        $this->chats[$chat][$id] = ['id' => $id, 'text' => $text, 'media' => $media, 'keyboard' => $this->keyboard($p['reply_markup'] ?? null)];

        return ['message_id' => $id, 'chat' => ['id' => (int) $chat, 'type' => str_starts_with($chat, '-') ? 'supergroup' : 'private']];
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function media(string $chat, string $type, array $p): array
    {
        $file = $p[$type] ?? null;
        if ($file instanceof InputFile && $file->path === null && $file->contents === '') {
            throw new RuntimeException('file must be non-empty');
        }
        if ($file instanceof InputFile && $file->path !== null && ! is_file($file->path)) {
            throw new RuntimeException('file not found: '.$file->path);
        }
        if (! $file instanceof InputFile && trim((string) $file) === '') {
            throw new RuntimeException("there is no {$type} in the request");
        }

        return $this->store($chat, $this->text((string) ($p['caption'] ?? ''), 1024, $p, true), $type, $p);
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function editText(string $chat, array $p): array
    {
        $message = $this->find($chat, (int) $p['message_id']);
        if ($message['media'] !== null) {
            throw new RuntimeException('there is no text in the message to edit');
        }

        return $this->replace($chat, $message, $this->text((string) ($p['text'] ?? ''), 4096, $p), null, $p);
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function editCaption(string $chat, array $p): array
    {
        $message = $this->find($chat, (int) $p['message_id']);
        if ($message['media'] === null) {
            throw new RuntimeException('there is no caption in the message to edit');
        }

        return $this->replace($chat, $message, $this->text((string) ($p['caption'] ?? ''), 1024, $p, true), $message['media'], $p);
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function editMedia(string $chat, array $p): array
    {
        $media = is_string($p['media']) ? (array) json_decode($p['media'], true) : (array) $p['media'];
        $source = (string) ($media['media'] ?? '');
        if ($source === '' || (str_starts_with($source, 'attach://') && ! (($p[substr($source, 9)] ?? null) instanceof InputFile))) {
            throw new RuntimeException('media not found in request');
        }

        return $this->replace($chat, $this->find($chat, (int) $p['message_id']), $this->text((string) ($media['caption'] ?? ''), 1024, ['parse_mode' => $media['parse_mode'] ?? null], true), (string) $media['type'], $p);
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function editKeyboard(string $chat, array $p): array
    {
        $message = $this->find($chat, (int) $p['message_id']);

        return $this->replace($chat, $message, $message['text'], $message['media'], $p);
    }

    /**
     * @param  array{id:int,text:string,media:?string,keyboard:array<string,mixed>|null}  $old
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function replace(string $chat, array $old, string $text, ?string $media, array $p): array
    {
        $keyboard = $this->keyboard($p['reply_markup'] ?? null);
        if ($media === $old['media'] && $media === null && $text === $old['text'] && ($keyboard['inline_keyboard'] ?? []) === ($old['keyboard']['inline_keyboard'] ?? [])) {
            throw new RuntimeException('message is not modified');
        }
        // پیام ویرایش‌شده به آخر فهرست می‌رود، چون چیزی است که کاربر همین حالا می‌بیند
        unset($this->chats[$chat][$old['id']]);
        $this->chats[$chat][$old['id']] = ['id' => $old['id'], 'text' => $text, 'media' => $media, 'keyboard' => $keyboard];

        return ['message_id' => $old['id'], 'chat' => ['id' => (int) $chat]];
    }

    private function delete(string $chat, int $id): bool
    {
        if (! isset($this->chats[$chat][$id])) {
            throw new RuntimeException('message to delete not found');
        }
        unset($this->chats[$chat][$id]);

        return true;
    }

    /** @return array{id:int,text:string,media:?string,keyboard:array<string,mixed>|null} */
    private function find(string $chat, int $id): array
    {
        return $this->chats[$chat][$id] ?? throw new RuntimeException('message to edit not found');
    }

    /** @param array<string,mixed> $p */
    private function answer(array $p): bool
    {
        $id = (string) $p['callback_query_id'];
        if (mb_strlen((string) ($p['text'] ?? '')) > 200) {
            throw new RuntimeException('MESSAGE_TOO_LONG');
        }
        if (isset($this->answers[$id])) {
            throw new RuntimeException('query answered twice');
        }
        $this->answers[$id] = ['text' => (string) ($p['text'] ?? ''), 'alert' => (bool) ($p['show_alert'] ?? false)];

        return true;
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    private function invoice(string $chat, array $p): array
    {
        foreach (['title' => 32, 'description' => 255] as $key => $limit) {
            if (trim((string) ($p[$key] ?? '')) === '' || mb_strlen((string) $p[$key]) > $limit) {
                throw new RuntimeException("invoice {$key} is invalid");
            }
        }
        if (strlen((string) $p['payload']) > 128 || empty($p['prices'][0]['amount'])) {
            throw new RuntimeException('invoice payload or prices are invalid');
        }

        return $this->store($chat, 'invoice', null, $p);
    }

    /** @return array<string,mixed> */
    private function file(string $id): array
    {
        $content = $this->files[$id] ?? throw new RuntimeException('invalid file_id');
        $path = sys_get_temp_dir().'/tgsim-'.sha1($id);
        file_put_contents($path, $content);

        return ['file_id' => $id, 'file_size' => strlen($content), 'file_path' => $path];
    }

    /** @param array<string,mixed> $p */
    private function text(string $text, int $limit, array $p, bool $optional = false): string
    {
        if (trim($text) === '') {
            return $optional ? '' : throw new RuntimeException('message text is empty');
        }
        $html = ($p['parse_mode'] ?? '') === 'HTML';
        $html && $this->validateHtml($text);
        $plain = $html ? html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5) : $text;
        if (trim($plain) === '') {
            throw new RuntimeException('message text is empty');
        }
        if (intdiv(strlen((string) mb_convert_encoding($plain, 'UTF-16LE')), 2) > $limit) {
            throw new RuntimeException($optional ? 'message caption is too long' : 'message is too long');
        }

        return $text;
    }

    private function validateHtml(string $html): void
    {
        $stack = [];
        $offset = 0;
        while (($at = strpos($html, '<', $offset)) !== false) {
            if (preg_match('/\G<(\/?)([a-z][a-z0-9-]*)((?:\s+[a-z-]+(?:="[^"<>]*")?)*)\s*>/i', $html, $m, 0, $at) !== 1) {
                throw new RuntimeException("can't parse entities: unsupported start tag at ".mb_substr(substr($html, $at), 0, 30));
            }
            $tag = strtolower($m[2]);
            if (! in_array($tag, self::TAGS, true)) {
                throw new RuntimeException("can't parse entities: unsupported tag <{$tag}>");
            }
            if ($m[1] === '/') {
                if (array_pop($stack) !== $tag) {
                    throw new RuntimeException("can't parse entities: unexpected end tag </{$tag}>");
                }
            } else {
                $stack[] = $tag;
            }
            $offset = $at + strlen($m[0]);
        }
        if ($stack !== []) {
            throw new RuntimeException("can't parse entities: can't find end tag of <".end($stack).'>');
        }
    }

    /** @return array<string,mixed>|null */
    private function keyboard(mixed $markup): ?array
    {
        if ($markup === null) {
            return null;
        }
        $markup = (array) $markup;
        if (isset($markup['inline_keyboard'])) {
            $total = 0;
            foreach ($markup['inline_keyboard'] as $row) {
                if (! is_array($row) || ! array_is_list($row) || count($row) > 8) {
                    throw new RuntimeException('inline keyboard row is invalid');
                }
                foreach ($row as $button) {
                    $total++;
                    $this->button($button);
                }
            }
            if ($total > 100) {
                throw new RuntimeException('reply markup is too long');
            }
        } elseif (isset($markup['keyboard'])) {
            foreach ($markup['keyboard'] as $row) {
                if (! array_is_list($row)) {
                    throw new RuntimeException('keyboard row is not a list');
                }
                foreach ($row as $button) {
                    trim((string) ($button['text'] ?? '')) !== '' || throw new RuntimeException('keyboard button text is empty');
                }
            }
        } elseif (! isset($markup['remove_keyboard']) && ! isset($markup['force_reply'])) {
            throw new RuntimeException('unknown reply markup');
        }

        return $markup;
    }

    /** @param array<string,mixed> $button */
    private function button(array $button): void
    {
        $text = (string) ($button['text'] ?? '');
        if (trim($text) === '') {
            throw new RuntimeException('inline button text is empty: '.json_encode($button));
        }
        $kinds = array_intersect(array_keys($button), ['callback_data', 'url', 'web_app', 'copy_text', 'switch_inline_query', 'pay']);
        if (count($kinds) !== 1) {
            throw new RuntimeException("button «{$text}» must have exactly one action");
        }
        if (isset($button['callback_data']) && (strlen($button['callback_data']) < 1 || strlen($button['callback_data']) > 64)) {
            throw new RuntimeException("BUTTON_DATA_INVALID «{$text}» ".$button['callback_data']);
        }
        if (isset($button['url']) && preg_match('#^(https?://[^\s/]+\.[^\s]+|tg://[^\s]+)$#i', $button['url']) !== 1) {
            throw new RuntimeException("button url is invalid «{$text}» ".$button['url']);
        }
        if (isset($button['web_app']) && ! str_starts_with((string) $button['web_app']['url'], 'https://')) {
            throw new RuntimeException("web app url must be https «{$text}»");
        }
        if (isset($button['copy_text']) && (mb_strlen((string) $button['copy_text']['text']) < 1 || mb_strlen((string) $button['copy_text']['text']) > 256)) {
            throw new RuntimeException("copy text is invalid «{$text}»");
        }
        if (isset($button['style']) && ! in_array($button['style'], ['danger', 'success', 'primary'], true)) {
            throw new RuntimeException("button style is invalid «{$text}» ".$button['style']);
        }
    }
}
