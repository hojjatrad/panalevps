<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Enums\ServiceStatus;
use App\Models\Bot;
use App\Models\Location;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Server;
use Illuminate\Database\Eloquent\Collection;

/** انتخاب سرور با در نظر گرفتن ظرفیت، سلامت و روش تقسیم بار. */
final class ServerPicker
{
    public function __construct(private readonly InboundService $inbounds) {}

    /** @return Collection<int, Server> سرورهای مناسب، بهترین اول */
    public function candidates(Product $product, Bot $bot, ?int $locationId = null): Collection
    {
        // ربات نماینده فقط روی سرورهای مجاز نماینده می‌فروشد؛ اگر هیچ سرور مجازی نباشد، هیچ سروری انتخاب نمی‌شود
        $allowed = $bot->reseller_id !== null ? array_map('intval', (array) (Reseller::query()->find($bot->reseller_id)?->server_ids ?? [])) : null;
        $servers = $product->servers()->active()->where('accepts_sales', true)->where('status', '!=', 'down')
            ->where(fn ($q) => $q->whereNull('servers.bot_id')->orWhere('servers.bot_id', $bot->id))
            ->when($locationId, fn ($q) => $q->where('servers.location_id', $locationId))
            ->when($allowed !== null, fn ($q) => $q->whereIn('servers.id', $allowed ?? []))
            ->with(['location', 'inbounds' => fn ($q) => $q->withTrashed()])->withCount(['services as load_count' => fn ($q) => $q->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold, ServiceStatus::Pending])])->get()
            ->filter(fn (Server $s): bool => ($s->capacity === null || $s->load_count < $s->capacity) && $this->inbounds->usable($s, InboundService::chosen($s->getRelationValue('pivot'))) !== null);

        return match (setting('shop.balancing', 'least')) {
            'random' => $servers->shuffle()->values(),
            'weighted' => $servers->sortBy(fn (Server $s): float => $s->load_count / max(1, $s->weight))->values(),
            default => $servers->sortBy('load_count')->values(),
        };
    }

    /** @return Collection<int, Location> */
    public function locations(Product $product, Bot $bot): Collection
    {
        $ids = $this->candidates($product, $bot)->pluck('location_id')->filter()->unique();

        return Location::query()->active()->whereIn('id', $ids)->orderBy('sort')->get();
    }
}
