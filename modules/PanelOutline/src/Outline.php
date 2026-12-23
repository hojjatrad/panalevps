<?php

declare(strict_types=1);

namespace Modules\PanelOutline;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;

/** Outline انقضا و خاموش/روشن ندارد؛ ربات با صفر کردن سقف حجم کاربر را قطع می‌کند. */
final class Outline extends Driver
{
    public static function key(): string
    {
        return 'outline';
    }

    public static function label(): string
    {
        return 'Outline';
    }

    public static function color(): string
    {
        return '#10b981';
    }

    public static function authMethods(): array
    {
        return ['url'];
    }

    public static function probes(): array
    {
        return ['server', 'access-keys'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        return isset($probes->json('server')['serverId']) ? 100 : (isset($probes->json('access-keys')['accessKeys']) ? 90 : 0);
    }

    public function authenticate(): void
    {
        $this->ensureOk($this->send($this->http(), 'GET', 'server'));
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
        return ['version' => $this->ensureOk($this->send($this->http(), 'GET', 'server'))->json('version'), 'users' => count($this->keys()), 'online' => null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $key = (array) $this->ensureOk($this->send($this->http(), 'POST', 'access-keys', ['name' => $spec->username, ...($spec->volumeBytes > 0 ? ['limit' => ['bytes' => $spec->volumeBytes]] : [])]))->json();

        return $this->toUser($key, 0);
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser((array) $this->ensureOk($this->send($this->http(), 'GET', 'access-keys/'.rawurlencode($id)))->json(), $this->usage()[$id] ?? 0);
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $this->limit($id, $spec->enabled ? $spec->volumeBytes : null);

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        // مقدار اصلی سقف حجم را ServiceManager با updateUser برمی‌گرداند
        $this->limit($id, $enabled ? 0 : null);
    }

    public function deleteUser(string $id): void
    {
        $this->ensureOk($this->send($this->http(), 'DELETE', 'access-keys/'.rawurlencode($id)));
    }

    public function listUsers(): iterable
    {
        $usage = $this->usage();
        foreach ($this->keys() as $key) {
            yield $this->toUser($key, $usage[$key['id']] ?? 0);
        }
    }

    /** null یعنی قطع کامل و صفر یعنی بدون سقف. */
    private function limit(string $id, ?int $bytes): void
    {
        $path = 'access-keys/'.rawurlencode($id).'/data-limit';
        $this->ensureOk($bytes === 0 ? $this->send($this->http(), 'DELETE', $path) : $this->send($this->http(), 'PUT', $path, ['limit' => ['bytes' => $bytes ?? 0]]));
    }

    /** @return list<array<string,mixed>> */
    private function keys(): array
    {
        return array_values((array) $this->ensureOk($this->send($this->http(), 'GET', 'access-keys'))->json('accessKeys'));
    }

    /** @return array<string,int> */
    private function usage(): array
    {
        return (array) $this->ensureOk($this->send($this->http(), 'GET', 'metrics/transfer'))->json('bytesTransferredByUserId');
    }

    /** @param array<string,mixed> $key */
    private function toUser(array $key, int $used): PanelUser
    {
        $limit = $key['dataLimit']['bytes'] ?? null;

        return new PanelUser(id: (string) $key['id'], username: (string) ($key['name'] ?? ''), status: $limit === 0 ? 'disabled' : ($limit !== null && $used >= $limit ? 'limited' : 'active'), usedBytes: $used, volumeBytes: (int) ($limit ?? 0), links: [((string) $key['accessUrl']).'#'.rawurlencode((string) ($key['name'] ?? ''))]);
    }
}
