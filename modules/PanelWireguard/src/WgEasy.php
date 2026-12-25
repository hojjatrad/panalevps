<?php

declare(strict_types=1);

namespace Modules\PanelWireguard;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;

final class WgEasy extends Driver
{
    public static function key(): string
    {
        return 'wg-easy';
    }

    public static function label(): string
    {
        return 'WireGuard (wg-easy)';
    }

    public static function color(): string
    {
        return '#b91c1c';
    }

    public static function probes(): array
    {
        return ['api/client', 'api/session', 'api/information', 'api/wireguard/client', 'api/release'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        if (array_key_exists('requiresPassword', $probes->json('api/session'))) {
            return 95; // نسخه ۱۴
        }
        $info = $probes->json('api/information');

        return isset($info['currentRelease']) || isset($info['latestRelease']) ? 95 : ($probes->status('api/client') === 401 && $probes->status('api/wireguard/client') !== 401 ? 60 : 0);
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        Cache::forget($this->versionKey());
        $this->clients();
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => false, 'subscription' => false, 'links' => true, 'revoke' => false, 'device_limit' => false, 'on_hold' => false];
    }

    public function enforcesLimits(): bool
    {
        return false;
    }

    public function stats(): array
    {
        $clients = $this->clients();

        return ['version' => $this->modern() ? '15+' : '14', 'users' => count($clients), 'online' => count(array_filter($clients, fn (array $c): bool => ! empty($c['latestHandshakeAt']) && strtotime((string) $c['latestHandshakeAt']) > time() - 180))];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        // زمان و حجم را ربات کنترل می‌کند تا پس از تمدید نیازی به ویرایش کلاینت نباشد
        $result = $this->api('POST', $this->path(), $this->modern() ? ['name' => $spec->username, 'expiresAt' => null] : ['name' => $spec->username]);
        $id = (string) ($result['clientId'] ?? '');
        if ($id === '') {
            foreach ($this->clients() as $client) {
                $id = $client['name'] === $spec->username ? (string) $client['id'] : $id;
            }
        }

        return $this->getUser($id);
    }

    public function getUser(string $id): PanelUser
    {
        foreach ($this->clients() as $client) {
            if ((string) $client['id'] === $id) {
                return $this->toUser($client, true);
            }
        }
        throw PanelException::notFound();
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $this->setEnabled($id, $spec->enabled);

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->api('POST', $this->path($id).($enabled ? '/enable' : '/disable'));
    }

    public function deleteUser(string $id): void
    {
        $this->api('DELETE', $this->path($id));
    }

    public function listUsers(): iterable
    {
        foreach ($this->clients() as $client) {
            yield $this->toUser($client, false);
        }
    }

    /** @return list<array<string,mixed>> */
    private function clients(): array
    {
        if (! $this->modern()) {
            return array_values($this->api('GET', $this->path()));
        }
        $all = [];
        for ($page = 1; $page < 200; $page++) {
            $result = $this->api('GET', $this->path(), ['page' => $page, 'pageSize' => 100]);
            $items = array_is_list($result) ? $result : (array) ($result['clients'] ?? []);
            $all = [...$all, ...$items];
            if (array_is_list($result) || count($items) < 100) {
                break;
            }
        }

        return array_values($all);
    }

    private function path(?string $id = null): string
    {
        return ($this->modern() ? 'api/client' : 'api/wireguard/client').($id !== null ? '/'.rawurlencode($id) : '');
    }

    private function modern(): bool
    {
        return (bool) Cache::remember($this->versionKey(), 86400, fn (): int => array_key_exists('requiresPassword', (array) $this->send($this->http(), 'GET', 'api/session')->json()) ? 0 : 1);
    }

    private function versionKey(): string
    {
        return 'wgeasy-version:'.sha1($this->base());
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function api(string $method, string $path, array $data = []): array
    {
        return (array) $this->ensureOk($this->send($this->authorized(), $method, $path, $data))->json();
    }

    private function authorized(): PendingRequest
    {
        if ($this->modern()) {
            return $this->http()->withBasicAuth($this->credential('username'), $this->credential('password'));
        }

        return $this->http()->withHeaders(['Cookie' => (string) $this->session(function (): string {
            $response = $this->send($this->http(), 'POST', 'api/session', ['password' => $this->credential('password')]);
            if (! $response->successful()) {
                throw PanelException::auth();
            }

            return implode('; ', array_map(fn (array $c): string => $c['Name'].'='.$c['Value'], $response->cookies()->toArray()));
        })]);
    }

    /** @param array<string,mixed> $c */
    private function toUser(array $c, bool $withConfig): PanelUser
    {
        $config = $withConfig ? $this->ensureOk($this->send($this->authorized(), 'GET', $this->path((string) $c['id']).'/configuration'))->body() : '';

        return new PanelUser(
            id: (string) $c['id'], username: (string) $c['name'], status: ($c['enabled'] ?? true) ? 'active' : 'disabled', usedBytes: (int) ($c['transferRx'] ?? 0) + (int) ($c['transferTx'] ?? 0),
            links: $config !== '' ? [$config] : [], onlineAt: self::time($c['latestHandshakeAt'] ?? null),
            meta: ['counter' => true], // شمارنده با ری‌استارت صفر می‌شود؛ جمع مصرف را ربات نگه می‌دارد
        );
    }
}
