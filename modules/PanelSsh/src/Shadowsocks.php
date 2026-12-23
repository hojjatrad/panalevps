<?php

declare(strict_types=1);

namespace Modules\PanelSsh;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\Ssh\SshDriver;

/** shadowsocks-rust با حالت چندکاربره Shadowsocks 2022 (فیلد users در config.json). */
final class Shadowsocks extends SshDriver
{
    public static function key(): string
    {
        return 'shadowsocks';
    }

    public static function label(): string
    {
        return 'Shadowsocks (shadowsocks-rust)';
    }

    public static function color(): string
    {
        return '#0d9488';
    }

    public static function optionFields(): array
    {
        return [
            Field::text('host', 'آدرس اتصال کاربران')->ltr(),
            Field::text('config', 'مسیر config.json')->ltr()->default('/etc/shadowsocks-rust/config.json')->rules('regex:#^/[A-Za-z0-9/._\-]*$#'),
            Field::text('unit', 'نام سرویس systemd')->ltr()->default('shadowsocks-rust')->rules('regex:/^[A-Za-z0-9@._\-]*$/'),
        ];
    }

    public function installed(): bool
    {
        return $this->test('test -f '.$this->path());
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $name = $this->safe($spec->username);
        $config = $this->config();
        if (! str_starts_with((string) ($config['method'] ?? ''), '2022-blake3-aes')) {
            throw new PanelException('unsupported', 'حالت چندکاربره فقط با رمزنگاری 2022-blake3-aes کار می‌کند.', 'در config.json مقدار method را 2022-blake3-aes-128-gcm بگذارید.');
        }
        $key = (string) ($spec->keep['password'] ?? base64_encode(random_bytes(str_contains((string) $config['method'], '128') ? 16 : 32)));
        $config['users'] = [...array_values(array_filter($config['users'] ?? [], fn (array $u): bool => $u['name'] !== $name)), ['name' => $name, 'password' => $key]];
        $this->save($config);

        return $this->getUser($name);
    }

    public function getUser(string $id): PanelUser
    {
        $config = $this->config();
        foreach (['users' => 'active', '_disabled_users' => 'disabled'] as $list => $status) {
            foreach ($config[$list] ?? [] as $user) {
                if ($user['name'] === $id) {
                    $info = rtrim(strtr(base64_encode("{$config['method']}:{$config['password']}:{$user['password']}"), '+/', '-_'), '=');

                    return new PanelUser(id: $id, username: $id, status: $status, links: ["ss://{$info}@{$this->host()}:{$config['server_port']}#".rawurlencode($id)], meta: ['keep' => ['password' => $user['password']]]);
                }
            }
        }
        throw PanelException::notFound();
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $config = $this->config();
        [$from, $to] = $enabled ? ['_disabled_users', 'users'] : ['users', '_disabled_users'];
        foreach ($config[$from] ?? [] as $i => $user) {
            if ($user['name'] === $id) {
                $config[$to][] = $user;
                unset($config[$from][$i]);
                $config[$from] = array_values($config[$from]);
                $this->save($config);

                return;
            }
        }
    }

    public function deleteUser(string $id): void
    {
        $config = $this->config();
        foreach (['users', '_disabled_users'] as $list) {
            $config[$list] = array_values(array_filter($config[$list] ?? [], fn (array $u): bool => $u['name'] !== $id));
        }
        $this->save($config);
    }

    public function revoke(string $id): PanelUser
    {
        return $this->createUser(new UserSpec($id));
    }

    /** @return array<string,mixed> */
    private function config(): array
    {
        return (array) json_decode($this->exec('cat '.$this->path()), true);
    }

    /**
     * نوشتن اتمی تا در صورت قطع ارتباط، فایل تنظیمات نیمه‌کاره نماند.
     *
     * @param  array<string,mixed>  $config
     */
    private function save(array $config): void
    {
        $path = $this->path();
        $this->exec("cat > {$path}.new && mv {$path}.new {$path} && systemctl restart ".((string) $this->server->option('unit', 'shadowsocks-rust')), json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    private function path(): string
    {
        return (string) $this->server->option('config', '/etc/shadowsocks-rust/config.json');
    }
}
