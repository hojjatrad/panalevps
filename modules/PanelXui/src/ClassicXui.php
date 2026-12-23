<?php

declare(strict_types=1);

namespace Modules\PanelXui;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\PanelException;
use App\Vpn\Support\LinkBuilder;
use Illuminate\Support\Str;

/** X-UI اصلی (vaxilla). این پنل مصرف را فقط روی Inbound می‌شمارد؛ پس برای هر مشتری یک Inbound از روی نمونه ساخته می‌شود. */
final class ClassicXui extends XuiDriver
{
    public static function key(): string
    {
        return 'x-ui';
    }

    public static function label(): string
    {
        return 'X-UI (اصلی)';
    }

    public static function color(): string
    {
        return '#64748b';
    }

    public static function optionFields(): array
    {
        return [
            Field::text('host', 'آدرس سرور داخل کانفیگ')->ltr(),
            Field::number('port_from', 'شروع بازه پورت کاربران')->default(20000)->rules('min:1024', 'max:65000'),
            Field::number('port_to', 'پایان بازه پورت کاربران')->default(40000)->rules('min:1024', 'max:65535'),
        ];
    }

    public static function probes(): array
    {
        return ['xui/API/inbounds/', 'login', '', 'xui/'];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        $body = strtolower($probes->body(''));

        return in_array($probes->status('xui/'), [307, 302, 401], true) && $probes->status('xui/API/inbounds/') === 404 ? 65 : (str_contains($body, 'x-ui') && ! str_contains($body, '3x-ui') ? 30 : 0);
    }

    protected function inboundsPath(): string
    {
        return 'xui/inbound';
    }

    protected function listPath(): string
    {
        return 'xui/inbound/list';
    }

    protected function settingsPath(): string
    {
        return '';
    }

    protected function statusPath(): string
    {
        return 'server/status';
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        $this->inbounds();
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => true, 'subscription' => false, 'links' => true, 'revoke' => true, 'device_limit' => false, 'on_hold' => false];
    }

    public function stats(): array
    {
        $status = (array) $this->quietApi('POST', $this->statusPath());

        return ['version' => isset($status['xray']['version']) ? 'Xray '.$status['xray']['version'] : null, 'users' => count($this->inbounds()), 'online' => null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $all = $this->inbounds();
        $template = $this->pickInbound($spec);
        $used = array_map(fn (array $i): int => (int) $i['port'], $all);
        $from = (int) $this->server->option('port_from', 20000);
        $to = max($from, (int) $this->server->option('port_to', 40000));
        for ($i = 0; in_array($port = random_int($from, $to), $used, true); $i++) {
            if ($i > 200) {
                throw new PanelException('capacity', 'پورت خالی در بازه تعیین‌شده پیدا نشد.', 'بازه پورت سرور را بزرگ‌تر کنید.');
            }
        }
        $client = [...($this->clients($template)[0] ?? []), ...$this->secrets($template, $spec->keep)];
        $settings = [...(array) json_decode((string) $template['settings'], true), 'clients' => [$client]];
        $this->api('POST', 'xui/inbound/add', [
            'up' => 0, 'down' => 0, 'total' => $spec->volumeBytes, 'remark' => $spec->username, 'enable' => $spec->enabled, 'expiryTime' => $spec->expiresAt !== null ? $spec->expiresAt->getTimestamp() * 1000 : 0, 'listen' => '', 'port' => $port,
            'protocol' => $template['protocol'], 'settings' => json_encode($settings), 'streamSettings' => $template['streamSettings'], 'sniffing' => $template['sniffing'] ?? '{}',
        ]);

        return $this->getUser($spec->username);
    }

    public function getUser(string $id): PanelUser
    {
        return $this->fromInbound($this->find($id));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $this->save([...$this->find($id), 'total' => $spec->volumeBytes, 'expiryTime' => $spec->expiresAt !== null ? $spec->expiresAt->getTimestamp() * 1000 : 0, 'enable' => $spec->enabled]);

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->save([...$this->find($id), 'enable' => $enabled]);
    }

    public function deleteUser(string $id): void
    {
        $this->api('POST', 'xui/inbound/del/'.$this->find($id)['id']);
    }

    public function resetUsage(string $id): void
    {
        $this->save([...$this->find($id), 'up' => 0, 'down' => 0]);
    }

    public function revoke(string $id): PanelUser
    {
        $inbound = $this->find($id);
        $settings = (array) json_decode((string) $inbound['settings'], true);
        $settings['clients'] = [[...($settings['clients'][0] ?? []), ...$this->secrets($inbound, [])]];
        $this->save([...$inbound, 'settings' => json_encode($settings)]);

        return $this->getUser($id);
    }

    public function listUsers(): iterable
    {
        foreach ($this->inbounds() as $inbound) {
            yield $this->fromInbound($inbound);
        }
    }

    protected function inbounds(): array
    {
        return array_values((array) $this->api('POST', $this->listPath()));
    }

    /** @return array<string,mixed> */
    private function find(string $remark): array
    {
        foreach ($this->inbounds() as $inbound) {
            if (($inbound['remark'] ?? '') === $remark) {
                return $inbound;
            }
        }
        throw PanelException::notFound();
    }

    /** @param array<string,mixed> $inbound */
    private function save(array $inbound): void
    {
        $this->api('POST', 'xui/inbound/update/'.$inbound['id'], array_intersect_key($inbound, array_flip(['up', 'down', 'total', 'remark', 'enable', 'expiryTime', 'listen', 'port', 'protocol', 'settings', 'streamSettings', 'sniffing'])));
    }

    /** @param array<string,mixed> $inbound */
    private function fromInbound(array $inbound): PanelUser
    {
        $client = $this->clients($inbound)[0] ?? [];
        $used = (int) ($inbound['up'] ?? 0) + (int) ($inbound['down'] ?? 0);

        return new PanelUser(
            id: (string) $inbound['remark'], username: (string) $inbound['remark'], status: $this->status((bool) $inbound['enable'], $used, (int) $inbound['total'], (int) $inbound['expiryTime']), usedBytes: $used, volumeBytes: (int) $inbound['total'], expiresAt: self::time($inbound['expiryTime']),
            links: array_values(array_filter([LinkBuilder::xray($inbound, $client, $this->host(), Str::ascii((string) $inbound['remark']))])), meta: ['keep' => array_intersect_key($client, array_flip(['id', 'password']))],
        );
    }
}
