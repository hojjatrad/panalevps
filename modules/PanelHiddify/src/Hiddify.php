<?php

declare(strict_types=1);

namespace Modules\PanelHiddify;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Support\Str;

/** Hiddify Manager. آدرس پنل همان لینک مدیریت است: https://domain/proxy_path/admin-uuid/ */
final class Hiddify extends Driver
{
    private const GB = 1024 ** 3;

    public static function key(): string
    {
        return 'hiddify';
    }

    public static function label(): string
    {
        return 'Hiddify (هیدیفای)';
    }

    public static function color(): string
    {
        return '#6366f1';
    }

    public static function authMethods(): array
    {
        return ['url', 'api_key'];
    }

    public static function optionFields(): array
    {
        return [Field::text('user_base', 'آدرس صفحه کاربران')->ltr()->placeholder('https://domain.com/user_path')->help('از لینک یکی از کاربران در پنل، بخش پیش از شناسه کاربر را بردارید. اگر خالی باشد از تنظیمات پنل خوانده می‌شود.')];
    }

    public static function probes(): array
    {
        return ['api/v2/panel/ping/', 'api/v2/admin/me/'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        $body = strtolower($probes->body('api/v2/admin/me/').$probes->body('api/v2/panel/ping/'));

        return in_array($probes->status('api/v2/admin/me/'), [200, 401, 403], true) && $probes->isJson('api/v2/admin/me/') ? 92 : (str_contains($body, 'hiddify') ? 80 : 0);
    }

    public function authenticate(): void
    {
        $this->api('GET', 'admin/me/');
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => true, 'subscription' => true, 'links' => false, 'revoke' => true, 'device_limit' => false, 'on_hold' => true];
    }

    public function stats(): array
    {
        $status = $this->api('GET', 'admin/server_status/');
        $history = $status['usage_history'] ?? [];

        return ['version' => null, 'users' => $history['total']['users'] ?? null, 'online' => $history['m5']['online'] ?? null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        return $this->toUser($this->api('POST', 'admin/user/', ['uuid' => (string) ($spec->keep['uuid'] ?? Str::uuid()), 'name' => $spec->username, 'comment' => $spec->note, 'mode' => 'no_reset', 'telegram_id' => $spec->telegramId, ...$this->limits($spec)]));
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser($this->api('GET', "admin/user/{$id}/"));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        return $this->toUser($this->api('PATCH', "admin/user/{$id}/", $this->limits($spec)));
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->api('PATCH', "admin/user/{$id}/", ['enable' => $enabled]);
    }

    public function deleteUser(string $id): void
    {
        $this->api('DELETE', "admin/user/{$id}/");
    }

    public function resetUsage(string $id): void
    {
        $this->api('PATCH', "admin/user/{$id}/", ['current_usage_GB' => 0]);
    }

    public function revoke(string $id): PanelUser
    {
        return $this->toUser($this->api('PATCH', "admin/user/{$id}/", ['uuid' => (string) Str::uuid()]));
    }

    public function listUsers(): iterable
    {
        foreach ($this->api('GET', 'admin/user/') as $user) {
            yield $this->toUser($user);
        }
    }

    /**
     * بدون start_date شمارش زمان از اولین اتصال شروع می‌شود.
     *
     * @return array<string,mixed>
     */
    private function limits(UserSpec $spec): array
    {
        $days = $spec->onHold || $spec->expiresAt === null ? ($spec->days ?: 10000) : max(0, (int) ceil(now()->diffInSeconds($spec->expiresAt, false) / 86400));

        return ['usage_limit_GB' => $spec->volumeBytes > 0 ? round($spec->volumeBytes / self::GB, 3) : 1_000_000, 'package_days' => $days, 'start_date' => $spec->onHold ? null : now()->format('Y-m-d'), 'enable' => $spec->enabled];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function api(string $method, string $path, array $data = []): array
    {
        if ($this->credential('api_key') === '') {
            throw PanelException::auth('شناسه ادمین در لینک نیست؛ لینک کامل مدیریت را وارد کنید');
        }

        return (array) $this->ensureOk($this->send($this->http()->withHeaders(['Hiddify-API-Key' => $this->credential('api_key')]), $method, 'api/v2/'.$path, $data))->json();
    }

    private function userBase(): string
    {
        $configured = rtrim((string) $this->server->option('user_base', ''), '/');
        if ($configured !== '') {
            return $configured;
        }

        return (string) $this->session(function (): string {
            try {
                $configs = $this->api('GET', 'admin/all-configs/');
                $values = $configs['hconfigs'] ?? $configs['chconfigs'][0] ?? [];
                $path = is_array($values) ? ($values['proxy_path_client'] ?? null) : null;
            } catch (PanelException) {
                $path = null;
            }

            return $path ? preg_replace('#^(https?://[^/]+).*$#', '$1', $this->base()).'/'.$path : $this->base();
        }, 86400);
    }

    /** @param array<mixed> $u */
    private function toUser(array $u): PanelUser
    {
        $used = (int) round((float) ($u['current_usage_GB'] ?? 0) * self::GB);
        $limit = (float) ($u['usage_limit_GB'] ?? 0);
        $total = $limit >= 1_000_000 ? 0 : (int) round($limit * self::GB);
        $days = (int) ($u['package_days'] ?? 0);
        $start = self::time($u['start_date'] ?? null);
        $expires = $start !== null && $days < 10000 ? $start->addDays($days) : null;
        $status = match (true) {
            $total > 0 && $used >= $total => 'limited', $expires !== null && $expires->isPast() => 'expired', ! ($u['enable'] ?? true) => 'disabled', $start === null && $days < 10000 => 'on_hold', default => 'active',
        };

        return new PanelUser(id: (string) $u['uuid'], username: (string) $u['name'], status: $status, usedBytes: $used, volumeBytes: $total, expiresAt: $expires, subscriptionUrl: $this->userBase().'/'.$u['uuid'].'/', onlineAt: self::time($u['last_online'] ?? null), meta: ['keep' => ['uuid' => $u['uuid']]]);
    }
}
