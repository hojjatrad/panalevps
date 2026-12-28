<?php

declare(strict_types=1);

use App\Core\Environment\Environment;
use App\Services\System\HealthService;
use Illuminate\Support\Facades\DB;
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
$task('reservations')->everyMinute();
$task('rates')->everyTenMinutes();
$task('backup', 60)->hourly();
$task('tiers')->dailyAt('01:20');
$task('cleanup', 60)->dailyAt('01:40');

/*
 * صف کارها. روی هاست، کارگر همین کران است. روی سرور، Supervisor کارگر دائمی دارد و کران فقط وقتی کمک می‌کند که
 * آن کارگرها از کار افتاده باشند؛ پس خراب شدن Supervisor فروش را متوقف نمی‌کند.
 */
$worker = function (string $connection, Closure $needed): void {
    $event = Schedule::command(rtrim('queue:work '.$connection).' --queue=telegram,default --stop-when-empty --max-time=55 --tries=3 --timeout=50')->everyMinute()->withoutOverlapping(3)->when($needed);
    Environment::canExec('proc_open') && $event->runInBackground();
};
if (config('queue.default') !== 'sync') {
    $worker('', fn (): bool => config('platform.queue_worker') === 'cron' || HealthService::queueStalled());
}
if (config('queue.default') === 'redis') {
    // کارهایی که هنگام قطع بودن Redis در دیتابیس صف شده‌اند جا نمی‌مانند
    $worker('database', fn (): bool => DB::table('jobs')->exists());
}
