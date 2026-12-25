<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;

/** پنل VPN در حافظه؛ رفتار ریست، شمارنده و خطا قابل تنظیم است. */
final class FakePanel extends Driver
{
    /** @var array<int, array<string, array{spec:UserSpec,used:int,uuid:string}>> کاربران هر سرور */
    public static array $users = [];

    /** @var array<int, PanelException|null> خطای بعدی ساخت کاربر در هر سرور */
    public static array $failCreate = [];

    /** @var array<int, bool> کاربر ساخته می‌شود ولی پاسخ به ربات نمی‌رسد (قطع شبکه) */
    public static array $loseResponse = [];

    public static int $creates = 0;

    public static function reset(): void
    {
        self::$users = self::$failCreate = self::$loseResponse = self::$inbounds = [];
        self::$creates = 0;
    }

    public static function key(): string
    {
        return 'fake';
    }

    public static function label(): string
    {
        return 'پنل آزمایشی';
    }

    public function authenticate(): void {}

    /** @var list<array<string,mixed>> اینباندهایی که پنل گزارش می‌کند */
    public static array $inbounds = [];

    public function structure(): array
    {
        return ['inbounds' => self::$inbounds, 'label' => 'Inbound'];
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => ! $this->server->option('no_reset'), 'subscription' => true, 'links' => true, 'revoke' => true, 'device_limit' => true, 'on_hold' => true];
    }

    public function enforcesLimits(): bool
    {
        return ! $this->server->option('no_enforce');
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        if (isset(self::$failCreate[$this->server->id])) {
            throw self::$failCreate[$this->server->id];
        }
        if (isset(self::$users[$this->server->id][$spec->username])) {
            throw new PanelException('conflict', 'کاربر تکراری است.');
        }
        self::$creates++;
        self::$users[$this->server->id][$spec->username] = ['spec' => $spec, 'used' => 0, 'uuid' => bin2hex(random_bytes(8))];
        if (self::$loseResponse[$this->server->id] ?? false) {
            unset(self::$loseResponse[$this->server->id]);
            throw new PanelException('timeout', 'پاسخ پنل نرسید.');
        }

        return $this->getUser($spec->username);
    }

    public function getUser(string $id): PanelUser
    {
        $row = self::$users[$this->server->id][$id] ?? throw PanelException::notFound();
        $spec = $row['spec'];
        $status = match (true) {
            $spec->volumeBytes > 0 && $row['used'] >= $spec->volumeBytes => 'limited', $spec->expiresAt?->isPast() ?? false => 'expired', ! $spec->enabled => 'disabled', $spec->onHold => 'on_hold', default => 'active',
        };

        return new PanelUser($id, $id, $status, $row['used'], $spec->volumeBytes, $spec->expiresAt, "https://panel{$this->server->id}.test/sub/{$row['uuid']}", ["vless://{$row['uuid']}@panel{$this->server->id}.test:443#{$id}"], null, array_filter(['keep' => ['uuid' => $row['uuid']], 'counter' => (bool) $this->server->option('counter')]));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $this->getUser($id);
        self::$users[$this->server->id][$id]['spec'] = $spec;

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void {}

    public function deleteUser(string $id): void
    {
        $this->getUser($id);
        unset(self::$users[$this->server->id][$id]);
    }

    public function resetUsage(string $id): void
    {
        self::$users[$this->server->id][$id]['used'] = 0;
    }

    public function revoke(string $id): PanelUser
    {
        self::$users[$this->server->id][$id]['uuid'] = bin2hex(random_bytes(8));

        return $this->getUser($id);
    }

    public function listUsers(): iterable
    {
        foreach (array_keys(self::$users[$this->server->id] ?? []) as $id) {
            yield $this->getUser((string) $id);
        }
    }

    public static function use(int $serverId, string $id, int $bytes): void
    {
        self::$users[$serverId][$id]['used'] = $bytes;
    }
}
