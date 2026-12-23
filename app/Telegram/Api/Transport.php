<?php

declare(strict_types=1);

namespace App\Telegram\Api;

interface Transport
{
    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed> پاسخ خام تلگرام
     */
    public function send(string $baseUrl, string $token, string $method, array $params): array;
}
