<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\Notify\Notifier;
use App\Services\Security\ClientAuthService;
use App\Services\Security\ClientSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ورود Client API؛ بقیه درخواست با تنظیمات، متن‌ها و زبان ربات همان کاربر اجرا می‌شود. */
final class ClientApi
{
    public function __construct(private readonly ClientAuthService $auth, private readonly Notifier $notifier) {}

    public function handle(Request $request, Closure $next, string $scope = 'any'): Response
    {
        $session = $this->auth->resolve((string) $request->bearerToken(), (string) $request->ip()) ?? throw ApiException::unauthenticated();
        if ($scope === 'owner' && ! $session->isOwner()) {
            throw new ApiException('این بخش فقط با حساب اصلی مشتری در دسترس است.', 'owner_only', 403);
        }
        app()->instance(ClientSession::class, $session);

        return $this->notifier->inBot($session->user->bot, $session->user->locale, fn (): Response => $next($request));
    }
}
