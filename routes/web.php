<?php

declare(strict_types=1);

use App\Http\Controllers\DocsController;
use App\Http\Controllers\Panel\AuthController;
use App\Http\Controllers\Panel\DashboardController;
use App\Http\Controllers\Panel\FileController;
use App\Http\Controllers\Panel\HelpController;
use App\Http\Controllers\Panel\InvoiceController;
use App\Http\Controllers\Panel\MenuController;
use App\Http\Controllers\Panel\ModuleController;
use App\Http\Controllers\Panel\PriceController;
use App\Http\Controllers\Panel\ProfileController;
use App\Http\Controllers\Panel\ReportController;
use App\Http\Controllers\Panel\ResellerWalletController;
use App\Http\Controllers\Panel\ResourceController;
use App\Http\Controllers\Panel\ServerController;
use App\Http\Controllers\Panel\SettingsController;
use App\Http\Controllers\Panel\SystemController;
use App\Http\Controllers\Panel\TextController;
use App\Http\Controllers\Panel\TicketController;
use App\Http\Controllers\Panel\UserController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PanelAuth;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::get('media/{path}', [FileController::class, 'media'])->where('path', '[A-Za-z0-9-]+/[a-z0-9]+\.(jpg|png|webp|gif|mp4|pdf|zip|apk)')->name('media')->withoutMiddleware('web');

Route::prefix((string) config('platform.panel_path'))->name('panel.')->middleware(HandleInertiaRequests::class)->group(function (): void {
    Route::controller(AuthController::class)->group(function (): void {
        Route::middleware('guest:admin')->group(function (): void {
            Route::get('login', 'show')->name('login');
            Route::post('login', 'login')->middleware('throttle:login');
            Route::get('login/verify', 'challenge')->name('challenge');
            Route::post('login/verify', 'verify')->middleware('throttle:15,1');
        });
        Route::get('login/telegram', 'telegram')->name('telegram')->middleware('throttle:20,1');
    });

    Route::middleware([PanelAuth::class, AuthenticateSession::class])->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', DashboardController::class)->name('home');
        Route::post('layout', [DashboardController::class, 'layout'])->name('layout');
        Route::post('preference', [DashboardController::class, 'preference'])->name('preference');
        Route::get('search', [ResourceController::class, 'search'])->name('search');

        Route::prefix('r/{key}')->where(['key' => '[a-z0-9-]+', 'id' => '\d+', 'log' => '\d+', 'action' => '[a-z0-9_-]+'])->controller(ResourceController::class)->group(function (): void {
            Route::get('/', 'index')->name('resource');
            Route::post('/', 'save')->name('resource.store');
            Route::get('create', 'form')->name('resource.create');
            Route::get('export', 'export')->name('resource.export');
            Route::post('import', 'import')->name('resource.import');
            Route::post('reorder', 'reorder')->name('resource.reorder');
            Route::post('bulk', 'bulk')->name('resource.bulk');
            Route::get('{id}/edit', 'form')->name('resource.edit');
            Route::put('{id}', 'save')->name('resource.update');
            Route::delete('{id}', 'trash')->name('resource.trash');
            Route::delete('{id}/force', 'destroy')->name('resource.destroy');
            Route::post('{id}/toggle', 'toggle')->name('resource.toggle');
            Route::post('{id}/restore', 'restore')->name('resource.restore');
            Route::post('{id}/duplicate', 'duplicate')->name('resource.duplicate');
            Route::get('{id}/history', 'history')->name('resource.history');
            Route::post('{id}/revert/{log}', 'revert')->name('resource.revert');
            Route::post('{id}/action/{action}', 'action')->name('resource.action');
        });

        Route::get('orders/{id}/invoice', InvoiceController::class)->whereNumber('id')->name('invoice');
        Route::get('users/pick', [UserController::class, 'pick'])->name('users.pick');
        Route::get('users/{id}', [UserController::class, 'show'])->whereNumber('id')->name('user');

        Route::controller(ServerController::class)->prefix('servers')->group(function (): void {
            Route::get('connect', 'connect')->name('servers.connect');
            Route::post('detect', 'detect')->name('servers.detect')->middleware('throttle:30,1');
            Route::post('/', 'store')->name('servers.store');
            Route::get('{id}', 'show')->whereNumber('id')->name('server');
            Route::get('{id}/unclaimed', 'unclaimed')->whereNumber('id')->name('server.unclaimed');
            Route::post('{id}/import', 'import')->whereNumber('id')->name('server.import');
        });

        Route::controller(TicketController::class)->prefix('tickets')->whereNumber('id')->group(function (): void {
            Route::get('{id?}', 'index')->name('tickets');
            Route::post('{id}/reply', 'reply')->name('tickets.reply');
            Route::post('{id}', 'update')->name('tickets.update');
        });

        Route::controller(MenuController::class)->prefix('menu')->group(function (): void {
            Route::get('/', 'show')->name('menu');
            Route::post('arrange', 'arrange')->name('menu.arrange');
            Route::post('customize', 'customize')->name('menu.customize');
            Route::post('reset', 'reset')->name('menu.reset');
        });

        Route::get('texts', [TextController::class, 'show'])->name('texts');
        Route::post('texts', [TextController::class, 'save'])->name('texts.save');
        Route::post('settings/reset', [SettingsController::class, 'reset'])->name('settings.reset');
        Route::get('settings/{group?}', [SettingsController::class, 'show'])->name('settings');
        Route::post('settings/{group}', [SettingsController::class, 'save'])->name('settings.save');
        Route::get('prices', [PriceController::class, 'show'])->name('prices');
        Route::post('prices', [PriceController::class, 'save'])->name('prices.save');
        Route::get('reports', ReportController::class)->name('reports');
        Route::get('help', [HelpController::class, 'index'])->name('guide');
        Route::get('reseller-wallets', [ResellerWalletController::class, 'index'])->name('reseller-wallets');
        Route::get('reseller-wallets/{id}', [ResellerWalletController::class, 'show'])->whereNumber('id')->name('reseller-wallets.show');

        Route::controller(ModuleController::class)->prefix('modules')->group(function (): void {
            Route::get('/', 'show')->name('modules');
            Route::post('/', 'upload')->name('modules.upload');
            Route::post('{id}/install', 'install')->name('modules.install');
            Route::post('{id}/license', 'activate')->name('modules.license');
            Route::post('{id}/toggle', 'toggle')->name('modules.toggle');
            Route::delete('{id}', 'remove')->name('modules.remove');
        });

        Route::controller(SystemController::class)->group(function (): void {
            Route::get('health', 'health')->name('health');
            Route::post('health/clear', 'clear')->name('health.clear');
            Route::get('backups', 'backups')->name('backups');
            Route::post('backups', 'backup')->name('backups.create');
            Route::post('backups/restore', 'restore')->name('backups.restore');
            Route::get('backups/{id}/download', 'download')->whereNumber('id')->name('backups.download');
            Route::post('backups/{id}/send', 'send')->whereNumber('id')->name('backups.send');
            Route::delete('backups/{id}', 'removeBackup')->whereNumber('id')->name('backups.remove');
            Route::get('updates', 'updates')->name('updates');
            Route::get('updates/progress', 'updateProgress')->name('updates.progress');
            Route::post('updates', 'update')->name('updates.install');
            Route::post('updates/reset', 'resetUpdate')->name('updates.reset');
        });

        Route::controller(ProfileController::class)->prefix('profile')->group(function (): void {
            Route::get('/', 'show')->name('profile');
            Route::post('/', 'update')->name('profile.update');
            Route::post('password', 'password')->name('profile.password');
            Route::post('2fa', 'enable')->name('profile.2fa');
            Route::post('2fa/recovery', 'recovery')->name('profile.recovery');
            Route::delete('2fa', 'disable')->name('profile.2fa.disable');
        });

        Route::post('upload', [FileController::class, 'upload'])->name('upload')->middleware('throttle:60,1');
        Route::get('files/receipt/{id}', [FileController::class, 'receipt'])->whereNumber('id')->name('file.receipt');
        Route::get('files/ticket/{id}', [FileController::class, 'ticket'])->whereNumber('id')->name('file.ticket');
        // آدرس ناشناخته داخل پنل، صفحه خطای فارسی خود پنل را نشان می‌دهد
        Route::get('{any}', fn () => abort(404))->where('any', '.*')->name('missing');
    });
});

/** مستندات API؛ با تنظیم api.docs فقط برای مدیران باز می‌ماند. */
Route::controller(DocsController::class)->prefix('docs')->middleware('throttle:60,1')->group(function (): void {
    Route::redirect('/', '/docs/api');
    Route::get('{name}.json', 'json')->where('name', '[a-z]+')->name('docs.json');
    Route::get('{name}/swagger', 'swagger')->where('name', '[a-z]+')->name('docs.swagger');
    Route::get('{name}', 'show')->where('name', '[a-z]+')->name('docs');
});

Route::get('/', fn () => redirect('/'.config('platform.panel_path')));
