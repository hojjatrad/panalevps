<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\ApiKey;
use App\Services\ActivityLogger;
use App\Services\Integrations\ApiContext;
use App\Services\Notify\Notifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/** ورود REST API با کلید: آی‌پی مجاز، سقف درخواست هر کلید و ثبت تغییرات به نام کلید. */
final class RestApi
{
    /** کلید اشتباه از یک آی‌پی، بعد از این تعداد در دقیقه بی‌پاسخ می‌ماند */
    private const BAD_KEYS = 20;

    public function __construct(private readonly ActivityLogger $activity, private readonly Notifier $notifier) {}

    public function handle(Request $request, Closure $next, string $need = ''): Response
    {
        $ip = (string) $request->ip();
        if (RateLimiter::tooManyAttempts('bad-key:'.$ip, self::BAD_KEYS)) {
            throw new ApiException('درخواست‌ها زیاد است. کمی بعد دوباره امتحان کنید.', 'too_many_requests', 429);
        }
        $key = ApiKey::resolve((string) ($request->bearerToken() ?: $request->header('X-Api-Key', '')));
        if ($key === null) {
            RateLimiter::hit('bad-key:'.$ip);
            throw ApiException::unauthenticated('کلید API فرستاده نشده، اشتباه است یا منقضی شده.');
        }
        if (! empty($key->allowed_ips) && ! IpUtils::checkIp($ip, array_values($key->allowed_ips))) {
            throw new ApiException('این آی‌پی ('.$ip.') اجازه استفاده از این کلید را ندارد.', 'ip_not_allowed', 403);
        }
        $limit = max(1, $key->rate_limit);
        $bucket = 'api-key:'.$key->id;
        $hits = RateLimiter::hit($bucket);
        $headers = ['X-RateLimit-Limit' => (string) $limit, 'X-RateLimit-Remaining' => (string) max(0, $limit - $hits)];
        if ($hits > $limit) {
            return response()->json(['message' => 'سقف درخواست این کلید پر شده است.', 'error' => 'too_many_requests'], 429)->withHeaders([...$headers, 'Retry-After' => (string) RateLimiter::availableIn($bucket)]);
        }
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $context = new ApiContext($key);
        if ($need === 'sell' && ! $key->sells()) {
            throw new ApiException('این کلید اجازه فروش ندارد.', 'forbidden', 403);
        }
        app()->instance(ApiContext::class, $context);
        $this->activity->actingAs('api', $key->id, 'API: '.$key->name);
        try {
            // فروش با قیمت‌ها، تنظیمات و متن‌های همان ربات انجام می‌شود
            /** @var Response $response */
            $response = $need === 'sell' ? $this->notifier->inBot($context->bot(), $context->bot()->locale, fn (): Response => $next($request)) : $next($request);
        } finally {
            $this->activity->clear();
        }
        $response->headers->add($headers);

        return $response;
    }
}
