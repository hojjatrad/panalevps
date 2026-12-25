<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Bot;
use App\Models\User;
use App\Telegram\Pipeline\UpdateProcessor;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Assert;

/** یک کاربر ساختگی تلگرام که مثل آدم واقعی از روی متن دکمه‌ها کار می‌کند. */
final class Chatter
{
    private static int $updateId = 1;

    private static int $queryId = 1;

    /** @var array<string,true> فعل همه دکمه‌هایی که در تست‌ها زده شده؛ دکمه بی‌تست با آن پیدا می‌شود */
    public static array $pressed = [];

    /** پاسخ آخرین دکمه (پیام کوتاه بالای صفحه) */
    public string $toast = '';

    /** @param list<string> $expectedExceptions */
    public function __construct(private readonly TelegramSimulator $telegram, public readonly Bot $bot, public readonly int $id, private readonly string $name = 'سارا', private readonly array $expectedExceptions = []) {}

    public function start(string $payload = ''): self
    {
        self::$pressed[explode('_', $payload)[0]] = true;

        return $this->send(trim('/start '.$payload));
    }

    /** @param array<string,mixed> $extra */
    public function send(string $text, array $extra = []): self
    {
        return $this->message(['text' => $text, ...$extra]);
    }

    public function photo(string $contents, string $caption = ''): self
    {
        $id = 'photo-'.sha1($contents.$caption);
        $this->telegram->files[$id] = $contents;

        return $this->message(array_filter(['photo' => [['file_id' => $id.'-s', 'width' => 90], ['file_id' => $id, 'width' => 1280]], 'caption' => $caption]));
    }

    public function contact(string $phone, ?int $owner = null): self
    {
        return $this->message(['contact' => ['phone_number' => $phone, 'user_id' => $owner ?? $this->id, 'first_name' => $this->name]]);
    }

    /** دکمه‌ای که متنش شامل این عبارت است. */
    public function tap(string $label): self
    {
        foreach (array_reverse($this->messages(), true) as $message) {
            foreach ($message['keyboard']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    if (isset($button['callback_data']) && str_contains($button['text'], $label)) {
                        return $this->press($button['callback_data'], $message);
                    }
                }
            }
        }
        Assert::fail("دکمه «{$label}» دیده نمی‌شود. دکمه‌های فعلی: ".implode(' | ', $this->buttons())."\nمتن: ".$this->screen());
    }

    /** @param array<string,mixed>|null $message */
    public function press(string $data, ?array $message = null, ?string $chat = null): self
    {
        self::$pressed[explode(':', $data)[0]] = true;
        $chat ??= (string) $this->id;
        $message ??= $this->messages($chat) !== [] ? array_values(array_slice($this->messages($chat), -1))[0] : ['id' => 1, 'text' => '', 'media' => null];
        $query = 'q'.self::$queryId++;
        $body = ['message_id' => $message['id'], 'chat' => ['id' => (int) $chat, 'type' => str_starts_with($chat, '-') ? 'supergroup' : 'private']];
        $body += $message['media'] === null ? ['text' => strip_tags($message['text'])] : [$message['media'] => $message['media'] === 'photo' ? [['file_id' => 'x']] : ['file_id' => 'x'], 'caption' => strip_tags($message['text'])];
        $this->dispatch(['callback_query' => ['id' => $query, 'from' => $this->from(), 'message' => $body, 'data' => $data]]);
        Assert::assertArrayHasKey($query, $this->telegram->answers, "دکمه {$data} بی‌پاسخ ماند و ساعت شنی روی دکمه می‌ماند.");
        $this->toast = $this->telegram->answers[$query]['text'] ?? '';

        return $this;
    }

    /** پاسخ (Reply) در گروه مدیران */
    public function replyInGroup(string $chat, int $messageId, string $text): self
    {
        return $this->dispatch(['message' => ['message_id' => random_int(1, 1 << 30), 'from' => $this->from(), 'chat' => ['id' => (int) $chat, 'type' => 'supergroup'], 'text' => $text, 'reply_to_message' => ['message_id' => $messageId, 'text' => html_entity_decode(strip_tags($this->telegram->chats[$chat][$messageId]['text'] ?? ''))]]]);
    }

    /** @param array<string,mixed> $update */
    public function dispatch(array $update): self
    {
        Exceptions::fake();
        app(UpdateProcessor::class)->handle($this->bot->refresh(), ['update_id' => self::$updateId++, ...$update]);
        $reported = array_filter(Exceptions::reported(), fn ($e): bool => array_filter($this->expectedExceptions, fn (string $c): bool => $e instanceof $c) === []);
        if ($reported !== []) {
            throw array_values($reported)[0]; // خطای پنهان‌شده در لاگ، در تست باید دیده شود
        }
        Assert::assertSame([], $this->telegram->violations, 'تلگرام این درخواست را رد می‌کند.');

        return $this;
    }

    /** @return array<int, array{id:int,text:string,media:?string,keyboard:array<string,mixed>|null}> */
    public function messages(?string $chat = null): array
    {
        return $this->telegram->chats[$chat ?? (string) $this->id] ?? [];
    }

    public function screen(): string
    {
        $messages = $this->messages();

        return $messages === [] ? '' : html_entity_decode(strip_tags(end($messages)['text']));
    }

    /** همه پیام‌های چت، برای بررسی اعلان‌هایی که آخرین پیام نیستند. */
    public function history(): string
    {
        return html_entity_decode(strip_tags(implode("\n---\n", array_column($this->messages(), 'text'))));
    }

    /** @return list<string> */
    public function buttons(): array
    {
        $messages = $this->messages();
        $list = [];
        foreach ($messages === [] ? [] : (end($messages)['keyboard']['inline_keyboard'] ?? []) as $row) {
            foreach ($row as $button) {
                $list[] = (string) $button['text'];
            }
        }

        return $list;
    }

    /** آدرس دکمه لینک‌دار */
    public function url(string $label): string
    {
        $messages = $this->messages();
        foreach (end($messages)['keyboard']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                if (isset($button['url']) && str_contains((string) $button['text'], $label)) {
                    return (string) $button['url'];
                }
            }
        }
        Assert::fail("دکمه لینک‌دار «{$label}» نیست: ".implode(' | ', $this->buttons()));
    }

    public function see(string ...$needles): self
    {
        foreach ($needles as $needle) {
            Assert::assertStringContainsString($needle, $this->screen()."\n".implode("\n", $this->buttons()));
        }

        return $this;
    }

    public function dontSee(string ...$needles): self
    {
        foreach ($needles as $needle) {
            Assert::assertStringNotContainsString($needle, $this->screen()."\n".implode("\n", $this->buttons()));
        }

        return $this;
    }

    public function user(): User
    {
        return User::query()->where('bot_id', $this->bot->id)->where('telegram_id', $this->id)->firstOrFail();
    }

    /** @param array<string,mixed> $message */
    private function message(array $message): self
    {
        return $this->dispatch(['message' => ['message_id' => random_int(1, 1 << 30), 'from' => $this->from(), 'chat' => ['id' => $this->id, 'type' => 'private'], ...$message]]);
    }

    /** @return array<string,mixed> */
    private function from(): array
    {
        return ['id' => $this->id, 'is_bot' => false, 'first_name' => $this->name, 'username' => 'user'.$this->id];
    }
}
