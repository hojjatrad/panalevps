<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** هدرهای امنیتی همه صفحه‌ها. اسکریپت بدون nonce اجرا نمی‌شود، پس تزریق کد (XSS) بی‌اثر می‌ماند. */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        app()->instance('csp-nonce', $nonce);
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        $html = str_contains((string) $response->headers->get('Content-Type'), 'text/html');
        if (! $html || $response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return $response;
        }
        $mini = $request->is('tg/*', 'miniapp', 'miniapp/*');
        // مینی‌اپ داخل نسخه وب تلگرام در iframe باز می‌شود؛ بقیه صفحه‌ها در سایت دیگری قابل جاسازی نیستند
        $own = (string) config('platform.frame_ancestors', "'self'");
        $ancestors = $mini && $own !== '*' ? $own.' https://web.telegram.org https://webk.telegram.org https://webz.telegram.org' : $own;
        $hot = app()->environment('local') && is_file(public_path('hot')) ? ' '.rtrim((string) file_get_contents(public_path('hot'))).' ws:' : '';
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'", "script-src 'self' 'nonce-{$nonce}'".$hot, "style-src 'self' 'unsafe-inline'".$hot, "img-src 'self' data: blob: https:", "font-src 'self' data:", "connect-src 'self'".$hot,
            'form-action *', "base-uri 'self'", "object-src 'none'", 'frame-ancestors '.$ancestors, // فرم بانک به دامنه بانک ارسال می‌شود
        ]));

        return $response;
    }
}
