<?php

declare(strict_types=1);

namespace Modules\PanelMarzban;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;

/** مرزنشین: مسیرهای جمع (users) و «سرویس» به‌جای Inbound. */
final class Marzneshin extends Marzban
{
    public static function key(): string
    {
        return 'marzneshin';
    }

    public static function label(): string
    {
        return 'Marzneshin (مرزنشین)';
    }

    public static function color(): string
    {
        return '#f59e0b';
    }

    public static function optionFields(): array
    {
        return [];
    }

    public static function probes(): array
    {
        return ['api/admins/token', 'api/services', 'api/system/stats/users'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        // GET روی admins/token با مسیر admins/{username} یکی می‌شود و به‌جای 405 کد 401 می‌دهد
        return in_array($probes->status('api/admins/token'), [401, 405], true) && $probes->status('api/services') === 401 && $probes->status('api/system/stats/users') === 401 ? 97 : 0;
    }

    protected function tokenPath(): string
    {
        return 'api/admins/token';
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        $this->api('GET', 'api/services', ['page' => 1, 'size' => 1]);
    }

    public function structure(): array
    {
        $items = (array) ($this->api('GET', 'api/services', ['page' => 1, 'size' => 100])['items'] ?? []);

        return ['inbounds' => array_values(array_map(fn (array $s): array => ['id' => (int) $s['id'], 'name' => (string) ($s['name'] ?? 'service-'.$s['id']), 'protocol' => count($s['inbound_ids'] ?? []).' inbound', 'enabled' => true], $items)), 'label' => 'سرویس'];
    }

    public function stats(): array
    {
        $s = $this->api('GET', 'api/system/stats/users');

        return ['version' => null, 'users' => $s['total'] ?? null, 'online' => $s['online'] ?? null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $services = array_map('intval', $spec->inbounds) ?: array_column($this->structure()['inbounds'] ?? [], 'id');

        return $this->toUser($this->api('POST', 'api/users', [
            'username' => strtolower($spec->username), 'service_ids' => $services, 'note' => mb_substr($spec->note, 0, 480), 'data_limit_reset_strategy' => 'no_reset', ...$this->limits($spec), ...(isset($spec->keep['key']) ? ['key' => $spec->keep['key']] : []),
        ]));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $user = $this->toUser($this->api('PUT', $this->userPath($id), ['username' => $id, ...$this->limits($spec)]));
        $this->setEnabled($id, $spec->enabled);

        return $user;
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $current = $this->api('GET', $this->userPath($id));
        if ((bool) ($current['enabled'] ?? true) !== $enabled) {
            $this->api('POST', $this->userPath($id).($enabled ? '/enable' : '/disable'));
        }
    }

    public function listUsers(): iterable
    {
        for ($page = 1; ; $page++) {
            $result = $this->api('GET', 'api/users', ['page' => $page, 'size' => 100]);
            foreach ($result['items'] ?? [] as $user) {
                yield $this->toUser($user);
            }
            if ($page >= (int) ($result['pages'] ?? 1)) {
                return;
            }
        }
    }

    protected function userPath(string $id): string
    {
        return 'api/users/'.rawurlencode($id);
    }

    protected function limits(UserSpec $spec): array
    {
        return ['data_limit' => $spec->volumeBytes, ...match (true) {
            $spec->onHold && $spec->days > 0 => ['expire_strategy' => 'start_on_first_use', 'usage_duration' => $spec->days * 86400],
            $spec->expiresAt !== null => ['expire_strategy' => 'fixed_date', 'expire_date' => $spec->expiresAt->format('Y-m-d\TH:i:s')],
            default => ['expire_strategy' => 'never'],
        }];
    }

    protected function toUser(array $u): PanelUser
    {
        $status = match (true) {
            ! empty($u['data_limit_reached']) => 'limited', ! empty($u['expired']) => 'expired', ! ($u['enabled'] ?? true) => 'disabled',
            ($u['expire_strategy'] ?? '') === 'start_on_first_use' && empty($u['expire_date']) => 'on_hold', default => 'active',
        };

        return new PanelUser(
            id: (string) $u['username'], username: (string) $u['username'], status: $status, usedBytes: (int) ($u['used_traffic'] ?? 0), volumeBytes: (int) ($u['data_limit'] ?? 0), expiresAt: self::time($u['expire_date'] ?? null), subscriptionUrl: $this->absolute($u['subscription_url'] ?? null),
            onlineAt: self::time($u['online_at'] ?? null), meta: ['keep' => array_filter(['key' => $u['key'] ?? null]), 'inbounds' => $u['service_ids'] ?? []],
        );
    }

    public function capabilities(): array
    {
        return [...parent::capabilities(), 'links' => false];
    }
}
