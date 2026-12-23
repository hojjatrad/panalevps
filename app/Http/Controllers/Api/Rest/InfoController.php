<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rest;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Services\Integrations\ApiContext;
use App\Services\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** مشخصات کلید و گزارش‌ها. */
final class InfoController
{
    public function me(ApiContext $api): JsonResponse
    {
        $key = $api->key;
        $seller = $key->sells() ? $api->reseller() : null;

        return response()->json([
            'name' => $key->name, 'abilities' => $key->abilities ?? [], 'rate_limit' => $key->rate_limit, 'expires_at' => ClientPresenter::time($key->expires_at),
            'bot' => $key->bot !== null ? ['id' => $key->bot->id, 'name' => $key->bot->name, 'username' => $key->bot->username] : null,
            'wallet' => $seller !== null ? ['balance' => $seller->balance, 'credit' => $seller->credit_limit, 'spendable' => $seller->spendable()] : null,
        ]);
    }

    public function report(Request $request, ApiContext $api, ReportService $reports): JsonResponse
    {
        if (! $api->actor->allowed('reports.view')) {
            throw new ApiException('این کلید به گزارش‌ها دسترسی ندارد.', 'forbidden', 403);
        }
        $data = $request->validate(['period' => ['nullable', 'in:today,yesterday,week,month,quarter,year'], 'bot' => ['nullable', 'integer']]);
        $bot = isset($data['bot']) ? (int) $data['bot'] : null;
        if ($bot !== null && ! $api->actor->canAccessBot($bot)) {
            throw new ApiException('این کلید به این ربات دسترسی ندارد.', 'forbidden', 403);
        }
        [$from, $to] = ReportService::range($data['period'] ?? 'today');
        $scoped = $reports->forAdmin($api->actor, $bot);

        return response()->json(['from' => ClientPresenter::time($from), 'to' => ClientPresenter::time($to), 'summary' => $scoped->summary($from, $to), 'now' => $scoped->now()]);
    }
}
