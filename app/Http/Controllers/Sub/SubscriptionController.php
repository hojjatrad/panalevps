<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sub;

use App\Repositories\ServiceRepository;
use App\Services\Media\QrRenderer;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SubscriptionController
{
    public function __invoke(Request $request, SubscriptionService $subscriptions, QrRenderer $qr, ServiceRepository $services, string $token): Response
    {
        $service = $services->byToken($token);
        if ($service === null || $service->bot === null) {
            abort(404);
        }
        // مرورگر صفحه خوانا می‌بیند و برنامه VPN خروجی خام می‌گیرد
        if ($this->isBrowser($request)) {
            return response()->view('sub.page', [...$subscriptions->page($service), 'qr' => base64_encode((string) $qr->png($service->subscriptionUrl(), 6, 2))])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
        }
        $result = $subscriptions->render($service, mb_substr((string) $request->userAgent(), 0, 200));

        return response($result['body'], 200, [...$result['headers'], 'Cache-Control' => 'no-store']);
    }

    private function isBrowser(Request $request): bool
    {
        return str_contains((string) $request->header('Accept'), 'text/html') && preg_match('/Mozilla|Safari|Chrome|Firefox/i', (string) $request->userAgent()) === 1 && preg_match('/clash|v2ray|sing-?box|hiddify|stash|shadowrocket|surge|streisand|happ|nekobox|foxray|v2box/i', (string) $request->userAgent()) !== 1;
    }
}
