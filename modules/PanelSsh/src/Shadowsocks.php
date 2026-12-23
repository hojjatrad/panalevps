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
        [$config, $server] = $this->config();
        $method = (string) ($server['method'] ?? '');
        if (! str_starts_with($method, '2022-blake3-aes')) {
            throw new PanelException('unsupported', 'حالت چندکاربره فقط با رمزنگاری 2022-blake3-aes کار می‌کند.', 'در config.json مقدار method را 2022-blake3-aes-128-gcm بگذارید.');
        }
        $key = (string) ($spec->keep['password'] ?? base64_encode(random_bytes(str_contains($method, '128') ? 16 : 32)));
        $config['_disabled_users'] = $this->without($config['_disabled_users'] ?? [], $name);
        $server['users'] = [...$this->without($server['users'] ?? [], $name), ['name' => $name, 'password' => $key]];
        $this->save($config, $server);

        return $this->getUser($name);
    }

    public function getUser(string $id): PanelUser
    {
        [$config, $server] = $this->config();
        foreach (['active' => $server['users'] ?? [], 'disabled' => $config['_disabled_users'] ?? []] as $status => $users) {
            foreach ($users as $user) {
                if ($user['name'] === $id) {
                    // طبق SIP022، در روش‌های 2022 رمز با درصد نوشته می‌شود، نه base64
                    $link = "ss://{$server['method']}:".rawurlencode("{$server['password']}:{$user['password']}")."@{$this->host()}:{$server['server_port']}#".rawurlencode($id);

                    return new PanelUser(id: $id, username: $id, status: $status, links: [$link], meta: ['keep' => ['password' => $user['password']]]);
                }
            }
        }
        throw PanelException::notFound();
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        [$config, $server] = $this->config();
        $from = $enabled ? $config['_disabled_users'] ?? [] : $server['users'] ?? [];
        $user = array_values(array_filter($from, fn (array $u): bool => $u['name'] === $id))[0] ?? null;
        if ($user === null) {
            return;
        }
        $config['_disabled_users'] = [...$this->without($config['_disabled_users'] ?? [], $id), ...($enabled ? [] : [$user])];
        $server['users'] = [...$this->without($server['users'] ?? [], $id), ...($enabled ? [$user] : [])];
        $this->save($config, $server);
    }

    public function deleteUser(string $id): void
    {
        [$config, $server] = $this->config();
        $config['_disabled_users'] = $this->without($config['_disabled_users'] ?? [], $id);
        $server['users'] = $this->without($server['users'] ?? [], $id);
        $this->save($config, $server);
    }

    public function revoke(string $id): PanelUser
    {
        return $this->createUser(new UserSpec($id));
    }

    /**
     * @param  array<int,array{name:string,password:string}>  $users
     * @return list<array{name:string,password:string}>
     */
    private function without(array $users, string $name): array
    {
        return array_values(array_filter($users, fn (array $u): bool => $u['name'] !== $name));
    }

    /**
     * کل تنظیمات و سروری که کاربران در آن هستند. shadowsocks-rust فهرست users را فقط داخل servers می‌خواند؛
     * پس فایل ساده تک‌سروری به همان شکل تبدیل می‌شود.
     *
     * @return array{0:array<string,mixed>, 1:array<string,mixed>}
     */
    private function config(): array
    {
        $config = (array) json_decode($this->exec('cat '.$this->path()), true);
        $servers = array_values(array_filter((array) ($config['servers'] ?? []), 'is_array'));
        if ($servers === []) {
            $keys = array_flip(['server', 'server_port', 'method', 'password', 'users', 'plugin', 'plugin_opts', 'plugin_args', 'plugin_mode', 'timeout']);
            $servers = [array_intersect_key($config, $keys)];
            $config = array_diff_key($config, $keys);
        }
        $at = array_search(true, array_map(fn (array $s): bool => str_starts_with((string) ($s['method'] ?? ''), '2022-blake3-aes'), $servers), true) ?: 0;
        $server = $servers[$at];
        $server['server_port'] ??= $server['port'] ?? 8388;
        unset($server['port'], $servers[$at]);

        return [['servers' => array_values($servers)] + $config, $server];
    }

    /**
     * نوشتن اتمی تا در صورت قطع ارتباط، فایل تنظیمات نیمه‌کاره نماند. اگر سرویس با تنظیمات تازه بالا نیاید، فایل قبلی برمی‌گردد.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>  $server
     */
    private function save(array $config, array $server): void
    {
        $path = $this->path();
        $unit = (string) $this->server->option('unit', 'shadowsocks-rust');
        // فهرست خالی یعنی «هیچ کاربری»؛ بدون کلید users سرور با رمز اصلی هم وصل می‌کند
        $config['servers'] = [$server + ['users' => []], ...$config['servers']];
        $this->exec("cat > {$path}.new && cp -p {$path} {$path}.bak && chown --reference={$path} {$path}.new && chmod --reference={$path} {$path}.new && mv {$path}.new {$path} && systemctl restart {$unit} && sleep 0.4 && systemctl is-active --quiet {$unit} || { mv -f {$path}.bak {$path}; systemctl restart {$unit}; echo 'service did not start'; exit 1; }", json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    private function path(): string
    {
        return (string) $this->server->option('config', '/etc/shadowsocks-rust/config.json');
    }
}
