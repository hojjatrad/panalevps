<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Rest\InfoController;
use App\Http\Controllers\Api\Rest\ResourceController;
use App\Http\Controllers\Api\Rest\ShopController;
use Illuminate\Support\Facades\Route;

/** Client API: نرم‌افزار اختصاصی و مینی‌اپ. مستندات: /docs/client */
Route::prefix('client/v1')->name('client.')->group(require __DIR__.'/client.php');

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
