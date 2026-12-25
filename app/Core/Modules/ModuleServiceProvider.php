<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Core\Hooks\Hooks;
use App\Panel\ResourceRegistry;
use App\Telegram\BotRouter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;

/** پایه سرویس‌پروایدر ماژول‌ها؛ مایگریشن، مسیرها و ترجمه‌ها را از پوشه خود ماژول ثبت می‌کند. */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /** @var list<class-string<\App\Panel\Resource>> صفحه‌های CRUD ماژول در پنل */
    protected array $resources = [];

    final public function boot(): void
    {
        $path = $this->modulePath();
        if (is_dir($path.'/database/migrations')) {
            $this->loadMigrationsFrom($path.'/database/migrations');
        }
        if (is_dir($path.'/lang')) {
            $this->loadTranslationsFrom($path.'/lang', $this->id());
        }
        if (is_file($path.'/routes.php') && ! $this->app->routesAreCached()) {
            Route::group([], $path.'/routes.php');
        }
        $this->app->make(ResourceRegistry::class)->register(...$this->resources);
        $this->bot($this->app->make(BotRouter::class));
        $this->hooks($this->app->make(Hooks::class));
        $this->booted_();
    }

    /** ثبت دستورها و دکمه‌های ربات. */
    protected function bot(BotRouter $router): void {}

    protected function hooks(Hooks $hooks): void {}

    protected function booted_(): void {}

    protected function id(): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', basename($this->modulePath())));
    }

    protected function modulePath(): string
    {
        return dirname((string) (new ReflectionClass($this))->getFileName(), 2);
    }
}
