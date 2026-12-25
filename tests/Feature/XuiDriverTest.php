<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** رفتارهایی که روی پنل واقعی 3x-ui 2.9.4 و X-UI علیرضا 1.16 دیده شده‌اند. */
final class XuiDriverTest extends TestCase
{
    /** @var list<string> */
    private array $emails = [];

    /** @var list<array{url:string,data:array<string,mixed>}> */
    private array $calls = [];

    public function test_last_client_of_an_inbound_can_be_deleted(): void
    {
        $this->emails = ['ali'];
        $driver = $this->driver();
        $driver->deleteUser('ali');

        $this->assertSame(['pv-empty-7'], $this->emails, 'کاربر خاموش جای آخرین کاربر می‌نشیند');
        $this->assertSame([], iterator_to_array($driver->listUsers(), false), 'کاربر خاموش نباید در فهرست وارد کردن کاربران دیده شود');
        $this->assertSame(0, $driver->structure()['inbounds'][0]['clients']);
        $this->expectException(PanelException::class);
        $driver->getUser('ali');
    }

    public function test_placeholder_is_created_disabled_and_only_once(): void
    {
        $this->emails = ['ali'];
        $this->driver()->deleteUser('ali');
        $this->emails[] = 'sara';
        $this->driver()->deleteUser('sara');

        $added = array_values(array_filter($this->calls, fn (array $c): bool => str_ends_with($c['url'], '/addClient')));
        $this->assertCount(1, $added);
        $client = json_decode((string) $added[0]['data']['settings'], true)['clients'][0];
        $this->assertFalse($client['enable']);
        $this->assertSame(['pv-empty-7'], $this->emails);
    }

    private function driver(): Driver
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $this->calls[] = ['url' => $url, 'data' => $request->data()];
            if (str_ends_with($url, '/login')) {
                return Http::response(['success' => true, 'msg' => '', 'obj' => null], 200, ['Set-Cookie' => '3x-ui=abc; Path=/']);
            }
            if (str_contains($url, '/delClient/')) {
                $email = rawurldecode(substr($url, strrpos($url, '/') + 1));
                $left = array_values(array_diff($this->emails, [$email]));
                if ($left === []) {
                    return Http::response(['success' => false, 'msg' => 'Something went wrong (no client remained in Inbound)', 'obj' => null]);
                }
                $this->emails = $left;

                return Http::response(['success' => true, 'msg' => '', 'obj' => null]);
            }
            if (str_ends_with($url, '/addClient')) {
                $this->emails[] = json_decode((string) $request->data()['settings'], true)['clients'][0]['email'];

                return Http::response(['success' => true, 'msg' => '', 'obj' => null]);
            }
            if (str_contains($url, 'inbounds/list') || str_ends_with($url, 'API/inbounds/') || str_ends_with($url, 'API/inbounds')) {
                $clients = array_map(fn (string $e): array => ['id' => $e, 'email' => $e, 'enable' => true, 'totalGB' => 0, 'expiryTime' => 0, 'subId' => $e], $this->emails);

                return Http::response(['success' => true, 'msg' => '', 'obj' => [['id' => 7, 'remark' => 'DE', 'protocol' => 'vless', 'port' => 443, 'enable' => true, 'settings' => json_encode(['clients' => $clients]), 'streamSettings' => json_encode(['network' => 'tcp', 'security' => 'none']), 'clientStats' => []]]]);
            }

            return Http::response('', 404);
        });
        $server = new Server(['name' => 'x', 'driver' => 'x-ui-alireza', 'base_url' => 'https://xui.test/secret', 'credentials' => ['username' => 'a', 'password' => 'b'], 'capabilities' => []]);
        $server->id = 1;

        return app(PanelRegistry::class)->for($server);
    }
}
