<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Vpn\Driver;
use App\Vpn\PanelRegistry;
use Illuminate\Support\Collection;

/**
 * اینباندهای هر سرور. فهرست همیشه از خود پنل خوانده می‌شود؛ نام نمایشی و کلید فروش مال ماست و با همگام‌سازی عوض نمی‌شود.
 */
final class InboundService
{
    public function __construct(private readonly PanelRegistry $panels) {}

    /** ساختار را از پنل می‌خواند و فهرست را تازه می‌کند. */
    public function refresh(Server $server): int
    {
        $server->forceFill(['structure' => $this->panels->for($server)->structure()])->saveQuietly();

        return $this->sync($server);
    }

    /** فهرست را با آخرین ساختار خوانده‌شده سرور یکی می‌کند. */
    public function sync(Server $server): int
    {
        $items = array_values(array_filter((array) ($server->structure['inbounds'] ?? []), fn (mixed $i): bool => is_array($i) && isset($i['id'])));
        /** @var Collection<string, Inbound> $rows */
        $rows = Inbound::query()->withTrashed()->where('server_id', $server->id)->get()->keyBy('remote_id');
        foreach ($items as $sort => $item) {
            $id = mb_substr((string) $item['id'], 0, 120);
            $remote = ['protocol' => isset($item['protocol']) ? mb_substr((string) $item['protocol'], 0, 40) : null, 'port' => isset($item['port']) && (int) $item['port'] > 0 ? (int) $item['port'] : null, 'remote_enabled' => (bool) ($item['enabled'] ?? true), 'missing_at' => null];
            $row = $rows->pull($id);
            if ($row === null) {
                Inbound::query()->create(['server_id' => $server->id, 'remote_id' => $id, 'name' => mb_substr((string) ($item['name'] ?? $id), 0, 120), 'sort' => $sort, ...$remote]);
            } else {
                $row->fill($remote)->saveQuietly(); // تغییر خود پنل کار مدیر نیست و در تاریخچه نوشته نمی‌شود
            }
        }
        // ساختار خالی معمولاً یعنی خواندن ناموفق بوده، نه این که همه اینباندها حذف شده باشند
        if ($items !== []) {
            foreach ($rows->whereNull('missing_at') as $gone) {
                $gone->fill(['missing_at' => now()])->saveQuietly();
            }
        }

        return count($items);
    }

    /**
     * شناسه‌هایی که سرویس تازه باید روی آن‌ها ساخته شود. فهرست خالی یعنی انتخاب با خود پنل و null یعنی همه خاموش‌اند.
     *
     * @param  list<int|string>  $wanted  انتخاب محصول؛ خالی یعنی همه
     * @return list<int|string>|null
     */
    public function usable(Server $server, array $wanted): ?array
    {
        $rows = $server->relationLoaded('inbounds') ? $server->inbounds : $server->inbounds()->withTrashed()->get();
        if ($rows->isEmpty()) {
            return $wanted; // پنل‌هایی مثل WireGuard اینباند ندارند
        }
        $off = $rows->reject(fn (Inbound $i): bool => $i->sells())->pluck('remote_id')->flip();
        if ($wanted === [] && $off->isEmpty()) {
            return [];
        }
        if ($wanted === []) {
            // اگر محصول هیچ پلنی انتخاب نکرده باشد، فقط اولین پلن فعال سرور استفاده می‌شود (نه همه پلن‌ها، که پلن تست را هم وارد می‌کرد)
            $wanted = $this->ids($server, $rows->filter(fn (Inbound $i): bool => $i->sells())->sortBy('sort')->take(1)->pluck('remote_id')->all());
        }
        $left = array_values(array_filter($wanted, fn (int|string $id): bool => ! $off->has((string) $id)));

        return $left === [] ? null : $left;
    }

    /**
     * انتخاب محصول برای یک سرور؛ از رابطه محصول و سرور خوانده می‌شود.
     *
     * @return list<int|string>
     */
    public static function chosen(?object $pivot): array
    {
        $raw = $pivot !== null && method_exists($pivot, 'getAttribute') ? (string) $pivot->getAttribute('inbounds') : '';

        return array_values((array) (json_decode($raw, true) ?: []));
    }

    /** محصول‌هایی که فقط همین اینباند را روی این سرور انتخاب کرده‌اند و با حذف آن دیگر ساخته نمی‌شوند. */
    public function productsRelyingOn(Inbound $inbound): int
    {
        return Product::query()->whereHas('servers', fn ($q) => $q->where('servers.id', $inbound->server_id))->with(['servers' => fn ($q) => $q->where('servers.id', $inbound->server_id)])->get()
            ->filter(fn (Product $p): bool => array_map('strval', self::chosen($p->servers->first()?->getRelationValue('pivot'))) === [$inbound->remote_id])->count();
    }

    /**
     * اینباندهایی که مشتری می‌تواند سرویسش را به آن‌ها ببرد: روشن، مجاز برای همان محصول و غیر از جایی که الان هست.
     *
     * @return Collection<int, Inbound>
     */
    public function alternatives(Service $service): Collection
    {
        $server = $service->server;
        $product = $service->product;
        if ($server === null || $product === null) {
            return collect();
        }
        $chosen = array_map('strval', self::chosen($product->servers()->where('servers.id', $server->id)->first()?->getRelationValue('pivot')));
        $current = array_map('strval', $service->inbounds ?? []);

        return $server->inbounds()->orderBy('sort')->orderBy('id')->get()->toBase()
            ->filter(fn (Inbound $i): bool => $i->sells() && ($chosen === [] || in_array($i->remote_id, $chosen, true)) && $current !== [$i->remote_id])->values();
    }

    /** @return class-string<Driver>|null پنلی که ساخت و حذف اینباند را از راه API پشتیبانی می‌کند */
    public function manager(?Server $server): ?string
    {
        $class = $server !== null ? ($this->panels->all()[$server->driver] ?? null) : null;

        return $class !== null && $class::inboundPresets() !== [] ? $class : null;
    }

    /** @return list<string> کلید درایورهایی که اینباند می‌سازند */
    public function managers(): array
    {
        return array_keys(array_filter($this->panels->all(), fn (string $class): bool => $class::inboundPresets() !== []));
    }

    /** @param array<string,mixed> $input */
    public function create(Server $server, array $input): Inbound
    {
        $this->assertManaged($server);
        $id = $this->panels->for($server)->createInbound($input);
        $this->refresh($server);

        return Inbound::query()->where('server_id', $server->id)->where('remote_id', $id)->first() ?? throw new ShopException('اینباند ساخته شد ولی در فهرست پنل دیده نشد. «خواندن دوباره از پنل» را بزنید.');
    }

    /** روشن و خاموش کردن روی خود پنل؛ برخلاف کلید فروش، کاربران فعلی را هم قطع و وصل می‌کند. */
    public function switchRemote(Inbound $inbound, bool $on): void
    {
        $server = $inbound->server ?? throw new ShopException('سرور این اینباند حذف شده است.');
        $this->assertManaged($server);
        $this->panels->for($server)->switchInbound($inbound->remote_id, $on);
        $this->refresh($server);
    }

    public function deleteRemote(Inbound $inbound): void
    {
        $server = $inbound->server;
        if ($server === null || $inbound->missing_at !== null) {
            return; // روی پنل دیگر وجود ندارد
        }
        if ($this->manager($server) === null) {
            throw new ShopException('این اینباند هنوز روی پنل هست. اول آن را در خود پنل حذف کنید و بعد «خواندن دوباره از پنل» را بزنید.');
        }
        $current = collect((array) ($this->panels->for($server)->structure()['inbounds'] ?? []))->first(fn (array $i): bool => (string) $i['id'] === $inbound->remote_id);
        if ($current !== null && ($clients = (int) ($current['clients'] ?? 0)) > 0) {
            throw new ShopException('روی این اینباند '.Fa::digits($clients).' کاربر هست و با حذف آن قطع می‌شوند. اول کاربران را منتقل یا حذف کنید.');
        }
        $current !== null && $this->panels->for($server)->deleteInbound($inbound->remote_id);
        $this->refresh($server);
    }

    /**
     * شناسه بعضی پنل‌ها عدد و بعضی متن است؛ نوع اصلی از ساختار سرور برمی‌گردد.
     *
     * @param  array<int, string>  $ids
     * @return list<int|string>
     */
    public function ids(Server $server, array $ids): array
    {
        $known = [];
        foreach ((array) ($server->structure['inbounds'] ?? []) as $item) {
            $known[(string) ($item['id'] ?? '')] = $item['id'] ?? '';
        }

        return array_values(array_map(fn (string $id): int|string => $known[$id] ?? $id, $ids));
    }

    private function assertManaged(Server $server): void
    {
        if ($this->manager($server) === null) {
            throw new ShopException('این پنل ساخت و تغییر اینباند را از بیرون قبول نمی‌کند. در خود پنل بسازید و بعد «خواندن دوباره از پنل» را بزنید.');
        }
    }
}
