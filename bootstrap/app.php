<?php

declare(strict_types=1);

use App\Core\Environment\Environment;
use App\Exceptions\ApiException;
use App\Exceptions\ShopException;
use App\Http\Middleware\ClientApi;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\RestApi;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Support\ApiErrors;
use App\Vpn\PanelException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->group(base_path('routes/hooks.php'));
            Route::group([], base_path('routes/install.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [SecurityHeaders::class], prepend: [EnsureInstalled::class]);
        $middleware->api(prepend: [EnsureInstalled::class]);
        $middleware->alias(['client' => ClientApi::class, 'rest' => RestApi::class]);
        $middleware->redirectGuestsTo(fn (): string => route('panel.login'));
        $middleware->redirectUsersTo(fn (): string => route('panel.home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ShopException::class]);
        $exceptions->report(function (Throwable $e): void {
            Environment::noticeFailure($e);
        });
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia')));

        // خطای قابل فهم (موجودی ناکافی، پنل قطع و …) به‌جای صفحه خطا، پیام بالای همان صفحه می‌شود
        $friendly = function (string $message, int $status, Request $request): ?Response {
            if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return response()->json(['message' => $message, 'error' => $status === 403 ? 'forbidden' : 'rejected'], $status);
            }

            return $request->routeIs('panel.*') && ! $request->isMethod('GET') ? back()->with('error', $message) : null;
        };
        $exceptions->render(fn (ApiException $e): Response => response()->json(['message' => $e->getMessage(), 'error' => $e->error, ...$e->extra], $e->status));
        $exceptions->render(fn (ShopException $e, Request $request): ?Response => $friendly($e->getMessage(), 422, $request));
        $exceptions->render(fn (PanelException $e, Request $request): ?Response => $friendly(trim($e->getMessage().' '.$e->hint), 422, $request));
        // لاراول AuthorizationException را پیش از رسیدن به اینجا به این نوع تبدیل می‌کند
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request): ?Response => $friendly($e->getMessage() ?: 'اجازه این کار را ندارید.', 403, $request));

        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            $status = $response->getStatusCode();
            if ($request->is('api/*')) {
                return ApiErrors::tidy($response, $status);
            }
            if (! $request->routeIs('panel.*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return $response;
            }
            if ($status === 419) {
                return back()->with('error', 'صفحه قدیمی شده بود. لطفاً دوباره امتحان کنید.');
            }
            if (in_array($status, [403, 404, 429, 503], true) || ($status === 500 && ! config('app.debug'))) {
                return Inertia::render('Error', ['status' => $status, 'message' => $status === 403 ? $e->getMessage() : ''])->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();

// در داکر فایل .env داخل یک Volume نگه داشته می‌شود تا با ساخت دوباره ایمیج از بین نرود
if (is_string($directory = getenv('PANALEVPS_ENV_DIR')) && $directory !== '') {
    $app->useEnvironmentPath($directory);
}

return $app;
