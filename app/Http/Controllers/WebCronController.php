<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\System\Installer;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/** کران وب: برای هاستی که کران‌جاب ندارد، یک سرویس بیرونی (مثل cron-job.org) هر دقیقه این آدرس را باز می‌کند. */
final class WebCronController
{
    public function __invoke(string $token): Response
    {
        abort_unless(hash_equals(Installer::cronToken(), $token), 404);
        // فراخوانی همزمان یا پشت سر هم، کارها را دوبار اجرا نمی‌کند
        if (Cache::add('web-cron', 1, 50)) {
            defer(function (): void {
                ignore_user_abort(true);
                @set_time_limit(280);
                Artisan::call('schedule:run');
            })->always();
        }

        return response('ok', 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}
