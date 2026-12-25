<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Core\Environment\Environment;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;

/**
 * کارگر دائمی فقط هنگام شروع تصمیم می‌گیرد از کدام صف بخواند. اگر بعد از ریبوت سرور Redis دیرتر بالا بیاید یا وسط کار
 * قطع شود، وب در یک صف می‌نویسد و کارگر از صف دیگر می‌خواند. این نگهبان کارگر را در این حالت تمیز می‌بندد تا
 * Supervisor آن را با وضعیت تازه دوباره راه بیندازد.
 */
final class QueueGuard
{
    private const EVERY = 10;

    public static function register(Application $app): void
    {
        if (! $app->runningInConsole()) {
            return;
        }
        $next = time() + self::EVERY;
        Event::listen(Looping::class, function () use ($app, &$next): void {
            if (time() >= $next) {
                $next = time() + self::EVERY;
                if (Environment::driversChanged()) {
                    $app->make('queue.worker')->shouldQuit = true;
                }
            }
        });
    }
}
