<?php

declare(strict_types=1);

namespace App\Services\System;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * روی هاست، کارگر دائمی صف وجود ندارد و کران دقیقه‌ای یک بار اجرا می‌شود. برای این که سرویس بعد از پرداخت همان لحظه
 * تحویل شود، درخواستی که کاری به صف داده، بعد از بسته شدن پاسخ مرورگر چند ثانیه خودش صف را خالی می‌کند.
 * کران همچنان هر دقیقه بقیه کارها و تلاش‌های دوباره را انجام می‌دهد.
 */
final class QueueDrainer
{
    private const SECONDS = 25;

    private bool $scheduled = false;

    public static function register(Application $app): void
    {
        if ($app->runningInConsole() || config('platform.queue_worker') !== 'cron' || in_array(config('queue.default'), ['sync', 'null'], true) || ! self::canDetach()) {
            return;
        }
        $self = new self;
        // آپدیت تلگرام خودش بعد از پاسخ پردازش می‌شود؛ پس نوبت خالی کردن صف باید بعد از آن ثبت شود، نه هنگام بالا آمدن برنامه
        Event::listen(JobQueued::class, function () use ($self, $app): void {
            if (! $self->scheduled) {
                $self->scheduled = true;
                $app->terminating(function () use ($self): void {
                    $self->scheduled = false;
                    $self->drain();
                });
            }
        });
    }

    /** بدون این تابع‌ها مرورگر تا پایان کار منتظر می‌ماند؛ آن‌وقت صف فقط با کران اجرا می‌شود. */
    private static function canDetach(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    private function drain(): void
    {
        $lock = Cache::lock('queue-drain', self::SECONDS + 60);
        if (! $lock->get()) {
            return; // درخواست دیگری همین حالا مشغول خالی کردن صف است و این کار را هم برمی‌دارد
        }
        try {
            ignore_user_abort(true);
            @set_time_limit(self::SECONDS + 60);
            Artisan::call('queue:work', ['--queue' => 'telegram,default', '--stop-when-empty' => true, '--max-time' => self::SECONDS, '--tries' => 3, '--timeout' => 0, '--sleep' => 0]);
        } catch (Throwable $e) {
            report($e); // کران دقیقه بعد دوباره تلاش می‌کند
        } finally {
            $lock->release();
        }
    }
}
