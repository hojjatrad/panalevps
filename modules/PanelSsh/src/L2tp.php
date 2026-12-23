<?php

declare(strict_types=1);

namespace Modules\PanelSsh;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\Ssh\SshDriver;
use Illuminate\Support\Str;

/** L2TP/IPsec با xl2tpd؛ کاربران در chap-secrets هستند و سرویس نیازی به ری‌استارت ندارد. */
final class L2tp extends SshDriver
{
    private const FILE = '/etc/ppp/chap-secrets';

    public static function key(): string
    {
        return 'l2tp';
    }

    public static function label(): string
    {
        return 'L2TP / IPsec';
    }

    public static function color(): string
    {
        return '#7c3aed';
    }

    public static function optionFields(): array
    {
        return [
            Field::text('host', 'آدرس اتصال کاربران')->ltr(),
            Field::text('psk', 'کلید مشترک IPsec (PSK)')->ltr()->help('همراه کانفیگ به کاربر نشان داده می‌شود.'),
        ];
    }

    public function installed(): bool
    {
        return $this->test('command -v xl2tpd && test -f '.self::FILE);
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $name = $this->safe($spec->username);
        $password = (string) ($spec->keep['password'] ?? Str::password(12, symbols: false));
        $this->remove($name);
        $this->exec('cat >> '.self::FILE, "\"{$name}\" l2tpd \"{$password}\" *\n");

        return $this->user($name, 'active', $password);
    }

    public function getUser(string $id): PanelUser
    {
        $name = $this->safe($id);
        $line = $this->exec('grep -m1 -E '.escapeshellarg('^#?"'.$name.'" ').' '.self::FILE.' || true');
        if ($line === '') {
            throw PanelException::notFound();
        }
        preg_match('/l2tpd "([^"]*)"/', $line, $m);

        return $this->user($name, str_starts_with($line, '#') ? 'disabled' : 'active', $m[1] ?? null);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $name = $this->safe($id);
        $this->exec('sed -i -E '.escapeshellarg($enabled ? 's/^#("'.$name.'" )/\1/' : 's/^("'.$name.'" )/#\1/').' '.self::FILE);
        if (! $enabled) {
            $this->kick($name);
        }
    }

    public function deleteUser(string $id): void
    {
        $this->remove($this->safe($id));
        $this->kick($id);
    }

    public function revoke(string $id): PanelUser
    {
        return $this->createUser(new UserSpec($id));
    }

    private function remove(string $name): void
    {
        $this->exec('sed -i -E '.escapeshellarg('/^#?"'.$name.'" /d').' '.self::FILE);
    }

    private function kick(string $name): void
    {
        $this->ssh()->run('pkill -f '.escapeshellarg('pppd.*name '.$name));
    }

    private function user(string $name, string $status, ?string $password): PanelUser
    {
        $psk = (string) $this->server->option('psk', '');

        return new PanelUser(id: $name, username: $name, status: $status, links: $password !== null ? ["سرور: {$this->host()}\nنام کاربری: {$name}\nرمز: {$password}".($psk !== '' ? "\nکلید مشترک (PSK): {$psk}" : '')] : [], meta: array_filter(['keep' => array_filter(['password' => $password])]));
    }
}
