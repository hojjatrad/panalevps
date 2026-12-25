<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Client\AccountController;
use App\Http\Controllers\Api\Client\AuthController;
use App\Http\Controllers\Api\Client\OrderController;
use App\Http\Controllers\Api\Client\RewardController;
use App\Http\Controllers\Api\Client\ServiceController;
use App\Http\Controllers\Api\Client\SupportController;
use App\Http\Controllers\Api\Client\WalletController;
use App\Http\Controllers\Api\Rest\InfoController;
use App\Http\Controllers\Api\Rest\ResourceController;
use App\Http\Controllers\Api\Rest\ShopController;
use Illuminate\Support\Facades\Route;

/** Client API: نرم‌افزار اختصاصی و مینی‌اپ. مستندات: /docs/client */
Route::prefix('client/v1')->name('client.')->group(function (): void {
    Route::middleware('throttle:client-login')->group(function (): void {
        Route::post('auth/login', [AuthController::class, 'login'])->name('login');
        Route::post('auth/telegram', [AuthController::class, 'telegram'])->name('telegram');
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('refresh');
    });
    Route::get('config', [AccountController::class, 'config'])->middleware('throttle:api')->name('config');

    // حساب یک سرویس هم به این بخش دسترسی دارد، ولی فقط همان سرویس را می‌بیند
    Route::middleware(['throttle:api', 'client'])->whereNumber('id')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('devices', [AuthController::class, 'devices'])->name('devices');
        Route::delete('devices/{id}', [AuthController::class, 'removeDevice'])->name('devices.remove');
        Route::get('logins', [AuthController::class, 'history'])->name('logins');
        Route::get('me', [AccountController::class, 'me'])->name('me');
        Route::put('password', [AccountController::class, 'password'])->name('password');
        Route::get('notices', [AccountController::class, 'notices'])->name('notices');
        Route::get('help', [SupportController::class, 'help'])->name('help');

        Route::get('servers', [ServiceController::class, 'servers'])->name('servers');
        Route::get('services', [ServiceController::class, 'index'])->name('services');
        Route::prefix('services/{id}')->controller(ServiceController::class)->name('services.')->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::get('configs', 'configs')->name('configs');
            Route::get('plans', 'plans')->name('plans');
            Route::post('toggle', 'toggle')->name('toggle');
            Route::post('auto-renew', 'autoRenew')->middleware('client:owner')->name('auto-renew');
            Route::post('rename', 'rename')->name('rename');
            Route::post('revoke', 'revoke')->name('revoke');
            Route::get('protocols', 'protocols')->name('protocols');
            Route::post('protocol', 'switchProtocol')->name('protocol');
        });

        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::prefix('orders/{id}')->controller(OrderController::class)->name('orders.')->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::get('invoice', 'invoice')->name('invoice');
            Route::get('invoice/link', 'invoiceLink')->name('invoice.link');
            Route::post('coupon', 'coupon')->name('coupon');
            Route::post('pay', 'pay')->name('pay');
            Route::delete('/', 'cancel')->name('cancel');
        });
        Route::prefix('payments/{id}')->controller(WalletController::class)->name('payments.')->group(function (): void {
            Route::get('/', 'payment')->name('show');
            Route::post('check', 'check')->name('check');
            Route::post('receipt', 'receipt')->name('receipt');
            Route::post('txid', 'txid')->name('txid');
            Route::delete('/', 'cancel')->name('cancel');
        });
    });

    // فقط صاحب حساب: مینی‌اپ یا حسابی که برای همه سرویس‌های مشتری است
    Route::middleware(['throttle:api', 'client:owner'])->whereNumber('id')->group(function (): void {
        Route::get('shop', [OrderController::class, 'shop'])->name('shop');
        Route::get('products/{id}', [OrderController::class, 'product'])->name('product');
        Route::get('products/{id}/quote', [OrderController::class, 'quote'])->name('product.quote');
        Route::get('orders', [OrderController::class, 'index'])->name('orders');
        Route::get('referral', [AccountController::class, 'referral'])->name('referral');
        Route::get('notifications', [AccountController::class, 'notifications'])->name('notifications');
        Route::put('notifications', [AccountController::class, 'saveNotifications'])->name('notifications.save');

        Route::prefix('services/{id}')->controller(ServiceController::class)->name('services.')->group(function (): void {
            Route::get('locations', 'locations')->name('locations');
            Route::post('transfer', 'transfer')->name('transfer');
            Route::delete('/', 'destroy')->name('delete');
            Route::get('account', 'account')->name('account');
            Route::post('account', 'updateAccount')->name('account.update');
        });
        Route::prefix('wallet')->controller(WalletController::class)->name('wallet.')->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::get('transactions', 'transactions')->name('transactions');
            Route::get('methods', 'methods')->name('methods');
            Route::post('top-up', 'topUp')->name('top-up');
            Route::post('gift', 'gift')->name('gift');
            Route::post('points', 'points')->name('points');
            Route::post('transfer', 'transfer')->name('transfer');
        });
        Route::prefix('tickets')->controller(SupportController::class)->name('tickets.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{id}', 'show')->name('show');
            Route::post('{id}/messages', 'reply')->name('reply');
            Route::post('{id}/close', 'close')->name('close');
            Route::post('{id}/rate', 'rate')->name('rate');
        });
        Route::get('rewards', [RewardController::class, 'index'])->name('rewards');
        Route::post('rewards/{id}/claim', [RewardController::class, 'claim'])->name('rewards.claim');
    });
});

/** REST API با کلید: فروش از راه سایت یا نماینده، و خواندن و تغییر بخش‌های پنل. مستندات: /docs/api */
Route::prefix('v1')->name('rest.')->group(function (): void {
    Route::prefix('shop')->middleware('rest:sell')->controller(ShopController::class)->name('shop.')->group(function (): void {
        Route::get('products', 'products')->name('products');
        Route::post('customers', 'saveCustomer')->name('customers.save');
        Route::get('customers/{customer}', 'customer')->where('customer', '.{1,100}')->name('customers.show');
        Route::post('orders', 'order')->name('orders.save');
        Route::get('orders/{ref}/invoice', 'invoice')->where('ref', '.{1,80}')->name('orders.invoice');
        Route::get('orders/{ref}', 'showOrder')->where('ref', '.{1,80}')->name('orders.show');
        Route::get('services', 'services')->name('services');
        Route::get('services/{id}', 'service')->whereNumber('id')->name('services.show');
        Route::post('services/{id}', 'serviceAction')->whereNumber('id')->name('services.action');
    });

    Route::middleware('rest')->group(function (): void {
        Route::get('me', [InfoController::class, 'me'])->name('me');
        Route::get('reports', [InfoController::class, 'report'])->name('reports');
        Route::get('/', [ResourceController::class, 'sections'])->name('sections');
        Route::prefix('{section}')->where(['section' => '[a-z][a-z-]*'])->controller(ResourceController::class)->group(function (): void {
            Route::get('schema', 'schema')->name('schema');
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{id}', 'show')->whereNumber('id')->name('show');
            Route::patch('{id}', 'update')->whereNumber('id')->name('update');
            Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
            Route::post('{id}/toggle', 'toggle')->whereNumber('id')->name('toggle');
            Route::post('{id}/restore', 'restore')->whereNumber('id')->name('restore');
            Route::post('{id}/actions/{action}', 'action')->whereNumber('id')->where('action', '[a-z_]+')->name('action');
        });
    });
});
