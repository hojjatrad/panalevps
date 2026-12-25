<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Bot;
use App\Services\Notify\Notifier;
use App\Services\Security\ClientAuthService;
use App\Services\Security\ClientSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ورود و خروج نرم‌افزار اختصاصی و مینی‌اپ. */
final class AuthController
{
    public function __construct(private readonly ClientAuthService $auth) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:80'], 'password' => ['required', 'string', 'max:200'], 'device_id' => ['required', 'string', 'min:6', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:80'], 'platform' => ['nullable', 'in:android,ios,windows,macos,linux,tv,web'], 'app_version' => ['nullable', 'string', 'max:20'], 'replace_device' => ['nullable', 'integer'],
        ], [], ['username' => 'نام کاربری', 'password' => 'رمز', 'device_id' => 'شناسه دستگاه']);
        $device = ['id' => $data['device_id'], 'name' => $data['device_name'] ?? null, 'platform' => $data['platform'] ?? null, 'version' => $data['app_version'] ?? null];

        return response()->json($this->auth->login($data['username'], $data['password'], $device, $data['replace_device'] ?? null, (string) $request->ip(), (string) $request->userAgent()));
    }

    public function telegram(Request $request, Notifier $notifier): JsonResponse
    {
        $data = $request->validate(['bot' => ['required', 'integer'], 'init_data' => ['required', 'string', 'max:8192'], 'recheck' => ['nullable', 'boolean']]);
        $bot = Bot::query()->whereKey((int) $data['bot'])->first() ?? throw ApiException::notFound('این ربات');

        return response()->json($notifier->inBot($bot, $bot->locale, fn (): array => $this->auth->telegram($bot, $data['init_data'], (bool) ($data['recheck'] ?? false))));
    }

    public function refresh(Request $request): JsonResponse
    {
        return response()->json($this->auth->refresh($request->validate(['refresh_token' => ['required', 'string', 'max:200']])['refresh_token']));
    }

    public function logout(ClientSession $session): JsonResponse
    {
        $session->device !== null && $this->auth->revoke($session->device);

        return response()->json(['ok' => true]);
    }

    public function devices(ClientSession $session): JsonResponse
    {
        $devices = $session->account !== null ? $this->auth->activeDevices($session->account) : collect();

        return response()->json(['max' => $session->account->max_devices ?? null, 'devices' => $devices->map(fn ($d): array => ClientAuthService::describe($d, $session->device))->values()]);
    }

    public function removeDevice(ClientSession $session, int $id): JsonResponse
    {
        $device = $session->account?->devices()->whereNull('revoked_at')->find($id) ?? throw ApiException::notFound('این دستگاه');
        $this->auth->revoke($device);

        return response()->json(['ok' => true]);
    }

    public function history(ClientSession $session): JsonResponse
    {
        $rows = $session->account?->loginLogs()->orderByDesc('id')->limit(30)->get() ?? collect();

        return response()->json(['logins' => $rows->map(fn ($l): array => ['success' => $l->success, 'ip' => $l->ip, 'user_agent' => $l->user_agent, 'at' => ClientPresenter::time($l->created_at)])->values()]);
    }
}
