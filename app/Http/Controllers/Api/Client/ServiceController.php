<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Repositories\ServiceRepository;
use App\Repositories\UserRepository;
use App\Services\Media\QrRenderer;
use App\Services\Notify\Notifier;
use App\Services\Orders\Storefront;
use App\Services\Security\ClientSession;
use App\Services\Vpn\CredentialService;
use App\Services\Vpn\SelfCare;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** سرویس‌های کاربر: مصرف، انقضا، کانفیگ، سرورها و کارهای خودخدمت. */
final class ServiceController
{
    public function __construct(private readonly ClientPresenter $present, private readonly SelfCare $care) {}

    public function index(ClientSession $session, ServiceRepository $services): JsonResponse
    {
        return response()->json(['services' => $services->ordered($session->services()->with('server.location', 'product'))->limit(200)->get()->map(fn (Service $s): array => $this->present->service($s))]);
    }

    public function show(ClientSession $session, int $id): JsonResponse
    {
        $service = $session->service($id);
        $live = $this->care->fresh($service);

        return response()->json(['service' => $this->present->serviceDetail($service), 'stale' => ! $live]);
    }

    public function configs(ClientSession $session, ServiceManager $manager, QrRenderer $qr, Request $request, int $id): JsonResponse
    {
        $service = $session->service($id);
        $link = in_array($service->status->value, ['active', 'on_hold'], true) ? $manager->publicLink($service) : null;
        $png = $link !== null && $request->boolean('qr') ? $qr->png($link, 8) : null;

        return response()->json(['subscription_url' => $link, 'qr' => $png !== null ? 'data:image/png;base64,'.base64_encode($png) : null, 'configs' => $link !== null || $service->status->value === 'active' ? $this->present->configs($service) : []]);
    }

    /**
     * سرورهایی که همین حالا به سرویس‌های کاربر وصل‌اند. آدرس پنل مدیریت هیچ‌وقت فاش نمی‌شود؛
     * میزبان و پورت از خود کانفیگ برداشته می‌شود تا برنامه پینگ واقعی دستگاه را بگیرد.
     */
    public function servers(ClientSession $session): JsonResponse
    {
        $rows = $session->services()->with('server.location')->whereIn('status', ['active', 'on_hold'])->limit(200)->get()->groupBy('server_id');

        return response()->json(['servers' => $rows->filter(fn ($g): bool => $g[0]->server !== null)->map(function ($group): array {
            /** @var Server $server */
            $server = $group[0]->server;
            $endpoints = $group->flatMap(fn (Service $s): array => $this->present->configs($s))->filter(fn (array $c): bool => $c['host'] !== null)->map(fn (array $c): array => ['host' => $c['host'], 'port' => $c['port'], 'type' => $c['type']])->unique(fn (array $c): string => $c['host'].':'.$c['port'])->values();

            return ['id' => $server->id, 'name' => $server->location->name ?? $server->name, 'location' => ClientPresenter::location($server->location), 'status' => $server->status, 'ping_ms' => $server->ping_ms, 'checked_at' => ClientPresenter::time($server->checked_at), 'service_ids' => $group->pluck('id'), 'endpoints' => $endpoints];
        })->values()]);
    }

    public function toggle(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);

        return $this->detail($this->care->toggle($session->service($id), (bool) $data['active']));
    }

    public function autoRenew(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);

        return $this->detail($this->care->autoRenew($session->service($id), (bool) $data['on']));
    }

    public function rename(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']], [], ['name' => 'نام']);

        return $this->detail($this->care->rename($session->service($id), $data['name']));
    }

    public function revoke(ClientSession $session, int $id): JsonResponse
    {
        return $this->detail($this->care->revoke($session->service($id)));
    }

    public function destroy(ClientSession $session, int $id): JsonResponse
    {
        $this->care->delete($session->service($id));

        return response()->json(['ok' => true]);
    }

    /** پلن‌هایی که این سرویس با آن‌ها تمدید می‌شود. */
    public function plans(ClientSession $session, Storefront $shop, int $id): JsonResponse
    {
        $service = $session->service($id);

        return response()->json(['current' => $service->product_id, 'plans' => $shop->renewalPlans($session->user, $service)->map(fn (Product $p): array => $this->present->product($session->user, $p))->values()]);
    }

    public function locations(ClientSession $session, int $id): JsonResponse
    {
        $service = $session->service($id);

        return response()->json(['price' => (int) setting('services.location_price', 0), 'current' => ClientPresenter::location($service->server?->location), 'locations' => $this->care->destinations($service)->map(fn (Server $s): array => ['server_id' => $s->id, 'name' => $s->location->name ?? $s->name, 'country' => $s->location?->country])]);
    }

    /** پروتکل‌های دیگر همان سرور؛ حجم، زمان و لینک اشتراک با تغییر آن عوض نمی‌شود. */
    public function protocols(ClientSession $session, int $id): JsonResponse
    {
        return response()->json(['protocols' => $this->care->protocols($session->service($id))->map(fn (Inbound $i): array => ['id' => $i->id, 'name' => $i->name, 'protocol' => $i->protocol])]);
    }

    public function switchProtocol(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['protocol_id' => ['required', 'integer']], [], ['protocol_id' => 'پروتکل']);

        return $this->detail($this->care->switchProtocol($session->service($id), (int) $data['protocol_id']));
    }

    public function transfer(Request $request, ClientSession $session, UserRepository $users, Notifier $notifier, int $id): JsonResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:64']], [], ['to' => 'گیرنده']);
        $service = $session->service($id);
        $receiver = $users->receiver($session->user, $data['to']) ?? throw new ApiException(bt('wallet.no_receiver'), 'no_receiver');
        $this->care->transfer($session->user, $service, $receiver);
        $notifier->user($receiver, fn (): Screen => Screen::make(bt('service.received', ['name' => $service->name, 'user' => $session->user->displayName()]))->row(Btn::cb(bt('common.my_services'), 's')));

        return response()->json(['ok' => true]);
    }

    /** نام کاربری و رمز نرم‌افزار؛ فقط مالک حساب آن را می‌بیند. */
    public function account(ClientSession $session, CredentialService $credentials, int $id): JsonResponse
    {
        $service = $session->service($id);
        $account = $credentials->accountFor($service) ?? $credentials->ensure($service) ?? throw new ApiException(bt('service.not_allowed'), 'disabled');

        return response()->json(['username' => $account->username, 'password' => $credentials->reveal($account), 'active' => $account->is_active, 'max_devices' => $account->max_devices, 'devices' => $account->devices()->whereNull('revoked_at')->count()]);
    }

    public function updateAccount(Request $request, ClientSession $session, CredentialService $credentials, int $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:regenerate,logout,enable,disable']]);
        $account = $credentials->accountFor($session->service($id)) ?? throw ApiException::notFound('حساب نرم‌افزار');
        match ($data['action']) {
            'regenerate' => $password = $credentials->regenerate($account), 'logout' => $credentials->logoutAll($account), default => $credentials->setActive($account, $data['action'] === 'enable'),
        };

        return response()->json(['username' => $account->username, 'password' => $password ?? $credentials->reveal($account->refresh()), 'active' => $account->is_active, 'max_devices' => $account->max_devices, 'devices' => $account->devices()->whereNull('revoked_at')->count()]);
    }

    private function detail(Service $service): JsonResponse
    {
        return response()->json(['service' => $this->present->serviceDetail($service)]);
    }
}
