<?php

declare(strict_types=1);

namespace App\Core\Hooks;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * نقاط اتصال برای ماژول‌ها. ماژول بدون تغییر هسته رفتار را اضافه می‌کند (on) یا مقداری را عوض می‌کند (filter).
 */
final class Hooks
{
    /** @var array<string, array<int, list<callable>>> */
    private array $listeners = [];

    /** @var array<string, bool> */
    private array $sorted = [];

    public function on(string $name, callable $callback, int $priority = 10): void
    {
        $this->listeners[$name][$priority][] = $callback;
        unset($this->sorted[$name]);
    }

    /** خطای یک ماژول نباید خرید کاربر را متوقف کند؛ ثبت می‌شود و اجرا ادامه پیدا می‌کند. */
    public function fire(string $name, mixed ...$args): void
    {
        foreach ($this->callbacks($name) as $callback) {
            try {
                $callback(...$args);
            } catch (Throwable $e) {
                Log::error("hook [{$name}] failed: ".$e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /** برخلاف fire، خطا در filter بالا می‌رود چون روی قیمت و مجوزها اثر دارد. */
    public function filter(string $name, mixed $value, mixed ...$args): mixed
    {
        foreach ($this->callbacks($name) as $callback) {
            $value = $callback($value, ...$args);
        }

        return $value;
    }

    public function has(string $name): bool
    {
        return ! empty($this->listeners[$name]);
    }

    /** @return list<Closure|callable> */
    private function callbacks(string $name): array
    {
        if (empty($this->listeners[$name])) {
            return [];
        }
        if (! isset($this->sorted[$name])) {
            ksort($this->listeners[$name]);
            $this->sorted[$name] = true;
        }

        return array_merge(...array_values($this->listeners[$name]));
    }
}
