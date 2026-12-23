<?php

declare(strict_types=1);

namespace Modules\PanelRemnawave;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Http\Client\PendingRequest;

final class Remnawave extends Driver
{
    public static function key(): string
    {
        return 'remnawave';
    }

    public static function label(): string
    {
        return 'Remnawave';
    }

    public static function color(): string
    {
        return '#06b6d4';
    }

    public static function authMethods(): array
    {
        return ['api_key', 'password'];
    }

    public static function probes(): array
    {
        return ['api/auth/status', 'api/internal-squads'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        if (isset($probes->json('api/auth/status')['response']['isLoginAllowed'])) {
            return 98;
        }

        return $probes->status('api/internal-squads') === 401 ? 60 : 0;
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        $this->api('GET', 'api/internal-squads');
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => true, 'subscription' => true, 'links' => false, 'revoke' => true, 'device_limit' => true, 'on_hold' => false];
    }

    public function structure(): array
    {
        $squads = (array) ($this->api('GET', 'api/internal-squads')['internalSquads'] ?? []);

        return ['inbounds' => array_values(array_map(fn (array $s): array => ['id' => (string) $s['uuid'], 'name' => (string) $s['name'], 'protocol' => ($s['info']['inboundsCount'] ?? '?').' inbound', 'enabled' => true], $squads)), 'label' => 'Squad'];
    }

    public function stats(): array
    {
        $s = $this->api('GET', 'api/system/stats');

        return ['version' => null, 'users' => $s['users']['totalUsers'] ?? null, 'online' => $s['onlineStats']['onlineNow'] ?? null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $squads = $spec->inbounds ?: array_column($this->structure()['inbounds'] ?? [], 'id');

        return $this->toUser($this->api('POST', 'api/users', [
            'username' => $spec->username, 'activeInternalSquads' => array_values($squads), 'trafficLimitStrategy' => 'NO_RESET', 'description' => $spec->note, 'telegramId' => $spec->telegramId, ...$this->limits($spec), ...array_filter($spec->keep),
        ]));
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser($this->raw($id));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $data = ['username' => $id, 'status' => $spec->enabled ? 'ACTIVE' : 'DISABLED', ...$this->limits($spec)];
        if ($spec->expiresAt?->isPast()) {
            // این پنل تاریخ گذشته را نمی‌پذیرد: کاربر منقضی دست نمی‌خورد و کاربر زنده یک دقیقه بعد منقضی می‌شود
            if (self::time($this->raw($id)['expireAt'] ?? null)?->isPast()) {
                unset($data['expireAt']);
                if ($spec->enabled) {
                    unset($data['status']);
                }
            } else {
                $data['expireAt'] = now()->utc()->addMinute()->format('Y-m-d\TH:i:s.000\Z');
            }
        }

        return $this->toUser($this->api('PATCH', 'api/users', $data));
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $user = $this->raw($id);
        if (($user['status'] === 'DISABLED') === $enabled) {
            $this->action($user, $enabled ? 'enable' : 'disable');
        }
    }

    public function deleteUser(string $id): void
    {
        $this->api('DELETE', 'api/users/'.$this->identifier($this->raw($id)));
    }

    public function resetUsage(string $id): void
    {
        $this->action($this->raw($id), 'reset-traffic');
    }

    public function revoke(string $id): PanelUser
    {
        return $this->toUser($this->action($this->raw($id), 'revoke'));
    }

    public function listUsers(): iterable
    {
        for ($start = 0; ; $start += 200) {
            $page = $this->api('GET', 'api/users', ['start' => $start, 'size' => 200]);
            foreach ($page['users'] ?? [] as $user) {
                yield $this->toUser($user);
            }
            if (count($page['users'] ?? []) < 200) {
                return;
            }
        }
    }

    /** @return array<string,mixed> */
    private function limits(UserSpec $spec): array
    {
        // این پنل تاریخ انقضا را اجباری می‌داند؛ سال ۲۰۹۹ یعنی بدون انقضا
        return ['trafficLimitBytes' => $spec->volumeBytes, 'expireAt' => ($spec->expiresAt ?? now()->toImmutable()->setDate(2099, 1, 1))->format('Y-m-d\TH:i:s.000\Z'), ...($spec->deviceLimit > 0 ? ['hwidDeviceLimit' => $spec->deviceLimit] : [])];
    }

    /** @return array<string,mixed> */
    private function raw(string $username): array
    {
        return $this->api('GET', 'api/users/by-username/'.rawurlencode($username));
    }

    /**
     * شناسه در نسخه ۲ از نوع uuid و در نسخه ۳ عددی است.
     *
     * @param  array<string,mixed>  $user
     */
    private function identifier(array $user): string
    {
        return (string) ($user['uuid'] ?? $user['id']);
    }

    /**
     * @param  array<string,mixed>  $user
     * @return array<string,mixed>
     */
    private function action(array $user, string $action): array
    {
        return $this->api('POST', 'api/users/'.$this->identifier($user)."/actions/{$action}");
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function api(string $method, string $path, array $data = []): array
    {
        $response = $this->send($this->authorized(), $method, $path, $data);
        if ($response->status() === 401 && $this->credential('api_key') === '') {
            $this->forgetSession();
            $response = $this->send($this->authorized(), $method, $path, $data);
        }

        return (array) $this->ensureOk($response)->json('response');
    }

    protected function http(): PendingRequest
    {
        // این پنل اتصال مستقیم بدون هدرهای پروکسی را قطع می‌کند
        return parent::http()->withHeaders(['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Proto' => 'https']);
    }

    private function authorized(): PendingRequest
    {
        if ($this->credential('api_key') !== '') {
            return $this->http()->withToken($this->credential('api_key'));
        }

        // توکن ورود مدیر فقط همراه این سرآیند پذیرفته می‌شود؛ بدون آن پنل به همه درخواست‌ها 403 می‌دهد
        return $this->http()->withHeaders(['X-Remnawave-Client-Type' => 'browser'])->withToken((string) $this->session(function (): string {
            $response = $this->send($this->http(), 'POST', 'api/auth/login', ['username' => $this->credential('username'), 'password' => $this->credential('password')]);
            if (in_array($response->status(), [400, 401, 403], true)) {
                throw PanelException::auth();
            }

            return (string) $this->ensureOk($response)->json('response.accessToken');
        }));
    }

    /** @param array<string,mixed> $u */
    private function toUser(array $u): PanelUser
    {
        return new PanelUser(
            id: (string) $u['username'], username: (string) $u['username'], status: strtolower((string) $u['status']), usedBytes: (int) ($u['userTraffic']['usedTrafficBytes'] ?? $u['usedTrafficBytes'] ?? 0), volumeBytes: (int) ($u['trafficLimitBytes'] ?? 0), expiresAt: self::time($u['expireAt'] ?? null),
            subscriptionUrl: $this->absolute($u['subscriptionUrl'] ?? null), onlineAt: self::time($u['userTraffic']['onlineAt'] ?? $u['onlineAt'] ?? null),
            meta: ['keep' => array_filter(array_intersect_key($u, array_flip(['vlessUuid', 'trojanPassword', 'ssPassword', 'shortUuid']))), 'inbounds' => array_column((array) ($u['activeInternalSquads'] ?? []), 'uuid')],
        );
    }
}
