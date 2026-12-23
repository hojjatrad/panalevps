<?php

declare(strict_types=1);

namespace App\Vpn\Detect;

use Illuminate\Http\Client\Response;

/** پاسخ مسیرهای بررسی‌شده روی یک آدرس. */
final class ProbeResults
{
    /** @param array<string, Response|null> $responses */
    public function __construct(private readonly array $responses) {}

    public function status(string $path): int
    {
        return ($this->responses[$path] ?? null)?->status() ?? 0;
    }

    /** @return array<mixed> */
    public function json(string $path): array
    {
        $response = $this->responses[$path] ?? null;
        $json = $response?->json();

        return is_array($json) ? $json : [];
    }

    public function body(string $path): string
    {
        return (string) ($this->responses[$path] ?? null)?->body();
    }

    public function header(string $path, string $name): string
    {
        return (string) ($this->responses[$path] ?? null)?->header($name);
    }

    /** مسیر وجود دارد و احراز هویت می‌خواهد (یا باز است). */
    public function exists(string $path): bool
    {
        return in_array($this->status($path), [200, 401, 403, 405, 422], true);
    }

    public function isJson(string $path): bool
    {
        return str_contains($this->header($path, 'Content-Type'), 'json');
    }

    public function reachable(): bool
    {
        foreach ($this->responses as $response) {
            if ($response !== null) {
                return true;
            }
        }

        return false;
    }
}
