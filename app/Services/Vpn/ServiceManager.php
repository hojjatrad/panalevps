<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Inbound;
use App\Models\Order;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * چرخه عمر سرویس روی همه پنل‌ها.
 *
 * مصرف نمایش‌داده‌شده = usage_base (مصرف روی سرورهای قبلی) + (مصرف خام پنل − usage_offset).
 * با این فرمول تمدید روی پنل‌های بدون «ریست» و جابه‌جایی بین سرورها هم درست حساب می‌شود.
 */
final class ServiceManager
{
    /** خطاهایی که مطمئنیم کاربری ساخته نشده و می‌شود سراغ سرور بعدی رفت. */
    private const FAILOVER = ['refused', 'dns', 'tls', 'auth', 'network', 'driver', 'capacity', 'missing', 'hostkey', 'not_found', 'server'];

    public function __construct(private readonly PanelRegistry $panels, private readonly ServerPicker $picker, private readonly CredentialService $credentials, private readonly Hooks $hooks, private readonly InboundService $inbounds) {}

    public function driver(Service|Server $target): Driver
    {
        return $this->panels->for($target instanceof Server ? $target : $this->serverOf($target));
    }

    private function serverOf(Service $service): Server
    {
        return $service->server ?? throw new PanelException('driver', 'سرور این سرویس حذف شده است.', 'سرویس را به سرور دیگری منتقل کنید.');
    }

    /** @return list<Service> */
    public function provision(Order $order): array
    {
        $product = $order->product ?? throw new ShopException('محصول این سفارش حذف شده است.');
        $services = [];
        for ($i = 1; $i <= $order->quantity; $i++) {
            $service = Service::query()->where('order_id', $order->id)->where('meta->index', $i)->first() ?? $this->reserve($order, $product, $i);
            if ($service->status === ServiceStatus::Pending) {
                $this->build($service, $order, $product);
            }
            $services[] = $service;
        }
        if ($product->type === 'test') {
            $order->user->forceFill(['test_used_at' => now()])->save();
        }

        return $services;
    }

    public function renew(Service $service, Product $product, Order $order): Service
    {
        if (($service->meta['last_order'] ?? null) === $order->id) {
            return $service; // این تمدید قبلاً اعمال شده؛ تلاش دوباره صف نباید دو برابرش کند
        }
        [$volume, $days] = $this->allowance($product, $order);
        $driver = $this->driver($service);
        $raw = $this->raw($driver, $service);
        $add = setting('services.renew_mode', 'reset', $service->bot_id) === 'add';
        $remaining = $add && $service->volume_bytes > 0 ? max(0, $service->volume_bytes - $service->used_bytes) : 0;
        $from = $add && $service->expires_at?->isFuture() ? $service->expires_at->toImmutable() : CarbonImmutable::now();
        $canReset = $this->serverOf($service)->can('reset');
        $service->fill([
            'product_id' => $product->id, 'volume_bytes' => $volume > 0 ? $volume + $remaining : 0, 'used_bytes' => 0, 'days' => $days, 'device_limit' => $product->device_limit, 'starts_at' => now(), 'expires_at' => $days > 0 ? $from->addDays($days) : null,
            'is_active' => true, 'disabled_by' => null, 'notices' => null, 'price_paid' => $service->price_paid + $order->total,
        ]);
        $service->meta = [...($service->meta ?? []), 'usage_base' => 0, 'usage_offset' => $canReset ? 0 : $raw->usedBytes, 'counter_last' => $raw->usedBytes];
        // ابتدا سقف جدید و بعد صفر کردن؛ اگر دومی شکست بخورد تلاش بعدی بی‌ضرر تکرار می‌شود
        $user = $driver->updateUser((string) $service->panel_id, $this->spec($service));
        if ($canReset) {
            $driver->resetUsage((string) $service->panel_id);
        }
        $service->meta = [...($service->meta ?? []), 'last_order' => $order->id];
        $this->absorb($service, $user, $canReset ? 0 : null);
        $service->status = ServiceStatus::Active;
        $service->save();
        $service->record('renewed', null, ['order' => $order->code, 'days' => $days, 'volume' => $volume]);

        return $service;
    }

    public function addVolume(Service $service, int $bytes): Service
    {
        $service->fill(['volume_bytes' => $service->volume_bytes + $bytes, 'is_active' => true, 'disabled_by' => null, 'notices' => null]);

        return $this->push($service, 'volume_added', ['bytes' => $bytes]);
    }

    public function addDays(Service $service, int $days): Service
    {
        $service->days = max(0, $service->days + $days);
        if (! $this->isOnHold($service)) {
            $base = $service->expires_at?->isFuture() ? $service->expires_at->toImmutable() : CarbonImmutable::now();
            $service->expires_at = $base->addDays($days)->toMutable();
        }
        $service->fill(['is_active' => true, 'disabled_by' => null, 'notices' => null]);

        return $this->push($service, 'days_added', ['days' => $days]);
    }

    /**
     * ویرایش دستی مدیر: حجم، تاریخ انقضا و محدودیت دستگاه.
     *
     * @param  array<string,mixed>  $values
     */
    public function edit(Service $service, array $values): Service
    {
        $service->fill(array_intersect_key($values, array_flip(['volume_bytes', 'expires_at', 'device_limit', 'name'])));

        return $this->push($service, 'edited');
    }

    public function setActive(Service $service, bool $active, string $by): Service
    {
        if ($active && $service->disabled_by === 'admin' && $by === 'user') {
            throw new ShopException('این سرویس توسط پشتیبانی غیرفعال شده است.');
        }
        $service->fill(['is_active' => $active, 'disabled_by' => $active ? null : $by]);
        $this->push($service, $active ? 'enabled' : 'disabled', ['by' => $by]);
        $this->credentials->syncState($service);

        return $service;
    }

    public function revoke(Service $service): Service
    {
        $driver = $this->driver($service);
        if (! $this->serverOf($service)->can('revoke')) {
            throw PanelException::unsupported('تعویض لینک');
        }
        $user = $driver->revoke((string) $service->panel_id);
        $service->fill(['panel_id' => $user->id, 'sub_token' => Str::random(32)]);
        $this->absorb($service, $user);
        $service->save();
        $service->record('revoked');

        return $service;
    }

    public function resetUsage(Service $service): Service
    {
        $driver = $this->driver($service);
        $raw = $this->raw($driver, $service);
        $canReset = $this->serverOf($service)->can('reset');
        if ($canReset) {
            $driver->resetUsage((string) $service->panel_id);
        }
        $service->used_bytes = 0;
        $service->meta = [...($service->meta ?? []), 'usage_base' => 0, 'usage_offset' => $canReset ? 0 : $raw->usedBytes, 'counter_last' => $raw->usedBytes];

        return $this->push($service, 'usage_reset');
    }

    public function delete(Service $service): void
    {
        try {
            $this->driver($service)->deleteUser((string) $service->panel_id);
        } catch (PanelException $e) {
            if (! in_array($e->kind, ['not_found', 'driver'], true)) {
                throw $e;
            }
        }
        $service->record('deleted');
        $service->account()->delete();
        $service->update(['status' => ServiceStatus::Deleted, 'is_active' => false]);
        $service->delete();
    }

    /** انتقال به سرور دیگر، حتی با نوع پنل متفاوت؛ حجم و زمان باقی‌مانده حفظ می‌شود و لینک اشتراک کاربر عوض نمی‌شود. */
    public function migrate(Service $service, Server $target): Service
    {
        if ($service->server_id === $target->id) {
            throw new ShopException('سرویس همین حالا روی این سرور است.');
        }
        $old = $service->server;
        $sameFamily = $old !== null && $old->driver === $target->driver;
        $this->rebuild($service, $target, $this->inboundsFor($service->product, $target), $sameFamily ? ($service->secrets ?? []) : []);
        $service->record('migrated', null, ['from' => $old?->name, 'to' => $target->name]);

        return $service;
    }

    /**
     * رفتن به اینباند دیگری از همان سرور (مثلاً از VLESS به Trojan). کاربر تازه‌ای روی پنل ساخته می‌شود و قبلی حذف می‌شود؛
     * حجم، زمان و لینک اشتراک همان می‌ماند.
     */
    public function switchInbound(Service $service, Inbound $inbound): Service
    {
        if ($inbound->server_id !== $service->server_id || ! $inbound->sells()) {
            throw new ShopException('این پروتکل برای سرویس شما در دسترس نیست.');
        }
        $server = $this->serverOf($service);
        $before = $service->inbounds;
        // دو کاربر هم‌زمان با یک نام روی یک پنل ممکن نیست
        $service->panel_username = Str::limit((string) preg_replace('/_[a-z0-9]{5}$/', '', (string) $service->panel_username), 24, '').'_'.Str::lower(Str::random(5));
        $this->rebuild($service, $server, $this->inbounds->ids($server, [$inbound->remote_id]), []);
        $service->record('protocol_changed', null, ['from' => $before, 'to' => $inbound->name]);

        return $service;
    }

    /**
     * سرویس را با حجم و زمان باقی‌مانده روی مقصد می‌سازد و بعد نسخه قبلی را پاک می‌کند؛ اگر ساخت ناموفق باشد، قبلی دست‌نخورده می‌ماند.
     *
     * @param  list<int|string>  $inbounds
     * @param  array<string,mixed>  $keep  کلیدهایی که اگر بمانند کانفیگ‌های قبلی هم کار می‌کنند
     */
    private function rebuild(Service $service, Server $target, array $inbounds, array $keep): void
    {
        $old = $service->server;
        $oldId = (string) $service->panel_id;
        $username = $service->panel_username;
        try {
            $service->panel_username = (string) $service->getOriginal('panel_username');
            $this->sync($service);
        } catch (Throwable) {
            // سرور قبلی ممکن است خاموش باشد؛ با آخرین مصرف ثبت‌شده ادامه می‌دهیم
        }
        $service->panel_username = $username;
        $service->setRelation('server', $target);
        $service->server_id = $target->id;
        $service->inbounds = $inbounds;
        $service->meta = [...($service->meta ?? []), 'usage_base' => $service->used_bytes, 'usage_offset' => 0, 'counter_last' => 0];
        $user = $this->driver($target)->createUser($this->spec($service, $keep));
        $service->panel_id = $user->id;
        $service->panel_username = $user->username;
        $this->absorb($service, $user);
        $service->save();
        if ($old !== null) {
            try {
                $this->driver($old)->deleteUser($oldId);
            } catch (Throwable $e) {
                $service->record('old_cleanup_failed', null, ['server' => $old->name, 'user' => $oldId, 'error' => Str::limit($e->getMessage(), 200)]);
            }
        }
    }

    public function serverFor(Service $service, int $serverId): Server
    {
        $server = $service->product !== null ? $this->picker->candidates($service->product, $service->bot)->firstWhere('id', $serverId) : null;

        return $server ?? throw new ShopException('این لوکیشن در حال حاضر ظرفیت ندارد.');
    }

    /** لینکی که کاربر می‌گیرد: آدرس ثابت روی دامنه خودمان، یا لینک مستقیم پنل اگر پروکسی خاموش باشد. */
    public function publicLink(Service $service): ?string
    {
        $uris = array_filter($service->links ?? [], fn (string $link): bool => preg_match('#^[a-z0-9]+://#i', $link) === 1 && ! str_contains($link, "\n"));
        $upstream = (string) $service->upstream_url;
        if (setting('subscription.proxy', true, $service->bot_id)) {
            // کانفیگ چندخطی (WireGuard) با لینک اشتراک قابل استفاده نیست
            return $upstream !== '' || $uris !== [] ? $service->subscriptionUrl() : null;
        }

        return $upstream !== '' ? $upstream : null;
    }

    public function sync(Service $service): Service
    {
        $driver = $this->driver($service);
        try {
            $user = $driver->getUser((string) $service->panel_id);
        } catch (PanelException $e) {
            if ($e->kind === 'not_found') {
                $service->update(['synced_at' => now(), 'meta' => [...($service->meta ?? []), 'missing' => true]]);
            }
            throw $e;
        }

        return $this->apply($service, $user, $driver);
    }

    /** همگام‌سازی همه سرویس‌های یک سرور با یک درخواست لیست، به‌جای یک درخواست برای هر کاربر. */
    public function syncServer(Server $server): int
    {
        $driver = $this->panels->for($server);
        $query = Service::query()->with('server', 'product')->where('server_id', $server->id)->whereNotNull('panel_id')->whereNot('status', ServiceStatus::Pending);
        $count = 0;
        if (! $server->can('list')) {
            foreach ($query->lazyById(100) as $service) {
                try {
                    $this->apply($service, $driver->getUser((string) $service->panel_id), $driver);
                    $count++;
                } catch (PanelException $e) {
                    if (! in_array($e->kind, ['not_found', 'unsupported'], true)) {
                        throw $e;
                    }
                }
            }

            return $count;
        }
        $users = [];
        foreach ($driver->listUsers() as $user) {
            $users[$user->id] = $user;
        }
        foreach ($query->lazyById(200) as $service) {
            if (isset($users[$service->panel_id])) {
                $this->apply($service, $users[$service->panel_id], $driver);
                $count++;
            }
        }

        return $count;
    }

    /** کاربری را که از قبل روی پنل بوده به ربات وصل می‌کند. */
    public function import(Server $server, string $panelId, User $owner, ?Product $product = null): Service
    {
        if (Service::query()->where('server_id', $server->id)->where('panel_id', $panelId)->exists()) {
            throw new ShopException('این سرویس قبلاً به ربات وصل شده است.');
        }
        $user = $this->panels->for($server)->getUser($panelId);
        $service = new Service([
            'bot_id' => $owner->bot_id, 'user_id' => $owner->id, 'product_id' => $product?->id, 'server_id' => $server->id, 'reseller_id' => $owner->bot->reseller_id, 'name' => $user->username, 'panel_username' => $user->username, 'panel_id' => $user->id,
            'volume_bytes' => $user->volumeBytes, 'days' => $user->expiresAt !== null ? max(1, (int) ceil(now()->diffInDays($user->expiresAt, false))) : 0, 'starts_at' => now(), 'status' => ServiceStatus::Active, 'is_active' => $user->status !== 'disabled', 'meta' => ['imported' => true],
        ]);
        $this->absorb($service, $user);
        $service->status = ServiceStatus::tryFrom($user->status) ?? ServiceStatus::Active;
        $service->save();
        $service->record('imported');
        $this->credentials->ensure($service);

        return $service;
    }

    /**
     * لینک اشتراک یا کانفیگی که کاربر فرستاده روی کدام سرور و کدام کاربر است؟
     *
     * @return array{0:Server,1:PanelUser}|null
     */
    public function findByLink(string $link, int $botId): ?array
    {
        $needles = array_filter([
            preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $link, $m) ? strtolower($m[0]) : null,
            preg_match('#^https?://[^/]+/.*?([A-Za-z0-9_\-=]{8,})/?(?:[?\#].*)?$#', trim($link), $m) ? $m[1] : null,
        ]);
        if ($needles === []) {
            return null;
        }
        foreach (Server::query()->active()->forBot($botId)->get() as $server) {
            if (! $server->can('list')) {
                continue;
            }
            try {
                foreach ($this->panels->for($server)->listUsers() as $user) {
                    $haystack = strtolower($user->subscriptionUrl.' '.json_encode($user->meta['keep'] ?? []).' '.$user->id);
                    foreach ($needles as $needle) {
                        if (str_contains($haystack, strtolower($needle))) {
                            return [$server, $user];
                        }
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return null;
    }

    private function reserve(Order $order, Product $product, int $index): Service
    {
        [$volume, $days] = $this->allowance($product, $order);
        $prefix = (string) setting('shop.username_prefix', 'u', $order->bot_id);
        $name = trim((string) $order->input('name', '')) ?: $product->name;

        return Service::query()->create([
            'bot_id' => $order->bot_id, 'user_id' => $order->user_id, 'product_id' => $product->id, 'order_id' => $order->id, 'reseller_id' => $order->reseller_id, 'name' => Str::limit($order->quantity > 1 ? $name.' '.Fa::digits($index) : $name, 75, ''),
            'panel_username' => $prefix.$order->id.($order->quantity > 1 ? "x{$index}" : '').'_'.Str::lower(Str::random(5)), 'volume_bytes' => $volume, 'days' => $days, 'device_limit' => $product->device_limit, 'status' => ServiceStatus::Pending,
            'is_test' => $product->type === 'test', 'auto_renew' => false, 'price_paid' => intdiv($order->total, $order->quantity), 'meta' => ['index' => $index, 'last_order' => $order->id],
        ]);
    }

    private function build(Service $service, Order $order, Product $product): void
    {
        $candidates = $this->picker->candidates($product, $order->bot, $order->input('location_id') !== null ? (int) $order->input('location_id') : null);
        if (($wanted = (int) $order->input('server_id')) > 0) {
            $candidates = $candidates->sortByDesc(fn (Server $s): bool => $s->id === $wanted)->values();
        }
        // اگر دفعه قبل نتیجه ساخت نامعلوم مانده (قطع ارتباط وسط کار)، اول همان سرور بررسی می‌شود
        if ($service->server_id !== null && ($previous = Server::query()->find($service->server_id)) !== null) {
            $candidates->prepend($previous);
        }
        if ($candidates->isEmpty()) {
            throw new PanelException('capacity', 'هیچ سرور فعالی با ظرفیت خالی برای این محصول نیست.', 'ظرفیت سرورها، وضعیت سلامت و اتصال محصول به سرور را بررسی کنید.');
        }
        $last = null;
        foreach ($candidates->unique('id') as $server) {
            $service->setRelation('server', $server);
            $retry = $service->server_id === $server->id;
            $service->fill(['server_id' => $server->id, 'inbounds' => $this->inboundsFor($product, $server)]);
            $service->starts_at = $product->option('start_on_first_use') && $server->can('on_hold') && $service->days > 0 ? null : now();
            $service->expires_at = $service->starts_at !== null && $service->days > 0 ? now()->addDays($service->days) : null;
            $service->save();
            try {
                $driver = $this->panels->for($server);
                $user = $retry && $server->driver !== 'manual' ? $this->existing($driver, $service) : null;
                $user ??= $driver->createUser($this->spec($service, $server->driver === 'manual' ? ['product_id' => $product->id, 'service_id' => $service->id] : []));
                $service->fill(['panel_id' => $user->id, 'panel_username' => $user->username]);
                $this->absorb($service, $user);
                $service->status = $this->isOnHold($service) ? ServiceStatus::OnHold : ServiceStatus::Active;
                $service->save();
                $service->record('created', null, ['server' => $server->name]);
                $this->credentials->ensure($service);

                return;
            } catch (PanelException $e) {
                $last = $e;
                if (! in_array($e->kind, self::FAILOVER, true)) {
                    throw $e; // مثلاً timeout: شاید کاربر ساخته شده باشد؛ تلاش بعدی همین سرور را بررسی می‌کند
                }
                $service->update(['server_id' => null]);
                $this->hooks->fire('server.failed', $server, $e);
            }
        }
        throw $last ?? new PanelException('capacity', 'هیچ سروری این سرویس را نساخت.');
    }

    private function existing(Driver $driver, Service $service): ?PanelUser
    {
        try {
            return $driver->getUser($service->panel_id ?? $service->panel_username);
        } catch (PanelException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }
    }

    /**
     * رزروهای ساخته‌نشده یک سفارش ناموفق را پاک می‌کند. اگر نتیجه ساخت نامعلوم مانده بود (قطع شبکه)،
     * کاربر احتمالی روی پنل هم حذف می‌شود تا بعد از بازگشت پول، سرویس رایگانی باقی نماند.
     */
    public function discardUnbuilt(Order $order): void
    {
        foreach (Service::query()->with('server')->where('order_id', $order->id)->where('status', ServiceStatus::Pending)->get() as $service) {
            if ($service->server !== null && $service->server->driver !== 'manual') {
                try {
                    $this->driver($service)->deleteUser($service->panel_id ?? $service->panel_username);
                } catch (Throwable $e) {
                    if (! $e instanceof PanelException || $e->kind !== 'not_found') {
                        $this->hooks->fire('service.orphan', $service, $e);
                    }
                }
            }
            $service->forceDelete();
        }
    }

    /** @return array{0:int,1:int} حجم به بایت و روز */
    private function allowance(Product $product, Order $order): array
    {
        return $product->type === 'custom' ? [(int) round((float) $order->input('gb') * 1024 ** 3), (int) $order->input('days')] : [$product->volume_bytes, $product->days];
    }

    /** @return list<int|string> */
    private function inboundsFor(?Product $product, Server $server): array
    {
        $pivot = $product?->servers()->where('servers.id', $server->id)->first()?->getRelationValue('pivot');

        return $this->inbounds->usable($server, InboundService::chosen($pivot)) ?? throw new PanelException('capacity', 'همه اینباندهای این محصول روی سرور «'.$server->name.'» خاموش‌اند.', 'در بخش «اینباندها» یکی را روشن کنید.');
    }

    /** @param array<string,mixed> $keep */
    private function spec(Service $service, array $keep = []): UserSpec
    {
        $base = (int) ($service->meta['usage_base'] ?? 0);
        $offset = (int) ($service->meta['usage_offset'] ?? 0);

        return new UserSpec(
            username: $service->panel_username,
            // حداقل ۱ بایت، چون صفر در پنل‌ها یعنی نامحدود
            volumeBytes: $service->volume_bytes > 0 ? max(1, $service->volume_bytes - $base + $offset) : 0,
            expiresAt: $service->expires_at?->toImmutable(), days: $service->days, onHold: $this->isOnHold($service), deviceLimit: $service->device_limit, inbounds: array_values($service->inbounds ?? []), enabled: $service->is_active,
            telegramId: $service->user?->telegram_id, note: 'bot:'.$service->bot_id.' user:'.$service->user_id, flow: (string) $service->product?->option('flow', ''), keep: $keep,
        );
    }

    private function isOnHold(Service $service): bool
    {
        return $service->starts_at === null && $service->expires_at === null && $service->days > 0;
    }

    /** @param array<string,mixed> $meta */
    private function push(Service $service, string $event, array $meta = []): Service
    {
        $driver = $this->driver($service);
        if (! $this->serverOf($service)->can('update')) {
            throw PanelException::unsupported('تغییر سرویس');
        }
        $user = $driver->updateUser((string) $service->panel_id, $this->spec($service));
        $this->apply($service, $user, $driver);
        $service->record($event, null, $meta);

        return $service;
    }

    private function raw(Driver $driver, Service $service): PanelUser
    {
        try {
            return $driver->getUser((string) $service->panel_id);
        } catch (PanelException $e) {
            if ($e->kind === 'not_found') {
                throw new PanelException('not_found', 'این سرویس روی پنل پیدا نشد.', 'کاربر از داخل پنل VPN حذف شده است؛ سرویس جدید بسازید.');
            }
            throw $e;
        }
    }

    /** داده پنل را روی سرویس می‌نشاند و وضعیت نهایی را حساب می‌کند. */
    private function apply(Service $service, PanelUser $user, Driver $driver): Service
    {
        $before = $service->status;
        $this->absorb($service, $user);
        if ($this->isOnHold($service) && $user->status === 'active' && $user->expiresAt !== null) {
            $service->starts_at = now(); // اولین اتصال انجام شد
            $service->expires_at = $user->expiresAt->toMutable();
        }
        $service->status = match (true) {
            ! $service->is_active && $service->disabled_by !== 'system' => ServiceStatus::Disabled,
            $service->volume_bytes > 0 && $service->used_bytes >= $service->volume_bytes => ServiceStatus::Limited,
            $service->expires_at !== null && $service->expires_at->isPast() => ServiceStatus::Expired,
            $user->status === 'disabled' && $service->disabled_by !== 'system' => ServiceStatus::Disabled,
            $this->isOnHold($service) => ServiceStatus::OnHold,
            default => ServiceStatus::Active,
        };
        $over = in_array($service->status, [ServiceStatus::Limited, ServiceStatus::Expired], true);
        if ($over && $service->is_active && ! $driver->enforcesLimits() && $this->serverOf($service)->can('update')) {
            $service->fill(['is_active' => false, 'disabled_by' => 'system']);
            $driver->updateUser((string) $service->panel_id, $this->spec($service));
        }
        $service->save();
        if ($before !== $service->status && $before !== ServiceStatus::Pending) {
            $this->hooks->fire('service.status_changed', $service, $before);
        }

        return $service;
    }

    private function absorb(Service $service, PanelUser $user, ?int $rawOverride = null): void
    {
        $meta = $service->meta ?? [];
        $raw = $rawOverride ?? $user->usedBytes;
        if (! empty($user->meta['counter'])) {
            // شمارنده‌ای که با ری‌استارت سرور صفر می‌شود: فقط افزایش‌ها جمع زده می‌شود
            $last = (int) ($meta['counter_last'] ?? 0);
            $service->used_bytes = max(0, $service->used_bytes + ($raw >= $last ? $raw - $last : $raw));
            $meta['counter_last'] = $raw;
        } else {
            $service->used_bytes = max(0, (int) ($meta['usage_base'] ?? 0) + max(0, $raw - (int) ($meta['usage_offset'] ?? 0)));
        }
        if (! empty($user->meta['keep'])) {
            $service->secrets = $user->meta['keep'];
        }
        unset($meta['missing']);
        $service->meta = $meta;
        if ($user->links !== []) {
            $service->links = $user->links;
        }
        if ($user->subscriptionUrl !== null) {
            $service->upstream_url = $user->subscriptionUrl;
        }
        $service->online_at = $user->onlineAt?->toMutable() ?? $service->online_at;
        $service->synced_at = now();
        Cache::forget("sub:{$service->id}");
        // اگر رمز پنل (SHADORA) عوض شده باشد، حساب نرم‌افزار هم همان را داشته باشد
        $this->credentials->mirror($service);
    }
}
