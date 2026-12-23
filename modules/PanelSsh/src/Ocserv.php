<?php

declare(strict_types=1);

namespace Modules\PanelSsh;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\Ssh\SshDriver;
use Illuminate\Support\Str;

final class Ocserv extends SshDriver
{
    private const FILE = '/etc/ocserv/ocpasswd';

    public static function key(): string
    {
        return 'ocserv';
    }

    public static function label(): string
    {
        return 'OpenConnect / Cisco (ocserv)';
    }

    public static function color(): string
    {
        return '#0284c7';
    }

    public static function optionFields(): array
    {
        return [Field::text('host', 'آدرس اتصال کاربران')->ltr()->placeholder('vpn.example.com:443')];
    }

    public function installed(): bool
    {
        return $this->test('command -v ocpasswd && test -d /etc/ocserv');
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $name = $this->safe($spec->username);
        $password = (string) ($spec->keep['password'] ?? Str::password(12, symbols: false));
        $this->exec('ocpasswd -c '.self::FILE.' '.escapeshellarg($name), $password."\n".$password."\n");

        return $this->user($name, 'active', $password);
    }

    public function getUser(string $id): PanelUser
    {
        $line = $this->exec('grep -m1 '.escapeshellarg('^'.$this->safe($id).':').' '.self::FILE.' || true');
        if ($line === '') {
            throw PanelException::notFound();
        }

        return $this->user($id, str_contains(explode(':', $line)[2] ?? '', '!') ? 'disabled' : 'active', null);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $name = escapeshellarg($this->safe($id));
        $this->exec('ocpasswd -c '.self::FILE.($enabled ? ' -u ' : ' -l ').$name.($enabled ? '' : " && (occtl disconnect user {$name} || true)"));
    }

    public function deleteUser(string $id): void
    {
        $name = escapeshellarg($this->safe($id));
        $this->exec('ocpasswd -c '.self::FILE." -d {$name} && (occtl disconnect user {$name} || true)");
    }

    public function revoke(string $id): PanelUser
    {
        return $this->createUser(new UserSpec($id));
    }

    private function user(string $name, string $status, ?string $password): PanelUser
    {
        return new PanelUser(id: $name, username: $name, status: $status, links: $password !== null ? ["سرور: {$this->host()}\nنام کاربری: {$name}\nرمز: {$password}"] : [], meta: array_filter(['keep' => array_filter(['password' => $password])]));
    }
}
