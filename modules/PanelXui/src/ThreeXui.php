<?php

declare(strict_types=1);

namespace Modules\PanelXui;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\PanelException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** 3x-ui سنایی. نسخه ۳ کاربران را مستقل از Inbound نگه می‌دارد (clients) و نسخه‌های قبلی داخل Inbound؛ هر دو پشتیبانی می‌شوند. */
final class ThreeXui extends XuiDriver
{
    private const CLIENTS = 'panel/api/clients';

    public static function key(): string
    {
        return '3x-ui';
    }

    public static function label(): string
    {
        return '3x-ui (سنایی)';
    }

    public static function color(): string
    {
        return '#0ea5e9';
    }

    public static function authMethods(): array
    {
        return ['api_key', 'password'];
    }

    public static function probes(): array
    {
        return ['csrf-token', 'panel/api/inbounds/list', 'login', ''];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        $score = 0;
        if ($probes->isJson('csrf-token') && is_string($probes->json('csrf-token')['obj'] ?? null)) {
            $score += 75; // فقط نسخه‌های جدید 3x-ui این مسیر را دارند
        }
        $body = strtolower($probes->body('').$probes->body('login'));
        if (str_contains($body, '3x-ui') || str_contains($body, 'mhsanaei')) {
            $score += 60;
        }
        if (str_contains($body, 'gettwofactorenable')) {
            $score += 75; // این فراخوان صفحه ورود نسخه ۲ در X-UI اصلی و نسخه علیرضا وجود ندارد
        } elseif (str_contains($body, 'ant-design-vue') && str_contains($body, 'loginform')) {
            $score += 40; // شکل صفحه ورود با خانواده X-UI مشترک است؛ به‌تنهایی کافی نیست
        }

        return $score;
    }

    protected function inboundsPath(): string
    {
        return 'panel/api/inbounds';
    }

    protected function listPath(): string
    {
        return 'panel/api/inbounds/list';
    }

    protected function settingsPath(): string
    {
        return $this->modern() ? 'panel/api/setting/defaultSettings' : 'panel/setting/defaultSettings';
    }

    protected function statusPath(): string
    {
        return 'panel/api/server/status';
    }

    public function authenticate(): void
    {
        Cache::forget($this->modernKey());
        Cache::forget('xui-sub:'.sha1($this->base()));
        parent::authenticate();
    }

    public function stats(): array
    {
        $status = (array) ($this->quietApi('GET', $this->statusPath()) ?? $this->quietApi('POST', 'server/status'));

        return ['version' => $status['panelVersion'] ?? $this->pageVersion() ?? (isset($status['xray']['version']) ? 'Xray '.$status['xray']['version'] : null), 'users' => $this->countUsers(), 'online' => count((array) $this->quietApi('POST', ($this->modern() ? self::CLIENTS : $this->inboundsPath()).'/onlines'))];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        if (! $this->modern()) {
            return parent::createUser($spec);
        }
        $ids = array_map('intval', $spec->inbounds) ?: [(int) $this->pickInbound($spec)['id']];
        $client = array_filter(array_intersect_key($spec->keep, array_flip(['id', 'password', 'auth', 'subId']))) + ['subId' => Str::lower(Str::random(16))];
        $flow = $spec->flow ?: (string) $this->server->option('flow', '');
        $this->api('POST', self::CLIENTS.'/add', ['client' => [...$client, 'email' => $spec->username, ...($flow !== '' ? ['flow' => $flow] : []), ...$this->limits($spec), 'tgId' => $spec->telegramId ?? 0, 'comment' => $spec->note], 'inboundIds' => $ids]);

        return $this->getUser($spec->username);
    }

    public function getUser(string $id): PanelUser
    {
        if (! $this->modern()) {
            return parent::getUser($id);
        }
        $payload = (array) $this->api('GET', self::CLIENTS.'/get/'.rawurlencode($id));
        $client = isset($payload['client']) && is_array($payload['client']) ? [...$payload, ...$payload['client']] : $payload;
        $traffic = (array) $this->quietApi('GET', self::CLIENTS.'/traffic/'.rawurlencode($id));
        $links = array_values(array_filter((array) $this->quietApi('GET', self::CLIENTS.'/links/'.rawurlencode($id)), 'is_string'));
        $used = (int) ($traffic['up'] ?? 0) + (int) ($traffic['down'] ?? 0);
        $total = (int) ($client['totalGB'] ?? 0);
        $expiry = (int) ($traffic['expiryTime'] ?? $client['expiryTime'] ?? 0);

        return new PanelUser(
            id: $id, username: $id, status: $this->status((bool) ($client['enable'] ?? true), $used, $total, $expiry), usedBytes: $used, volumeBytes: $total, expiresAt: self::time($expiry), subscriptionUrl: $this->subUrl((string) ($client['subId'] ?? '')), links: $links,
            onlineAt: self::time($traffic['lastOnline'] ?? null), meta: ['keep' => array_filter(['id' => $client['uuid'] ?? (is_string($client['id'] ?? null) ? $client['id'] : null), 'password' => $client['password'] ?? null, 'auth' => $client['auth'] ?? null, 'subId' => $client['subId'] ?? null]), 'inbounds' => array_map('intval', (array) ($payload['inboundIds'] ?? []))],
        );
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        if (! $this->modern()) {
            return parent::updateUser($id, $spec);
        }
        // پنل فیلدهای ارسال‌نشده را دست‌نخورده نگه می‌دارد
        $this->api('POST', self::CLIENTS.'/update/'.rawurlencode($id), ['email' => $id, ...$this->limits($spec)]);

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->modern() ? $this->api('POST', self::CLIENTS.'/update/'.rawurlencode($id), ['email' => $id, 'enable' => $enabled]) : parent::setEnabled($id, $enabled);
    }

    public function deleteUser(string $id): void
    {
        $this->modern() ? $this->api('POST', self::CLIENTS.'/del/'.rawurlencode($id)) : parent::deleteUser($id);
    }

    public function resetUsage(string $id): void
    {
        $this->modern() ? $this->api('POST', self::CLIENTS.'/resetTraffic/'.rawurlencode($id)) : parent::resetUsage($id);
    }

    public function revoke(string $id): PanelUser
    {
        if (! $this->modern()) {
            return parent::revoke($id);
        }
        // پنل فیلدی را که نفرستیم نگه می‌دارد؛ رمز Trojan، Shadowsocks و Hysteria هم باید عوض شود وگرنه کانفیگ قبلی کار می‌کند
        $attached = $this->getUser($id)->meta['inbounds'] ?? [];
        $method = '';
        foreach ($this->inbounds() as $inbound) {
            if ($inbound['protocol'] === 'shadowsocks' && in_array((int) $inbound['id'], $attached, true)) {
                $settings = is_array($inbound['settings'] ?? null) ? $inbound['settings'] : (array) json_decode((string) ($inbound['settings'] ?? ''), true);
                $method = (string) ($settings['method'] ?? '');
            }
        }
        $this->api('POST', self::CLIENTS.'/update/'.rawurlencode($id), [
            'email' => $id, 'id' => (string) Str::uuid(), 'password' => $method !== '' ? $this->shadowsocksKey($method) : Str::random(24), 'auth' => Str::random(24), 'subId' => Str::lower(Str::random(16)),
        ]);

        return $this->getUser($id);
    }

    /** @return array<string,mixed> */
    private function limits(UserSpec $spec): array
    {
        return ['totalGB' => $spec->volumeBytes, 'expiryTime' => $this->expiry($spec), 'enable' => $spec->enabled, 'limitIp' => $spec->deviceLimit];
    }

    private function modern(): bool
    {
        return (bool) Cache::remember($this->modernKey(), 86400, function (): int {
            $response = $this->send($this->authorized(), 'GET', self::CLIENTS.'/list/paged', ['page' => 1, 'pageSize' => 1]);
            if (in_array($response->status(), [401, 403], true)) {
                throw PanelException::response($response->status(), '');
            }

            return $response->successful() && $response->json('success') === true ? 1 : 0;
        });
    }

    private function modernKey(): string
    {
        return '3xui-modern:'.sha1($this->base());
    }
}
