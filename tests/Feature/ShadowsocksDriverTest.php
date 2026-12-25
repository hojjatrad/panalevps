<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use App\Vpn\Ssh\SshClient;
use Tests\TestCase;

/** فایل تنظیمات shadowsocks-rust؛ دستورها واقعاً روی همین سیستم اجرا می‌شوند و فقط systemctl ساختگی است. */
final class ShadowsocksDriverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ss-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/systemctl', "#!/bin/sh\necho \"\$@\" >> {$this->dir}/log\n[ \"\$1\" = is-active ] && [ -f {$this->dir}/broken ] && exit 3\nexit 0\n");
        chmod($this->dir.'/systemctl', 0755);
        $dir = $this->dir;
        $this->app->bind(SshClient::class, fn (): SshClient => new class($dir) extends SshClient
        {
            public function __construct(private readonly string $dir)
            {
                parent::__construct([]);
            }

            public function run(string $command, ?string $stdin = null): array
            {
                $process = proc_open(['sh', '-c', $command], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['PATH' => $this->dir.':/usr/bin:/bin']);
                fwrite($pipes[0], (string) $stdin);
                fclose($pipes[0]);
                $output = (string) stream_get_contents($pipes[1]);

                return ['output' => trim($output), 'code' => proc_close($process)];
            }
        });
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @param array<string,mixed> $config */
    private function driver(array $config): Driver
    {
        file_put_contents($this->dir.'/config.json', json_encode($config));

        return app(PanelRegistry::class)->for(new Server(['driver' => 'shadowsocks', 'credentials' => ['ssh_host' => '10.0.0.1'], 'options' => ['config' => $this->dir.'/config.json', 'host' => 'vpn.test']]));
    }

    /** @return array<string,mixed> */
    private function config(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/config.json'), true);
    }

    public function test_users_are_written_where_shadowsocks_rust_reads_them(): void
    {
        $driver = $this->driver(['server' => '0.0.0.0', 'server_port' => 8388, 'method' => '2022-blake3-aes-128-gcm', 'password' => 'c2VydmVya2V5MTIzNDU2Nw==', 'mode' => 'tcp_and_udp']);
        $user = $driver->createUser(new UserSpec('ali'));
        $config = $this->config();
        // برنامه users را فقط داخل servers می‌خواند؛ در ریشه فایل نادیده گرفته می‌شود و مشتری وصل نمی‌شود
        $this->assertArrayNotHasKey('users', $config);
        $this->assertSame(['ali'], array_column($config['servers'][0]['users'], 'name'));
        $this->assertSame([8388, 'tcp_and_udp'], [$config['servers'][0]['server_port'], $config['mode']]);
        $key = $config['servers'][0]['users'][0]['password'];
        $this->assertSame(16, strlen((string) base64_decode($key, true)));
        $this->assertSame('ss://2022-blake3-aes-128-gcm:'.rawurlencode('c2VydmVya2V5MTIzNDU2Nw==:'.$key).'@vpn.test:8388#ali', $user->links[0]);

        $driver->setEnabled('ali', false);
        $this->assertSame([], $this->config()['servers'][0]['users'], 'فهرست خالی باید بماند تا رمز اصلی سرور برای همه باز نشود');
        $this->assertSame('disabled', $driver->getUser('ali')->status);
        $driver->setEnabled('ali', true);
        $this->assertSame([$key, 'active'], [$this->config()['servers'][0]['users'][0]['password'], $driver->getUser('ali')->status]);
        $this->assertNotSame($user->links, $driver->revoke('ali')->links);
        $driver->deleteUser('ali');
        $this->expectException(PanelException::class);
        $driver->getUser('ali');
    }

    public function test_bad_restart_brings_the_previous_file_back(): void
    {
        $before = ['servers' => [['server' => '::', 'server_port' => 9000, 'method' => 'aes-128-gcm', 'password' => 'x'], ['address' => '0.0.0.0', 'server' => '0.0.0.0', 'port' => 8388, 'method' => '2022-blake3-aes-256-gcm', 'password' => base64_encode(str_repeat('k', 32)), 'users' => [['name' => 'old', 'password' => 'AAAA']]]]];
        $driver = $this->driver($before);
        $driver->createUser(new UserSpec('ali'));
        $servers = $this->config()['servers'];
        $this->assertSame(['old', 'ali'], array_column($servers[0]['users'], 'name'), 'سرور 2022 از بین چند سرور پیدا می‌شود');
        $this->assertSame(9000, $servers[1]['server_port'], 'سرورهای دیگر دست نمی‌خورند');
        $good = $this->config();
        touch($this->dir.'/broken');
        try {
            $driver->createUser(new UserSpec('sara'));
            $this->fail('وقتی سرویس بالا نمی‌آید باید خطا بدهد');
        } catch (PanelException $e) {
            $this->assertStringContainsString('did not start', $e->getMessage());
        }
        $this->assertSame($good, $this->config());
    }
}
