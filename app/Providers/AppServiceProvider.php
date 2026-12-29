<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Environment\Environment;
use App\Core\Environment\TrustedProxies;
use App\Core\Hooks\Hooks;
use App\Core\Modules\ModuleManager;
use App\Core\Settings\Settings;
use App\Core\Settings\SettingsSchema;
use App\Listeners\BotEvents;
use App\Listeners\GrowthEvents;
use App\Panel\ResourceRegistry;
use App\Payments\GatewayRegistry;
use App\Services\ActivityLogger;
use App\Services\Integrations\WebhookDispatcher;
use App\Services\System\QueueDrainer;
use App\Services\System\QueueGuard;
use App\Telegram\Api\HttpTransport;
use App\Telegram\Api\Transport;
use App\Telegram\BotRouter;
use App\Telegram\Routes;
use App\Telegram\Support\BotText;
use App\Vpn\PanelRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Environment::applyDrivers($this->app->make('config'));
        foreach ([Hooks::class, SettingsSchema::class, PanelRegistry::class, GatewayRegistry::class, ResourceRegistry::class, BotRouter::class] as $class) {
            $this->app->singleton($class);
        }
        // این دو وضعیت درخواست جاری را نگه می‌دارند و بین کارهای صف نباید مشترک بمانند
        foreach ([Settings::class, BotText::class, ActivityLogger::class] as $class) {
            $this->app->scoped($class);
        }
        $this->app->bind(Transport::class, HttpTransport::class);
        $this->app->singleton(ModuleManager::class, fn ($app) => new ModuleManager($app, (string) config('platform.modules_path'), (string) config('platform.modules_state')));
        $this->app->make(ModuleManager::class)->register();
    }

    public function boot(): void
    {
        Model::preventLazyLoading($this->app->environment('testing') && (bool) config('platform.strict_lazy'));
        // وضعیت نصب به‌روزرسانی در حالت تعمیر هم باید خوانده شود تا نوار پیشرفت کار کند
        PreventRequestsDuringMaintenance::except([trim((string) config('platform.panel_path'), '/').'/updates/progress']);
        Routes::register($this->app->make(BotRouter::class));
        $hooks = $this->app->make(Hooks::class);
        BotEvents::register($hooks);
        GrowthEvents::register($hooks);
        WebhookDispatcher::register($hooks);
        QueueDrainer::register($this->app);
        QueueGuard::register($this->app);
        $this->app->make(ResourceRegistry::class)->register(...config('resources', []));
        // پشت Cloudflare یا پروکسی، آی‌پی واقعی کاربر از سرآیندها خوانده می‌شود. از config خوانده می‌شود چون env پس از config:cache خالی است
        TrustProxies::at(TrustedProxies::resolve((string) config('platform.trusted_proxies')));
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
        RateLimiter::for('login', fn (Request $r) => [Limit::perMinute(6)->by('ip:'.$r->ip()), Limit::perMinute(6)->by('u:'.mb_strtolower((string) ($r->input('email') ?? $r->input('username'))))]);
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->bearerToken() ? 't:'.sha1($r->bearerToken()) : 'ip:'.$r->ip()));
        // اینترنت همراه ایران یک آی‌پی را بین کاربران زیادی تقسیم می‌کند؛ پس سقف آی‌پی بازتر و سقف هر نام کاربری تنگ است
        RateLimiter::for('client-login', fn (Request $r) => [Limit::perMinute(40)->by('cip:'.$r->ip()), ...($r->filled('username') ? [Limit::perMinute(6)->by('cu:'.mb_strtolower((string) $r->input('username')))] : [])]);
        RateLimiter::for('sub', fn (Request $r) => Limit::perMinute(60)->by('ip:'.$r->ip()));
    }
}
