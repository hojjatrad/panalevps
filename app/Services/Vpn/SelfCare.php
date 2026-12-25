<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\AppAccount;
use App\Models\Inbound;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Vpn\PanelException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * کارهایی که مشتری روی سرویس خودش انجام می‌دهد. اجازه هر کار (تنظیمات، قابلیت پنل و وضعیت سرویس)
 * فقط اینجا بررسی می‌شود تا ربات، مینی‌اپ و نرم‌افزار اختصاصی هیچ‌وقت با هم فرق نکنند.
 */
final class SelfCare
{
    private const LIVE = [ServiceStatus::Active, ServiceStatus::OnHold];

    public function __construct(private readonly ServiceManager $manager, private readonly CredentialService $credentials, private readonly ServerPicker $picker, private readonly InboundService $inbounds) {}

    /**
     * دکمه‌هایی که برای این سرویس معنی دارند و قیمت حجم و زمان اضافه.
     *
     * @return array{renew:bool, auto_renew:bool, volume:bool, days:bool, toggle:bool, revoke:bool, location:bool, protocol:bool, transfer:bool, delete:bool, gb_price:int, day_price:int}
     */
    public function abilities(Service $s): array
    {
        $bot = $s->bot_id;
        $live = in_array($s->status, self::LIVE, true);
        $byAdmin = $s->disabled_by === 'admin';
        $buy = ($s->server?->can('update') ?? false) && ! $s->is_test && ! $byAdmin && $s->status !== ServiceStatus::Pending;
        $gb = (int) ($s->product?->option('gb_price') ?: setting('services.gb_price', 0, $bot));
        $day = (int) ($s->product?->option('day_price') ?: setting('services.day_price', 0, $bot));

        return [
            'renew' => $buy, 'auto_renew' => $buy && $s->product_id !== null && (bool) setting('services.auto_renew', true, $bot),
            'volume' => $buy && $gb > 0 && $s->volume_bytes > 0, 'days' => $buy && $day > 0 && ($s->expires_at !== null || $s->status === ServiceStatus::OnHold),
            'toggle' => setting('services.user_toggle', true, $bot) && ($s->server?->can('toggle') ?? false) && ! $byAdmin && ($live || $s->status === ServiceStatus::Disabled),
            'revoke' => setting('services.user_revoke', true, $bot) && ($s->server?->can('revoke') ?? false) && $live,
            'location' => setting('services.user_location', false, $bot) && $live && ! $s->is_test && $s->product_id !== null,
            'protocol' => setting('services.user_protocol', false, $bot) && $live && ! $s->is_test && ($s->server?->can('create') ?? false) && $this->inbounds->alternatives($s)->isNotEmpty(),
            'transfer' => setting('services.user_transfer', false, $bot) && $live && ! $s->is_test,
            'delete' => ! $live && ! in_array($s->status, [ServiceStatus::Disabled, ServiceStatus::Pending], true),
            'gb_price' => $gb, 'day_price' => $day,
        ];
    }

    private function assert(Service $service, string $ability): void
    {
        $this->abilities($service)[$ability] || throw new ShopException(bt('service.not_allowed'));
    }

    /** مصرف لحظه‌ای؛ فقط اگر داده قدیمی باشد از پنل خوانده می‌شود تا صفحه کند نشود. نتیجه false یعنی پنل جواب نداد. */
    public function fresh(Service $service): bool
    {
        if ($service->status === ServiceStatus::Pending || $service->server === null || $service->synced_at?->gt(now()->subMinutes(2)) || ! Cache::add("sync-view:{$service->id}", 1, 60)) {
            return true;
        }
        try {
            $this->manager->sync($service);

            return true;
        } catch (PanelException) {
            return false;
        }
    }

    public function toggle(Service $service, ?bool $active = null): Service
    {
        $this->assert($service, 'toggle');

        return $this->manager->setActive($service, $active ?? ! $service->is_active, 'user');
    }

    public function autoRenew(Service $service, ?bool $on = null): Service
    {
        if (! setting('services.auto_renew', true, $service->bot_id)) {
            throw new ShopException(bt('service.auto_disabled'));
        }
        $service->update(['auto_renew' => $on ?? ! $service->auto_renew]);

        return $service;
    }

    public function revoke(Service $service): Service
    {
        $this->assert($service, 'revoke');
        if (! Cache::add("revoke:{$service->id}", 1, 60)) {
            throw new ShopException(bt('common.too_fast'));
        }

        return $this->manager->revoke($service);
    }

    public function rename(Service $service, string $name): Service
    {
        $name = trim(Str::limit(preg_replace('/\s+/u', ' ', $name) ?? '', 40, ''));
        if ($name === '') {
            throw new ShopException(bt('service.ask_name'));
        }
        $service->update(['name' => $name]);

        return $service;
    }

    /** فقط سرویس تمام‌شده از فهرست پاک می‌شود. */
    public function delete(Service $service): void
    {
        $this->assert($service, 'delete');
        $this->manager->delete($service);
    }

    /** @return Collection<int, Inbound> پروتکل‌هایی که مشتری می‌تواند انتخاب کند */
    public function protocols(Service $service): Collection
    {
        $this->assert($service, 'protocol');

        return $this->inbounds->alternatives($service);
    }

    public function switchProtocol(Service $service, int $inboundId): Service
    {
        $inbound = $this->protocols($service)->firstWhere('id', $inboundId) ?? throw new ShopException(bt('service.no_protocol'));
        if (! Cache::add("protocol:{$service->id}", 1, 60)) {
            throw new ShopException(bt('common.too_fast'));
        }

        return $this->manager->switchInbound($service, $inbound);
    }

    /** @return Collection<int, Server> از هر لوکیشن یک سرور */
    public function destinations(Service $service): Collection
    {
        $this->assert($service, 'location');
        $servers = $service->product !== null ? $this->picker->candidates($service->product, $service->bot)->reject(fn (Server $x): bool => $x->id === $service->server_id)->unique('location_id')->values() : collect();
        if ($servers->isEmpty()) {
            throw new ShopException(bt('service.no_location'));
        }

        return $servers;
    }

    /** لینک و رمز عوض می‌شود تا مالک قبلی دیگر دسترسی نداشته باشد. */
    public function transfer(User $from, Service $service, User $to): void
    {
        $this->assert($service, 'transfer');
        if ($to->id === $from->id || $to->bot_id !== $service->bot_id || $service->user_id !== $from->id) {
            throw new ShopException(bt('service.not_allowed'));
        }
        if ($service->server?->can('revoke')) {
            $this->manager->revoke($service);
        }
        $service->update(['user_id' => $to->id, 'auto_renew' => false]);
        $account = AppAccount::query()->where('service_id', $service->id)->first();
        if ($account !== null) {
            $account->update(['user_id' => $to->id]);
            $this->credentials->regenerate($account);
        }
        $service->record('transferred', $from->displayName(), ['from' => $from->id, 'to' => $to->id]);
    }

    /** رمزی که مشتری خودش انتخاب می‌کند. */
    public static function assertPassword(string $password): void
    {
        if (preg_match('/^(?=.*[A-Za-z])(?=.*\d)[\x21-\x7e]{8,64}$/', $password) !== 1) {
            throw new ShopException(bt('service.weak_password'));
        }
    }
}
