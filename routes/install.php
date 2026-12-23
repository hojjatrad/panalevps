<?php

declare(strict_types=1);

use App\Http\Controllers\InstallController;
use App\Http\Middleware\InstallGate;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;

/** نصب‌کننده وب؛ بدون نشست و دیتابیس کار می‌کند و بعد از نصب بسته می‌شود. */
Route::controller(InstallController::class)->prefix('install')->group(function (): void {
    Route::get('ping', 'ping');
    Route::get('/', 'show')->middleware([SecurityHeaders::class, InstallGate::class.':open'])->name('install');
    Route::get('status', 'status')->middleware(InstallGate::class.':status');
    Route::middleware(InstallGate::class)->group(function (): void {
        Route::get('check', 'check');
        Route::post('database', 'database');
        Route::post('site', 'site');
        Route::post('bot', 'bot');
        Route::post('run/{step}', 'run')->where('step', '[a-z]+');
    });
});
