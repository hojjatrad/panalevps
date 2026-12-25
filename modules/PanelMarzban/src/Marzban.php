<?php

declare(strict_types=1);

namespace Modules\PanelMarzban;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Http\Client\PendingRequest;
use stdClass;

class Marzban extends Driver
{
    public static function key(): string
    {
        return 'marzban';
    }

    public static function label(): string
    {
        return 'Marzban (مرزبان)';
    }

    public static function color(): string
    {
        return '#3b82f6';
    }

    public static function authMethods(): array
    {
        return ['password', 'api_key'];
    }

    public static function optionFields(): array
    {
        return [Field::select('flow', 'Flow برای VLESS', ['' => 'بدون Flow', 'xtls-rprx-vision' => 'xtls-rprx-vision'])->default('')];
    }

    public static function probes(): array
    {
        return ['api/admin/token', 'api/system', 'api/groups', 'api/user_template', 'openapi.json'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        if ($probes->status('api/admin/token') !== 405 || $probes->status('api/system') !== 401) {
            return 0;
        }

        // پاسارگارد همین مسیرها را دارد ولی گروه هم دارد؛ مرزبان مسیر groups را نمی‌شناسد
        return $probes->status('api/groups') === 401 ? 45 : 95;
    }

    protected function tokenPath(): string
    {
        return 'api/admin/token';
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        $this->api('GET', 'api/system');
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => true, 'subscription' => true, 'links' => true, 'revoke' => true, 'device_limit' => false, 'on_hold' => true];
    }

    public function structure(): array
    {
        $inbounds = [];
        foreach ($this->api('GET', 'api/inbounds') as $protocol => $items) {
            foreach ($items as $item) {
                $inbounds[] = ['id' => (string) $item['tag'], 'name' => (string) $item['tag'], 'protocol' => (string) $protocol, 'port' => $item['port'] ?? null, 'enabled' => true];
            }
        }

        return ['inbounds' => $inbounds, 'nodes' => $this->nodes(), 'label' => 'Inbound'];
    }

    public function stats(): array
    {
        $s = $this->api('GET', 'api/system');

        return ['version' => $s['version'] ?? null, 'users' => $s['total_user'] ?? null, 'online' => $s['online_users'] ?? null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $inbounds = $this->inboundMap($spec->inbounds);
        $proxies = [];
        foreach (array_keys($inbounds) as $protocol) {
            $settings = (array) ($spec->keep['proxies'][$protocol] ?? []);
            if ($protocol === 'vless' && ($flow = $spec->flow ?: (string) $this->server->option('flow', '')) !== '') {
                $settings['flow'] = $flow;
            }
            $proxies[$protocol] = $settings === [] ? new stdClass : $settings;
        }

        return $this->toUser($this->api('POST', 'api/user', ['username' => $spec->username, 'proxies' => $proxies, 'inbounds' => $inbounds, 'data_limit_reset_strategy' => 'no_reset', 'note' => mb_substr($spec->note, 0, 480), ...$this->limits($spec), 'status' => $spec->onHold ? 'on_hold' : 'active']));
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser($this->api('GET', $this->userPath($id)));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        return $this->toUser($this->api('PUT', $this->userPath($id), [...$this->limits($spec), 'status' => ! $spec->enabled ? 'disabled' : ($spec->onHold ? 'on_hold' : 'active')]));
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->api('PUT', $this->userPath($id), ['status' => $enabled ? 'active' : 'disabled']);
    }

    public function deleteUser(string $id): void
    {
        // اول غیرفعال می‌شود تا Xray همان لحظه اتصال را قطع کند. مرزبان وقتی ادمین از فایل .env ساخته شده باشد،
        // کاربر را از دیتابیس پاک می‌کند ولی پیش از حذف از Xray خطای 500 می‌دهد و کاربر تا ری‌استارت بعدی وصل می‌ماند.
        $this->setEnabled($id, false);
        try {
            $this->api('DELETE', $this->userPath($id));
        } catch (PanelException $e) {
            if ($e->kind !== 'server' || $this->exists($id)) {
                throw $e;
            }
        }
    }

    private function exists(string $id): bool
    {
        try {
            $this->getUser($id);

            return true;
        } catch (PanelException $e) {
            return $e->kind !== 'not_found';
        }
    }

    public function resetUsage(string $id): void
    {
        $this->api('POST', $this->userPath($id).'/reset');
    }

    public function revoke(string $id): PanelUser
    {
        return $this->toUser($this->api('POST', $this->userPath($id).'/revoke_sub'));
    }

    public function listUsers(): iterable
    {
        for ($offset = 0; ; $offset += 200) {
            $page = $this->api('GET', 'api/users', ['offset' => $offset, 'limit' => 200]);
            foreach ($page['users'] ?? [] as $user) {
                yield $this->toUser($user);
            }
            if (count($page['users'] ?? []) < 200) {
                return;
            }
        }
    }

    protected function userPath(string $id): string
    {
        return 'api/user/'.rawurlencode($id);
    }

    /** @return array<string,mixed> */
    protected function limits(UserSpec $spec): array
    {
        return [
            'data_limit' => $spec->volumeBytes, 'expire' => $spec->onHold ? 0 : ($spec->expiresAt?->getTimestamp() ?? 0),
            'on_hold_expire_duration' => $spec->onHold ? $spec->days * 86400 : 0,
        ];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    protected function api(string $method, string $path, array $data = []): array
    {
        $response = $this->send($this->authorized(), $method, $path, $data);
        if ($response->status() === 401 && $this->credential('password') !== '') {
            $this->forgetSession();
            $response = $this->send($this->authorized(), $method, $path, $data);
        }

        return (array) $this->ensureOk($response)->json();
    }

    protected function authorized(): PendingRequest
    {
        return $this->http()->withToken($this->credential('api_key') ?: (string) $this->session(function (): string {
            $response = $this->send($this->http()->asForm(), 'POST', $this->tokenPath(), ['grant_type' => 'password', 'username' => $this->credential('username'), 'password' => $this->credential('password')]);
            if (in_array($response->status(), [400, 401, 403, 422], true)) {
                throw PanelException::auth();
            }

            return (string) $this->ensureOk($response)->json('access_token');
        }));
    }

    /**
     * تگ‌های انتخاب‌شده را بر اساس پروتکل دسته‌بندی می‌کند؛ بدون انتخاب یعنی همه.
     *
     * @param  list<int|string>  $tags
     * @return array<string,list<string>>
     */
    private function inboundMap(array $tags): array
    {
        $map = [];
        foreach ($this->api('GET', 'api/inbounds') as $protocol => $items) {
            foreach ($items as $item) {
                if ($tags === [] || in_array($item['tag'], $tags, true)) {
                    $map[$protocol][] = (string) $item['tag'];
                }
            }
        }
        if ($map === []) {
            throw PanelException::notFound('Inbound');
        }

        return $map;
    }

    /** @return list<array<string,mixed>> */
    protected function nodes(): array
    {
        try {
            return array_values(array_map(fn (array $n): array => ['name' => $n['name'] ?? '', 'status' => $n['status'] ?? ''], $this->api('GET', 'api/nodes')));
        } catch (PanelException) {
            return []; // ادمین غیر sudo به نودها دسترسی ندارد
        }
    }

    /** @param array<mixed> $u */
    protected function toUser(array $u): PanelUser
    {
        return new PanelUser(
            id: (string) $u['username'], username: (string) $u['username'], status: (string) ($u['status'] ?? 'active'), usedBytes: (int) ($u['used_traffic'] ?? 0), volumeBytes: (int) ($u['data_limit'] ?? 0), expiresAt: self::time($u['expire'] ?? null),
            subscriptionUrl: $this->absolute($u['subscription_url'] ?? null), links: array_values(array_filter((array) ($u['links'] ?? []), 'is_string')), onlineAt: self::time($u['online_at'] ?? null), meta: ['keep' => array_filter(['proxies' => $u['proxies'] ?? null])],
        );
    }
}
