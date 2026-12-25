<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\System\Installer;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** تا پیش از پایان نصب، همه صفحه‌ها به نصب‌کننده می‌روند. */
final class EnsureInstalled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Installer::installed()) {
            return $next($request);
        }
        if ((string) config('app.key') === '') {
            // لایه‌های وب هنگام پایان درخواست به کلید نیاز دارند؛ کلید واقعی را نصب‌کننده می‌سازد
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        return $request->expectsJson() || $request->is('api/*', 'hooks/*') ? response()->json(['message' => 'نصب هنوز کامل نشده است.', 'error' => 'not_installed'], 503) : new RedirectResponse($request->getBasePath().'/install');
    }
}
