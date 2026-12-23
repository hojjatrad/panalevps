<?php

declare(strict_types=1);

use App\Core\Environment\Environment;
use Illuminate\Support\Facades\Schedule;

/*
 * زمان‌بندی همه کارها. کافی است «php artisan schedule:run» هر دقیقه اجرا شود.
 * اگر هاست proc_open داشته باشد کارها جدا و موازی اجرا می‌شوند، وگرنه پشت سر هم.
 */
$task = function (string $name, int $lock = 10) {
    $event = Schedule::command('panel:run '.$name)->withoutOverlapping($lock);

    return Environment::canExec('proc_open') ? $event->runInBackground() : $event;
};

$task('pulse', 2)->everyMinute();
$task('payments')->everyMinute();
$task('broadcasts')->everyMinute();
$task('recover')->everyFiveMinutes();
$task('servers')->everyFiveMinutes();
$task('usage', 20)->everyTenMinutes();
$task('reminders', 20)->everyTenMinutes();
$task('renew', 20)->everyFifteenMinutes();
$task('rates')->everyTenMinutes();
$task('backup', 60)->hourly();
$task('tiers')->dailyAt('01:20');
$task('cleanup', 60)->dailyAt('01:40');

// روی هاست، کارگر صف با همین کران اجرا می‌شود؛ روی سرور Supervisor این کار را می‌کند
if (config('platform.queue_worker') === 'cron' && config('queue.default') !== 'sync') {
    $worker = Schedule::command('queue:work --queue=telegram,default --stop-when-empty --max-time=55 --tries=3 --timeout=50')->everyMinute()->withoutOverlapping(3);
    Environment::canExec('proc_open') && $worker->runInBackground();
}
