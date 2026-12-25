<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\System\Installer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * نصب‌کننده فقط در مرورگری که اول باز شده کار می‌کند؛ تا کسی که زودتر آدرس را پیدا کرده نتواند سایت را به نام خودش نصب کند.
 * بعد از پایان نصب، همه مسیرها بسته می‌شوند.
 */
final class InstallGate
{
    private const COOKIE = 'install_token';

    public function __construct(private readonly Installer $installer) {}

    public function handle(Request $request, Closure $next, string $mode = 'step'): Response
    {
        $token = (string) $request->cookies->get(self::COOKIE);
        if (Installer::installed() && ! ($mode === 'status' && $this->installer->owns($token))) {
            return $request->expectsJson() ? response()->json(['message' => 'نصب قبلاً کامل شده است.'], 404) : redirect('/');
        }
        if ($mode === 'open') {
            if (! $this->installer->owns($token)) {
                $token = $this->installer->claim() ?? '';
            }
            $request->attributes->set('install_token', $token);
            /** @var Response $response */
            $response = $next($request);
            $token !== '' && $response->headers->setCookie(Cookie::create(self::COOKIE, $token, time() + 86400, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT));
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }
        // سرآیند جدا از کوکی، جلوی ارسال از سایت دیگر (CSRF) را می‌گیرد
        if (! $this->installer->owns($token) || ! hash_equals($token, (string) $request->header('X-Install-Token'))) {
            return response()->json(['message' => 'نصب در مرورگر دیگری شروع شده است. صفحه را دوباره باز کنید.', 'error' => 'locked'], 403);
        }

        return $next($request);
    }
}
