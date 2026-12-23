<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Inbound;
use App\Models\Order;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Vpn\InboundService;
use App\Services\Vpn\SelfCare;
use App\Services\Vpn\ServerPicker;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePanel;
use Tests\TestCase;

/** اینباند به‌عنوان یک موجودیت: از پنل خوانده می‌شود و کلید فروش جدا دارد. */
final class InboundTest extends TestCase
{
    private Bot $shop;

    private Server $server;

    private Product $product;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->bot();
        $this->server = $this->server();
        $this->product = $this->product([], $this->server);
        $this->buyer = $this->user($this->shop, ['balance' => 10_000_000]);
        FakePanel::$inbounds = [['id' => 1, 'name' => 'Reality', 'protocol' => 'vless', 'port' => 443, 'enabled' => true], ['id' => 2, 'name' => 'WS', 'protocol' => 'vmess', 'port' => 8080, 'enabled' => true], ['id' => 3, 'name' => 'Trojan', 'protocol' => 'trojan', 'port' => 8443, 'enabled' => false]];
        app(InboundService::class)->refresh($this->server);
    }

    private function row(string $remote): Inbound
    {
        return Inbound::query()->withTrashed()->where('remote_id', $remote)->sole();
    }

    private function buy(): Order
    {
        $orders = app(OrderService::class);

        return $orders->pay($orders->buy($this->buyer, $this->product))->refresh();
    }

    public function test_list_follows_the_panel_but_keeps_our_names(): void
    {
        $this->assertSame(['Reality', 'WS', 'Trojan'], Inbound::query()->orderBy('sort')->pluck('name')->all());
        $this->assertSame([true, true, false], Inbound::query()->orderBy('sort')->get()->map->sells()->all());
        $this->row('1')->update(['name' => 'آلمان ویژه']);
        $this->row('2')->delete();

        FakePanel::$inbounds = [['id' => 1, 'name' => 'Reality', 'protocol' => 'vless', 'port' => 2053, 'enabled' => true], ['id' => 2, 'name' => 'WS', 'protocol' => 'vmess', 'port' => 8080, 'enabled' => true], ['id' => 9, 'name' => 'تازه', 'protocol' => 'vless', 'port' => 9000, 'enabled' => true]];
        app(InboundService::class)->refresh($this->server);
        $this->assertSame(['آلمان ویژه', 2053], [$this->row('1')->name, $this->row('1')->port]);
        $this->assertTrue($this->row('2')->trashed(), 'چیزی که مدیر حذف کرده با همگام‌سازی برنمی‌گردد');
        $this->assertNotNull($this->row('3')->missing_at);
        $this->assertTrue($this->row('9')->sells());

        // پاسخ خالی پنل یعنی خواندن ناموفق بوده
        FakePanel::$inbounds = [];
        app(InboundService::class)->refresh($this->server);
        $this->assertNull($this->row('9')->missing_at);
    }

    public function test_switched_off_inbounds_stop_selling_at_once(): void
    {
        $spec = fn (Order $o): array => FakePanel::$users[$this->server->id][Service::query()->where('order_id', $o->id)->sole()->panel_username]['spec']->inbounds;
        // اینباند ۳ روی خود پنل خاموش است، پس حتی بدون انتخاب مدیر هم استفاده نمی‌شود
        $this->assertSame([1, 2], $spec($this->buy()));

        $this->row('1')->update(['is_active' => false]);
        $this->assertSame([2], $spec($this->buy()));

        // انتخاب محصول هم به کلید فروش احترام می‌گذارد
        $this->product->servers()->updateExistingPivot($this->server->id, ['inbounds' => json_encode([1])]);
        $this->assertCount(0, app(ServerPicker::class)->candidates($this->product, $this->shop));
        $order = $this->buy();
        $this->assertSame(OrderStatus::Refunded, $order->status, 'وقتی همه اینباندها خاموش‌اند پول برمی‌گردد');

        $this->row('1')->update(['is_active' => true, 'active_from' => now()->addDay()]);
        $this->assertCount(0, app(ServerPicker::class)->candidates($this->product, $this->shop), 'زمان‌بندی هم رعایت می‌شود');
        $this->travel(2)->days();
        $this->assertSame([1], $spec($this->buy()));
    }

    public function test_customer_moves_to_another_protocol_and_keeps_volume_and_link(): void
    {
        $care = app(SelfCare::class);
        $service = Service::query()->where('order_id', $this->buy()->id)->sole();
        $this->assertFalse($care->abilities($service)['protocol'], 'تا مدیر روشن نکند، کاربر این دکمه را نمی‌بیند');
        $this->settings(['services.user_protocol' => true]);
        $this->assertSame(['1', '2'], $care->protocols($service)->pluck('remote_id')->all(), 'اینباند خاموش پیشنهاد نمی‌شود');
        FakePanel::use($this->server->id, (string) $service->panel_id, 5 * 1024 ** 3);
        [$link, $before] = [$service->subscriptionUrl(), (string) $service->panel_id];

        $service = $care->switchProtocol($service, $this->row('2')->id);
        $this->assertSame([[2], 5 * 1024 ** 3, $link], [$service->fresh()->inbounds, $service->fresh()->used_bytes, $service->fresh()->subscriptionUrl()]);
        $this->assertArrayNotHasKey($before, FakePanel::$users[$this->server->id], 'کاربر قبلی از پنل حذف می‌شود');
        $spec = FakePanel::$users[$this->server->id][$service->panel_id]['spec'];
        $this->assertSame([[2], $service->volume_bytes - 5 * 1024 ** 3], [$spec->inbounds, $spec->volumeBytes]);
        $this->assertSame(['1'], $care->protocols($service->fresh())->pluck('remote_id')->all(), 'پروتکل فعلی در فهرست نیست');
        try {
            $care->switchProtocol($service->fresh(), $this->row('1')->id);
            $this->fail('دو تغییر پشت سر هم باید رد شود');
        } catch (ShopException) {
            $this->travel(61)->seconds();
        }

        // اگر پنل کاربر تازه را نسازد، سرویس قبلی سالم می‌ماند
        FakePanel::$failCreate[$this->server->id] = new PanelException('rejected', 'خطا');
        try {
            $care->switchProtocol($service->fresh(), $this->row('1')->id);
            $this->fail('خطای پنل باید به کاربر برسد');
        } catch (PanelException) {
            $this->assertSame([2], $service->fresh()->inbounds);
            $this->assertArrayHasKey((string) $service->fresh()->panel_id, FakePanel::$users[$this->server->id]);
        }

        // محصولی که فقط یک اینباند دارد انتخابی برای کاربر نمی‌گذارد
        $this->product->servers()->updateExistingPivot($this->server->id, ['inbounds' => json_encode([2])]);
        $this->assertFalse($care->abilities($service->fresh())['protocol']);
    }

    public function test_product_that_only_uses_this_inbound_blocks_deletion(): void
    {
        $this->product->servers()->updateExistingPivot($this->server->id, ['inbounds' => json_encode([1])]);
        $service = app(InboundService::class);
        $this->assertSame([1, 0], [$service->productsRelyingOn($this->row('1')), $service->productsRelyingOn($this->row('2'))]);
        $this->expectException(ShopException::class);
        $service->deleteRemote($this->row('2')); // پنل آزمایشی حذف از راه API ندارد
    }

    /** @param array<string,mixed> $extra */
    private function xui(array $extra = []): Server
    {
        return $this->server(['driver' => '3x-ui', 'base_url' => 'https://xui.test', 'credentials' => ['api_key' => 'k'], ...$extra]);
    }

    public function test_xui_inbound_is_created_with_its_own_reality_keys(): void
    {
        $server = $this->xui();
        $list = [['id' => 4, 'remark' => 'قدیمی', 'protocol' => 'vless', 'port' => 443, 'enable' => true, 'settings' => '{"clients":[]}']];
        $sent = [];
        Http::fake(function (Request $request) use (&$list, &$sent) {
            if (str_ends_with($request->url(), '/inbounds/add')) {
                $sent[] = $body = $request->data();
                $list[] = ['id' => 5, 'enable' => true] + $body;

                return Http::response(['success' => true, 'obj' => ['id' => 5]]);
            }

            return Http::response(['success' => true, 'obj' => $list]);
        });
        $inbound = app(InboundService::class)->create($server, ['preset' => 'vless_reality', 'name' => 'آلمان - Reality', 'sni' => 'WWW.Intel.com']);
        $this->assertSame(['5', 'آلمان - Reality', 'vless'], [$inbound->remote_id, $inbound->name, $inbound->protocol]);
        $stream = json_decode((string) $sent[0]['streamSettings'], true);
        $this->assertSame(['reality', ['www.intel.com'], 'www.intel.com:443'], [$stream['security'], $stream['realitySettings']['serverNames'], $stream['realitySettings']['target']]);
        $private = base64_decode(strtr($stream['realitySettings']['privateKey'], '-_', '+/'));
        $this->assertSame(32, strlen($private));
        if (function_exists('sodium_crypto_scalarmult_base')) {
            $this->assertSame(sodium_crypto_scalarmult_base($private), base64_decode(strtr($stream['realitySettings']['settings']['publicKey'], '-_', '+/')));
        }
        $this->assertGreaterThan(0, $sent[0]['port']);
        $this->assertNotSame(443, $sent[0]['port']);
        try {
            app(InboundService::class)->create($server, ['preset' => 'vless_reality', 'name' => 'x', 'port' => 443]);
            $this->fail('پورت تکراری باید رد شود');
        } catch (PanelException $e) {
            $this->assertSame('conflict', $e->kind);
        }
        try {
            app(InboundService::class)->create($server, ['preset' => 'trojan_tls', 'name' => 'x']);
            $this->fail('Trojan بدون گواهی نباید ساخته شود');
        } catch (PanelException $e) {
            $this->assertStringContainsString('گواهی', $e->getMessage());
        }
        $this->assertCount(1, $sent);
    }

    public function test_old_xray_is_not_broken_by_a_reality_inbound(): void
    {
        $server = $this->xui();
        $version = '1.4.2';
        $added = 0;
        Http::fake(function (Request $request) use (&$version, &$added) {
            if (str_ends_with($request->url(), '/server/status')) {
                return Http::response(['success' => true, 'obj' => ['xray' => ['version' => $version]]]);
            }
            $added += str_ends_with($request->url(), '/add') ? 1 : 0;

            return Http::response(['success' => true, 'obj' => str_ends_with($request->url(), '/add') ? ['id' => 1] : [['id' => 1, 'remark' => 'x', 'protocol' => 'vless', 'port' => 1, 'enable' => true, 'settings' => '{}']]]);
        });
        $create = fn (string $preset): Inbound => app(InboundService::class)->create($server, ['preset' => $preset, 'name' => 'x']);
        try {
            $create('vless_reality');
            $this->fail('Xray قدیمی Reality را نمی‌شناسد و با آن بالا نمی‌آید');
        } catch (PanelException $e) {
            $this->assertSame(['unsupported', 0], [$e->kind, $added]);
        }
        $create('vmess_ws');
        $version = '26.3.1';
        $create('vless_reality');
        $this->assertSame(2, $added);
    }

    public function test_xui_inbound_with_users_is_not_deleted(): void
    {
        $server = $this->xui();
        $clients = [['email' => 'u1', 'id' => 'a']];
        $calls = [];
        Http::fake(function (Request $request) use (&$clients, &$calls) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $request->method() === 'POST' && $calls[] = $path;
            if (str_contains($path, 'setEnable')) {
                return Http::response('404 page not found', 404); // نسخه علیرضا این مسیر را ندارد
            }

            return Http::response(['success' => true, 'obj' => str_ends_with($path, '/list') ? (in_array('/panel/api/inbounds/del/4', $calls, true) ? [['id' => 7, 'remark' => 'دیگر', 'protocol' => 'vless', 'port' => 1, 'enable' => true, 'settings' => '{}']] : [['id' => 4, 'remark' => 'WS', 'protocol' => 'vmess', 'port' => 8080, 'enable' => true, 'settings' => json_encode(['clients' => $clients])]]) : null]);
        });
        $service = app(InboundService::class);
        $service->refresh($server);
        $inbound = $server->inbounds()->sole();
        $service->switchRemote($inbound, false);
        $this->assertSame(['/panel/api/inbounds/setEnable/4', '/panel/api/inbounds/update/4'], $calls);
        try {
            $service->deleteRemote($inbound->refresh());
            $this->fail('اینباندی که کاربر دارد نباید حذف شود');
        } catch (ShopException $e) {
            $this->assertStringContainsString('کاربر', $e->getMessage());
        }
        $clients = [];
        $service->deleteRemote($inbound->refresh());
        $this->assertContains('/panel/api/inbounds/del/4', $calls);
        $this->assertNotNull($inbound->refresh()->missing_at);
    }

    public function test_default_choice_skips_inbounds_that_cannot_hold_users(): void
    {
        $server = $this->xui(['driver' => 'x-ui-alireza', 'credentials' => ['username' => 'a', 'password' => 'b']]);
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $rows = [['id' => 1, 'protocol' => 'http', 'port' => 1, 'enable' => true, 'settings' => '{}'], ['id' => 2, 'protocol' => 'vless', 'port' => 2, 'enable' => false, 'settings' => '{"clients":[]}'], ['id' => 3, 'protocol' => 'vless', 'port' => 3, 'enable' => true, 'settings' => '{"clients":[]}', 'streamSettings' => '{"network":"tcp"}']];

            return str_ends_with($path, 'csrf-token') ? Http::response('', 404) : Http::response(['success' => true, 'obj' => str_ends_with($path, '/inbounds/') ? $rows : null], 200, ['Set-Cookie' => 'x-ui=1']);
        });
        app(PanelRegistry::class)->for($server)->createUser(new UserSpec('u1'));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/addClient') && (int) $r->data()['id'] === 3);
    }
}
