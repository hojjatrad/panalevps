<?php

declare(strict_types=1);

namespace App\Telegram\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use stdClass;

final class HttpTransport implements Transport
{
    /** @return array<string,string> پروکسی اختیاری برای هاستی که تلگرام در آن بسته است */
    public static function options(): array
    {
        $proxy = (string) config('platform.telegram.proxy');

        return $proxy !== '' ? ['proxy' => $proxy] : [];
    }

    public function send(string $baseUrl, string $token, string $method, array $params): array
    {
        $request = Http::baseUrl("{$baseUrl}/bot{$token}/")->connectTimeout(6)->timeout((int) config('platform.telegram.timeout', 20))->acceptJson();
        $request->withOptions(self::options());
        $files = array_filter($params, fn ($v): bool => $v instanceof InputFile);
        try {
            if ($files !== []) {
                foreach ($files as $key => $file) {
                    $request->attach($key, $file->body(), $file->name);
                    unset($params[$key]);
                }
                $params = array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $params);

                return (array) $request->timeout(120)->post($method, $params)->json();
            }

            return (array) $request->asJson()->post($method, $params === [] ? new stdClass : $params)->json();
        } catch (ConnectionException $e) {
            // توکن در آدرس است و نباید در لاگ بیاید
            return ['ok' => false, 'error_code' => 0, 'description' => str_replace(array_filter([$token, (string) config('platform.telegram.proxy')]), '***', $e->getMessage())];
        }
    }
}
