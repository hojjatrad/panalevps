<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Telegram\Api\Transport;

/** تلگرام ساختگی: همه درخواست‌ها را ثبت می‌کند و پاسخ موفق یا پاسخ از پیش تعیین‌شده برمی‌گرداند. */
final class FakeTransport implements Transport
{
    /** @var list<array{token:string,method:string,params:array<string,mixed>}> */
    public array $calls = [];

    /** @var array<string, callable(array<string,mixed>):array<string,mixed>> */
    private array $responders = [];

    private int $messageId = 1000;

    /** @param callable(array<string,mixed>):array<string,mixed> $responder */
    public function respond(string $method, callable $responder): void
    {
        $this->responders[$method] = $responder;
    }

    public function send(string $baseUrl, string $token, string $method, array $params): array
    {
        $this->calls[] = ['token' => $token, 'method' => $method, 'params' => $params];
        if (isset($this->responders[$method])) {
            return ($this->responders[$method])($params);
        }

        return ['ok' => true, 'result' => match ($method) {
            'sendMessage', 'sendPhoto', 'sendDocument', 'editMessageText', 'copyMessage', 'sendInvoice' => ['message_id' => ++$this->messageId, 'chat' => ['id' => $params['chat_id'] ?? 0]],
            'getMe' => ['id' => 777, 'is_bot' => true, 'username' => 'test_bot', 'first_name' => 'Test'],
            'getChatMember' => ['status' => 'member'],
            'createForumTopic' => ['message_thread_id' => random_int(10, 99999)],
            default => true,
        }];
    }

    /** @return list<array<string,mixed>> */
    public function sent(string $method): array
    {
        return array_values(array_map(fn (array $c): array => $c['params'], array_filter($this->calls, fn (array $c): bool => $c['method'] === $method)));
    }

    public function clear(): void
    {
        $this->calls = [];
    }
}
