<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Client\FileController;
use App\Http\Controllers\Bot\WebhookController;
use App\Http\Controllers\MiniAppController;
use App\Http\Controllers\Pay\BankSmsController;
use App\Http\Controllers\Pay\PaymentController;
use App\Http\Controllers\Sub\SubscriptionController;
use App\Http\Controllers\WebCronController;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;

/** مسیرهای بدون نشست و CSRF: هرکدام روش احراز هویت خودش را دارد (توکن مخفی، UUID یا امضای درگاه). */
Route::post('bot/{uuid}', WebhookController::class)->whereUuid('uuid')->name('bot.webhook');
// API مینی‌اپ زیر همان مسیر شل: همان مسیرهای /api/client/v1 با آدرس جداگانه
Route::prefix('tg-api/v1')->name('tgclient.')->group(require base_path('routes/client.php'));
Route::get('hooks/cron/{token}', WebCronController::class)->where('token', '[a-f0-9]{40}')->middleware('throttle:10,1')->name('hooks.cron');
Route::post('hooks/sms', BankSmsController::class)->middleware('throttle:60,1')->name('hooks.sms');

// فاکتور و پیوست تیکت با لینک امضاشده و موقت؛ لینک را API فقط به صاحب آن می‌دهد
Route::get('files/{kind}/{id}', FileController::class)->where('kind', 'invoice|attachment')->whereNumber('id')->middleware(['signed', 'throttle:60,1'])->name('signed.file');

Route::middleware(SecurityHeaders::class)->group(function (): void {
    // آدرس اصلی مینی‌اپ: /tg/{bot}. مسیر /miniapp فقط برای دکمه‌های قدیمی ربات باقی مانده است.
    Route::get('tg/{bot}', MiniAppController::class)->whereNumber('bot')->middleware('throttle:60,1')->name('mini.tg');
    Route::get('miniapp/{bot}', MiniAppController::class)->whereNumber('bot')->middleware('throttle:60,1')->name('mini');
    Route::get('sub/{token}', SubscriptionController::class)->where('token', '[A-Za-z0-9]{16,64}')->middleware('throttle:sub')->name('sub');
    Route::prefix('pay/{payment:uuid}')->whereUuid('payment')->middleware('throttle:60,1')->controller(PaymentController::class)->group(function (): void {
        Route::get('go', 'go')->name('payment.go');
        Route::match(['get', 'post'], 'callback', 'callback')->name('payment.callback');
        Route::post('notify', 'notify')->name('payment.notify');
    });
});
