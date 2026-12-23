<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Core\Support\Fa;
use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Bot;
use App\Models\User;
use App\Repositories\ContentRepository;
use App\Repositories\UserRepository;
use App\Services\Notify\Notifier;
use App\Services\Security\ClientAuthService;
use App\Services\Security\ClientSession;
use App\Services\Vpn\CredentialService;
use App\Services\Vpn\SelfCare;
use App\Telegram\Handlers\AccountHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** تنظیمات عمومی برنامه، مشخصات کاربر، رمز، اعلان‌ها و دعوت از دوستان. */
final class AccountController
{
    public function __construct(private readonly ClientPresenter $present) {}

    /** پیش از ورود هم در دسترس است تا برنامه نام، رنگ و لوگوی فروشگاه را نشان دهد. */
    public function config(Request $request, Notifier $notifier): JsonResponse
    {
        $data = $request->validate(['bot' => ['nullable', 'integer']]);
        $bot = Bot::query()->where('is_active', true)->when($data['bot'] ?? null, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->orderByRaw("case type when 'main' then 0 else 1 end")->orderBy('id'))->first() ?? throw ApiException::notFound('این ربات');

        return response()->json($notifier->inBot($bot, $bot->locale, fn (): array => [
            'bot' => $bot->id, 'brand' => (string) setting('general.brand', $bot->name), 'color' => $bot->color, 'logo' => $bot->logo !== null && str_starts_with($bot->logo, 'uploads/') ? route('media', ['path' => substr($bot->logo, 8)]) : null,
            'support' => ltrim((string) setting('general.support', ''), '@') ?: null, 'channel' => (string) setting('general.channel', '') ?: null, 'bot_url' => $bot->link(), 'terms' => trim((string) setting('bot.terms', '')) ?: null, 'maintenance' => (bool) setting('general.maintenance', false),
            'app' => ['min_version' => (string) setting('app.min_version', '') ?: null, 'latest_version' => (string) setting('app.latest_version', '') ?: null, 'download_url' => (string) setting('app.download_url', '') ?: null],
            'wallet' => ['min' => (int) setting('wallet.min', 10000), 'max' => (int) setting('wallet.max', 50000000), 'transfer' => (bool) setting('wallet.transfer', false), 'gift_sale' => (bool) setting('wallet.gift_sale', true)],
            'renew_mode' => (string) setting('services.renew_mode', 'reset'), 'location_price' => (int) setting('services.location_price', 0),
        ]));
    }

    public function me(ClientSession $session, UserRepository $users): JsonResponse
    {
        $account = $session->account;

        return response()->json([
            'scope' => $session->isOwner() ? 'owner' : 'service', 'account' => $account !== null ? ['username' => $account->username, 'max_devices' => $account->max_devices, 'service_id' => $account->service_id] : null,
            'user' => $session->isOwner() ? $this->present->user($session->user) + ['totals' => $users->totals($session->user)] : null,
        ]);
    }

    /** تغییر رمز؛ همه دستگاه‌های دیگر خارج می‌شوند. */
    public function password(Request $request, ClientSession $session, CredentialService $credentials, ClientAuthService $auth): JsonResponse
    {
        $data = $request->validate(['current' => ['required', 'string', 'max:200'], 'password' => ['required', 'string', 'max:200']], [], ['current' => 'رمز فعلی', 'password' => 'رمز تازه']);
        $account = $session->account ?? throw new ApiException('مینی‌اپ رمز جدا ندارد.', 'no_password');
        if (! Hash::check($data['current'], $account->password)) {
            throw new ApiException('رمز فعلی درست نیست.', 'bad_credentials');
        }
        $password = Fa::en($data['password']);
        SelfCare::assertPassword($password);
        $credentials->regenerate($account, $password);

        return response()->json($session->device !== null ? $auth->reissue($session->device->refresh()) : ['ok' => true]);
    }

    public function notices(ClientSession $session, ContentRepository $content): JsonResponse
    {
        return response()->json(['notices' => $content->notices($session->user->bot_id)->map(fn ($n): array => ClientPresenter::notice($n))]);
    }

    public function notifications(ClientSession $session): JsonResponse
    {
        return response()->json(['notifications' => $this->switches($session->user)]);
    }

    public function saveNotifications(Request $request, ClientSession $session): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'in:'.implode(',', array_keys(AccountHandler::NOTICES))], 'on' => ['required', 'boolean']]);
        $session->user->forceFill(['notify' => [...($session->user->notify ?? []), $data['key'] => (bool) $data['on']]])->saveQuietly();

        return $this->notifications($session);
    }

    public function referral(ClientSession $session, UserRepository $users): JsonResponse
    {
        if (! setting('referral.enabled', true)) {
            throw new ApiException('دعوت از دوستان فعال نیست.', 'disabled');
        }

        return response()->json(['link' => $session->user->bot->link('ref_'.$session->user->referral_code), 'percent' => (int) setting('referral.percent', 10), 'first_only' => (bool) setting('referral.first_only', false), 'join_bonus' => (int) setting('referral.join_bonus', 0), 'share_text' => bt('referral.share_text', ['brand' => setting('general.brand', '')]), ...$users->referralStats($session->user)]);
    }

    /** @return list<array{key:string,label:string,on:bool}> */
    private function switches(User $user): array
    {
        return array_map(fn (string $key): array => ['key' => $key, 'label' => AccountHandler::NOTICES[$key], 'on' => $user->wantsNotice($key)], array_keys(AccountHandler::NOTICES));
    }
}
