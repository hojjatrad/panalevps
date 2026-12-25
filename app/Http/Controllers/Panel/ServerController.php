<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Inbound;
use App\Models\Location;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Panel\Field;
use App\Panel\ResourceManager;
use App\Services\Vpn\InboundService;
use App\Services\Vpn\ServiceManager;
use App\Vpn\Data\PanelUser;
use App\Vpn\Detect\SmartConnector;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** اتصال هوشمند به پنل VPN و صفحه هر سرور. */
final class ServerController extends Controller
{
    public function __construct(private readonly PanelRegistry $registry, private readonly SmartConnector $connector) {}

    public function connect(): Response
    {
        $this->needWhole('servers.edit');

        return Inertia::render('Servers/Connect', [
            'drivers' => array_values(array_map(fn (string $key, string $class): array => ['key' => $key, 'label' => $class::label(), 'color' => $class::color(), 'auth' => $class::authMethods(), 'options' => array_map(fn (Field $f): array => $f->toArray(), $class::optionFields())], array_keys($this->registry->all()), $this->registry->all())),
            'locations' => Location::query()->active()->orderBy('sort')->get()->map(fn (Location $l): array => ['value' => $l->id, 'label' => $l->label()])->all(),
        ]);
    }

    /** فقط تشخیص؛ چیزی ذخیره نمی‌شود. */
    public function detect(Request $request): JsonResponse
    {
        $this->needWhole('servers.edit');
        set_time_limit(120);

        return response()->json($this->connector->connect($this->input($request)));
    }

    public function store(Request $request, InboundService $inbounds): RedirectResponse
    {
        $this->needWhole('servers.edit');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'location_id' => ['nullable', 'integer', 'exists:locations,id'], 'new_location' => ['nullable', 'string', 'max:60'], 'country' => ['nullable', 'string', 'size:2'], 'capacity' => ['nullable', 'integer', 'min:1'], 'options' => ['array'], 'selftest' => ['boolean']], [], ['name' => 'نام سرور', 'capacity' => 'ظرفیت', 'new_location' => 'لوکیشن تازه']);
        $input = $this->input($request);
        $manual = in_array($input['driver'] ?? '', ['manual', 'custom'], true);
        set_time_limit(120);
        // نتیجه‌ای که مرورگر فرستاده ملاک نیست؛ اتصال دوباره از سمت سرور بررسی می‌شود
        $result = $manual ? ['ok' => true, 'driver' => $input['driver'], 'url' => (string) ($input['url'] ?? ''), 'version' => null, 'ping' => null, 'structure' => [], 'capabilities' => null, 'insecure_tls' => false] : $this->connector->connect($input);
        if (! $result['ok']) {
            throw new ShopException(trim($result['message'].' '.$result['hint']));
        }
        $location = $data['location_id'] ?? null;
        if ($location === null && trim((string) ($data['new_location'] ?? '')) !== '') {
            $location = Location::query()->firstOrCreate(['name' => trim((string) $data['new_location'])], ['country' => strtoupper((string) ($data['country'] ?? '')) ?: null])->id;
        }
        $keys = ['api_key', 'username', 'password', 'ssh_host', 'ssh_port', 'ssh_user', 'ssh_password', 'ssh_key'];
        $server = new Server([
            'name' => $data['name'], 'location_id' => $location, 'driver' => $result['driver'], 'driver_version' => $result['version'], 'base_url' => $result['url'], 'credentials' => array_filter(array_intersect_key($input, array_flip($keys)), fn ($v): bool => $v !== null && $v !== ''),
            'options' => [...array_filter($this->options($result['driver'], (array) ($data['options'] ?? [])), fn ($v): bool => $v !== null), 'insecure_tls' => $result['insecure_tls']], 'structure' => $result['structure'], 'capabilities' => $result['capabilities'], 'ping_ms' => $result['ping'], 'capacity' => $data['capacity'] ?? null, 'status' => 'up', 'checked_at' => now(),
        ]);
        $server->capabilities ??= $this->registry->for($server)->capabilities();
        $server->save();
        $inbounds->sync($server);
        $flash = ['message' => 'سرور «'.$server->name.'» وصل شد.'];
        if (($data['selftest'] ?? false) && ! $manual) {
            $flash = ['result' => ['message' => 'سرور وصل شد. نتیجه تست با کاربر آزمایشی:', 'steps' => $this->connector->selfTest($server)]];
        }

        return redirect()->route('panel.server', $server->id)->with($flash);
    }

    /**
     * @param  array<string,mixed>  $values
     * @return array<string,mixed>
     */
    private function options(string $driver, array $values): array
    {
        $class = $this->registry->all()[$driver] ?? null;

        return $class !== null ? app(ResourceManager::class)->validate($class::optionFields(), $values) : [];
    }

    public function show(int $id, ResourceManager $manager): Response
    {
        $resource = $manager->open('servers', $this->admin());
        /** @var Server $server */
        $server = $manager->find($resource, $id);

        return Inertia::render('Servers/Show', [
            'schema' => $manager->schema($resource), 'row' => $manager->row($resource, $server),
            'server' => [
                'id' => $server->id, 'name' => $server->name, 'driver' => $this->registry->options()[$server->driver] ?? $server->driver, 'version' => $server->driver_version, 'url' => $server->base_url, 'location' => $server->location?->label(), 'status' => $server->status, 'ping' => $server->ping_ms, 'error' => $server->last_error, 'checked' => Fa::ago($server->checked_at), 'capacity' => $server->capacity, 'active' => $server->is_active, 'sales' => $server->accepts_sales, 'insecure' => (bool) $server->option('insecure_tls'),
                'inbounds' => $server->inbounds()->orderBy('sort')->orderBy('id')->get()->map(fn (Inbound $i): array => ['id' => $i->id, 'name' => $i->name, 'protocol' => $i->protocol, 'port' => $i->port, 'sells' => $i->sells()])->all(), 'label' => $server->structure['label'] ?? 'Inbound', 'nodes' => array_values((array) ($server->structure['nodes'] ?? [])),
                'capabilities' => $server->capabilities ?? [], 'labels' => Driver::CAPABILITIES, 'cost' => Fa::money($server->monthly_cost),
            ],
            'counts' => ['live' => $server->services()->whereIn('status', ['active', 'on_hold'])->count(), 'all' => $server->services()->count(), 'used' => Fa::bytes((int) $server->services()->sum('used_bytes'))],
            'products' => $server->products()->orderBy('sort')->get()->map(fn (Product $p): array => ['id' => $p->id, 'name' => $p->name, 'active' => $p->is_active])->all(),
            'can_import' => ($server->capabilities['list'] ?? false) && $this->admin()->allowed('servers.edit') && empty($this->admin()->bot_ids),
            'all_products' => Product::query()->orderBy('sort')->limit(300)->pluck('name', 'id')->all(),
        ]);
    }

    /** کاربران روی پنل که هنوز در سیستم ثبت نشده‌اند. */
    public function unclaimed(int $id): JsonResponse
    {
        $this->needWhole('servers.edit');
        $server = Server::query()->findOrFail($id);
        $known = Service::query()->where('server_id', $id)->pluck('panel_id')->flip();
        $rows = [];
        $total = 0;
        try {
            foreach ($this->registry->for($server)->listUsers() as $user) {
                if (isset($known[$user->id])) {
                    continue;
                }
                $total++;
                if (count($rows) < 500) {
                    $rows[] = $this->unclaimedRow($user);
                }
            }
        } catch (PanelException $e) {
            throw new ShopException(trim($e->getMessage().' '.$e->hint));
        }

        return response()->json(['rows' => $rows, 'total' => $total]);
    }

    /** @return array<string,mixed> */
    private function unclaimedRow(PanelUser $user): array
    {
        return ['id' => $user->id, 'name' => $user->username, 'status' => $user->status, 'used' => Fa::bytes($user->usedBytes), 'volume' => Fa::volume($user->volumeBytes), 'expire' => $user->expiresAt !== null ? Jalali::format($user->expiresAt, 'Y/m/d') : '∞'];
    }

    public function import(Request $request, int $id, ServiceManager $services): RedirectResponse
    {
        $this->needWhole('servers.edit');
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['string', 'max:100'], 'user_id' => ['required', 'integer', 'exists:users,id'], 'product_id' => ['nullable', 'integer', 'exists:products,id']], [], ['user_id' => 'مالک', 'ids' => 'کاربران']);
        $server = Server::query()->findOrFail($id);
        $owner = User::query()->with('bot')->findOrFail((int) $data['user_id']);
        $product = isset($data['product_id']) ? Product::query()->find((int) $data['product_id']) : null;
        set_time_limit(280);
        $done = 0;
        $error = null;
        foreach ($data['ids'] as $panelId) {
            try {
                $services->import($server, (string) $panelId, $owner, $product);
                $done++;
            } catch (ShopException|PanelException $e) {
                $error ??= $e->getMessage();
            }
        }

        return back()->with($error === null ? ['message' => Fa::number($done).' سرویس وارد شد.'] : ['error' => Fa::number($done).' سرویس وارد شد. خطای بقیه: '.$error]);
    }

    /** @return array<string,mixed> */
    private function input(Request $request): array
    {
        return $request->validate([
            'url' => ['nullable', 'string', 'max:2000'], 'api_key' => ['nullable', 'string', 'max:2000'], 'username' => ['nullable', 'string', 'max:200'], 'password' => ['nullable', 'string', 'max:200'], 'driver' => ['nullable', 'string', 'max:30'], 'insecure_tls' => ['nullable', 'boolean'],
            'ssh_host' => ['nullable', 'string', 'max:200'], 'ssh_port' => ['nullable', 'integer', 'min:1', 'max:65535'], 'ssh_user' => ['nullable', 'string', 'max:60'], 'ssh_password' => ['nullable', 'string', 'max:200'], 'ssh_key' => ['nullable', 'string', 'max:10000'],
        ]);
    }
}
