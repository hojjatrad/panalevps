<?php

declare(strict_types=1);

namespace App\Telegram\Api;

use App\Exceptions\ShopException;
use App\Models\Bot;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class TelegramClient
{
    public function __construct(private readonly string $token, private readonly Transport $transport) {}

    public static function for(Bot $bot): self
    {
        return new self((string) $bot->token, app(Transport::class));
    }

    public static function token(string $token): self
    {
        return new self($token, app(Transport::class));
    }

    /**
     * @param  array<string,mixed>  $params
     *
     * @throws TelegramException
     */
    public function call(string $method, array $params = [], bool $retry = true): mixed
    {
        $params = array_filter($params, fn ($v): bool => $v !== null);
        $response = $this->transport->send((string) config('platform.telegram.api_base'), $this->token, $method, $params);
        if (($response['ok'] ?? false) === true) {
            return $response['result'] ?? true;
        }
        $retryAfter = (int) ($response['parameters']['retry_after'] ?? 0);
        if ($retry && $retryAfter > 0 && $retryAfter <= 3) {
            sleep($retryAfter);

            return $this->call($method, $params, false);
        }
        throw new TelegramException((string) ($response['description'] ?? 'پاسخ نامعتبر از تلگرام'), (int) ($response['error_code'] ?? 0), $retryAfter);
    }

    /** @param array<string,mixed> $extra */
    public function message(int|string $chatId, string $html, array $extra = []): mixed
    {
        return $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true], ...$extra]);
    }

    /** فایل ارسالی کاربر (مثل رسید) را دانلود می‌کند؛ Local Bot API مسیر محلی فایل را برمی‌گرداند. */
    public function download(string $fileId, int $maxBytes = 10_485_760): string
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        if ((int) ($file['file_size'] ?? 0) > $maxBytes) {
            throw new ShopException('حجم فایل بیش از '.intdiv($maxBytes, 1048576).' مگابایت است. فایل کوچک‌تری بفرستید.');
        }
        $path = (string) ($file['file_path'] ?? '');
        if (str_starts_with($path, '/') && is_file($path)) {
            return (string) file_get_contents($path);
        }
        try {
            $response = Http::timeout(60)->withOptions(HttpTransport::options())->get(config('platform.telegram.api_base')."/file/bot{$this->token}/{$path}");
        } catch (ConnectionException) {
            $response = null;
        }
        if ($response === null || ! $response->successful()) {
            throw new ShopException('فایل از تلگرام دریافت نشد. چند لحظه دیگر دوباره بفرستید.');
        }

        return $response->body();
    }
}
