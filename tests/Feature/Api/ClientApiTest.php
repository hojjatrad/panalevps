<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Http\OpenApi\ClientSpec;
use App\Models\AppAccount;
use App\Models\AppDevice;
use App\Models\AppLoginLog;
use App\Models\BankCard;
use App\Models\Bot;
use App\Models\Campaign;
use App\Models\Coupon;
use App\Models\CryptoWallet;
use App\Models\Faq;
use App\Models\GiftCard;
use App\Models\Notice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RequiredChannel;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\Tutorial;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use App\Services\Security\InitData;
use App\Services\Vpn\CredentialService;
use App\Services\Vpn\InboundService;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;
use Tests\Support\FakePanel;

/** نرم‌افزار اختصاصی و مینی‌اپ، فقط از راه درخواست HTTP واقعی. */
final class ClientApiTest extends ApiTestCase
{
    private const API = '/api/client/v1/';

    protected const PREFIX = '/api/client/v1';

    protected function build(): array
    {
        return ClientSpec::document();
    }

    private Bot $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->shop = $this->bot(['name' => 'فروشگاه', 'username' => 'myshop_bot']);
    }

    /** @return array{0:User,1:Service,2:AppAccount,3:string} مشتری، سرویس، حساب نرم‌افزار و رمز آن */
    private function customer(int $balance = 100000, string $mode = 'service'): array
    {
        $this->settings(['credentials.mode' => $mode]);
        $user = $this->user($this->shop, ['balance' => $balance + 100000]);
        $orders = app(OrderService::class);
        $service = $orders->pay($orders->buy($user, $this->product()))->refresh()->service;
        $account = app(CredentialService::class)->accountFor($service);

        return [$user->refresh(), $service, $account, (string) $account->password_encrypted];
    }

    private function login(string $username, string $password, string $device = 'device-1', array $extra = []): TestResponse
    {
        return $this->postJson(self::API.'auth/login', ['username' => $username, 'password' => $password, 'device_id' => $device, 'device_name' => 'گوشی', 'platform' => 'android', ...$extra]);
    }

    private function as(string $token): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    /** ورود مالک از راه مینی‌اپ تلگرام */
    private function mini(User $user): self
    {
        return $this->as($this->postJson(self::API.'auth/telegram', ['bot' => $user->bot_id, 'init_data' => $this->initData($user)])->assertOk()->json('access_token'));
    }

    /** @param array<string,string> $extra */
    private function initData(User $user, array $extra = [], ?string $token = null): string
    {
        $fields = ['auth_date' => (string) time(), 'query_id' => 'AAA', 'user' => (string) json_encode(['id' => $user->telegram_id, 'first_name' => 'علی & دوستان', 'username' => 'ali'], JSON_UNESCAPED_UNICODE), ...$extra];
        ksort($fields);
        $check = implode("\n", array_map(fn ($k, $v): string => $k.'='.$v, array_keys($fields), $fields));

        return http_build_query([...$fields, 'hash' => InitData::sign($check, $token ?? (string) $user->bot->token)]);
    }

    public function test_documentation_lists_exactly_the_real_routes(): void
    {
        $this->assertSame($this->routes('client.'), $this->documented());
    }

    public function test_every_private_route_needs_a_token(): void
    {
        $public = ['client.login', 'client.telegram', 'client.refresh', 'client.config'];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (! str_starts_with((string) $route->getName(), 'client.') || in_array($route->getName(), $public, true)) {
                continue;
            }
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $this->json($method, '/'.str_replace('{id}', '1', $route->uri()))->assertStatus(401)->assertJsonPath('error', 'unauthenticated');
            $checked++;
        }
        $this->assertGreaterThan(45, $checked);
        $this->as('pva_'.str_repeat('a', 48))->getJson(self::API.'me')->assertStatus(401);
        $this->as('pvm_forged')->getJson(self::API.'me')->assertStatus(401);
    }

    public function test_app_logs_in_and_sees_only_its_own_service(): void
    {
        [$user, $service, $account, $password] = $this->customer();
        $user->update(['balance' => 900000]);
        $orders = app(OrderService::class);
        $other = $orders->pay($orders->buy($user->refresh(), $this->product()))->refresh()->service;
        $tokens = $this->login(strtoupper($account->username), $password)->assertOk()->json();
        $this->assertSame(3600, $tokens['expires_in']);
        $api = $this->as($tokens['access_token']);

        $list = $api->getJson(self::API.'services')->assertOk()->json('services');
        $this->assertSame([$service->id], array_column($list, 'id'), 'حساب یک سرویس نباید سرویس‌های دیگر صاحب حساب را ببیند');
        $api->getJson(self::API."services/{$other->id}")->assertNotFound()->assertJsonPath('error', 'not_found');
        $show = $api->getJson(self::API."services/{$service->id}")->assertOk()->json('service');
        $this->assertSame([30 * 1024 ** 3, 'active', true], [$show['usage']['total'], $show['status'], $show['can']['renew']]);
        $this->assertStringContainsString('/sub/'.$service->sub_token, $show['subscription_url']);
        $configs = $api->getJson(self::API."services/{$service->id}/configs?qr=1")->assertOk()->json();
        $this->assertSame(['vless', "panel{$service->server_id}.test", 443], [$configs['configs'][0]['type'], $configs['configs'][0]['host'], $configs['configs'][0]['port']]);
        $this->assertStringStartsWith('data:image/png;base64,', $configs['qr']);
        $server = $api->getJson(self::API.'servers')->assertOk()->json('servers.0');
        $this->assertSame([[$service->id], 443], [$server['service_ids'], $server['endpoints'][0]['port']]);
        $this->assertStringNotContainsString('panel.test', (string) json_encode($server), 'آدرس پنل مدیریت نباید به برنامه داده شود');
        $api->getJson(self::API.'me')->assertOk()->assertJsonPath('scope', 'service')->assertJsonPath('user', null);
    }

    public function test_service_account_never_reaches_the_owners_wallet(): void
    {
        [$user, $service, $account, $password] = $this->customer(500000);
        $api = $this->as($this->login($account->username, $password)->json('access_token'));
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (str_starts_with((string) $route->getName(), 'client.') && in_array('client:owner', $route->gatherMiddleware(), true)) {
                $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
                $api->json($method, '/'.str_replace('{id}', (string) $service->id, $route->uri()))->assertStatus(403)->assertJsonPath('error', 'owner_only');
            }
        }
        $api->postJson(self::API.'orders', ['type' => 'new', 'product_id' => $service->product_id])->assertStatus(403);
        $this->method('zarinpal', ['config' => ['merchant' => 'x']]);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی رضایی']);
        $this->method('card');
        $order = $api->postJson(self::API.'orders', ['type' => 'renew', 'service_id' => $service->id])->assertCreated()->json('order');
        $this->assertSame([100000, 100000, false], [$order['total'], $order['due'], $order['pay_from_wallet']], 'تمدید با این حساب باید کامل از درگاه پرداخت شود');
        $api->postJson(self::API."orders/{$order['id']}/pay")->assertStatus(403);
        $this->assertSame(500000, $user->fresh()->balance);
        $card = collect($order['methods'])->firstWhere('gateway', 'card');
        $payment = $api->postJson(self::API."orders/{$order['id']}/pay", ['method_id' => $card['id']])->assertCreated()->json('payment');
        $this->assertSame([100000, 'card', '6037991234567893'], [$payment['amount'], $payment['action']['type'], $payment['action']['number']]);
        $api->getJson(self::API."payments/{$payment['id']}")->assertOk();
        // پرداخت دیگری از همان مشتری
        $mine = Payment::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'gateway' => 'card', 'amount' => 5000, 'payable_rial' => 50000, 'status' => PaymentStatus::Pending]);
        $api->getJson(self::API."payments/{$mine->id}")->assertNotFound();
    }

    public function test_wrong_passwords_lock_the_account_and_are_logged(): void
    {
        [, , $account, $password] = $this->customer();
        $this->login('nobody', 'x1x1x1x1')->assertStatus(401)->assertJsonPath('error', 'bad_credentials');
        for ($i = 1; $i <= 5; $i++) {
            $this->login($account->username, 'wrong-'.$i)->assertStatus(401);
        }
        $this->travel(2)->minutes(); // از سقف درخواست در دقیقه رد می‌شویم؛ خود قفل ۱۵ دقیقه است
        $this->login($account->username, $password)->assertStatus(429)->assertJsonPath('error', 'locked');
        $this->travel(14)->minutes();
        $token = $this->login($account->username, $password)->assertOk()->json('access_token');
        $log = $this->as($token)->getJson(self::API.'logins')->assertOk()->json('logins');
        $this->assertSame([true, false, false], [$log[0]['success'], $log[1]['success'], $log[2]['success']]);
        $this->assertCount(7, $log);
    }

    public function test_login_is_rate_limited_per_username(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->login('someone', 'x')->assertStatus(401);
        }
        $this->login('someone', 'x')->assertStatus(429);
        $this->login('another', 'x')->assertStatus(401);
    }

    public function test_device_limit_replace_and_remove(): void
    {
        [, , $account, $password] = $this->customer();
        $account->update(['max_devices' => 2]);
        $first = $this->login($account->username, $password, 'phone-one')->assertOk()->json('access_token');
        $this->login($account->username, $password, 'phone-two')->assertOk();
        $full = $this->login($account->username, $password, 'phone-three')->assertStatus(409)->assertJsonPath('error', 'device_limit')->json('devices');
        $this->assertCount(2, $full);
        $this->assertSame('devices', AppLoginLog::query()->latest('id')->value('reason'), 'رد شدن به‌خاطر سقف دستگاه باید در تاریخچه ورود بماند');
        $this->login($account->username, $password, 'phone-one')->assertOk(); // همان دستگاه جای تازه نمی‌گیرد
        $this->as($first)->getJson(self::API.'me')->assertStatus(401); // توکن قبلی همان دستگاه باطل شده است
        $victim = AppDevice::query()->where('device_id', 'phone-two')->value('id');
        $third = $this->login($account->username, $password, 'phone-three', ['replace_device' => $victim])->assertOk()->json('access_token');
        $devices = $this->as($third)->getJson(self::API.'devices')->assertOk()->json();
        $this->assertSame([2, 2], [$devices['max'], count($devices['devices'])]);
        $this->assertSame([true], array_values(array_filter(array_column($devices['devices'], 'current'))));
        $one = AppDevice::query()->where('device_id', 'phone-one')->value('id');
        $this->as($third)->deleteJson(self::API."devices/{$one}")->assertOk();
        $this->as($third)->deleteJson(self::API."devices/{$one}")->assertNotFound();
        $this->as($third)->postJson(self::API.'auth/logout')->assertOk();
        $this->as($third)->getJson(self::API.'me')->assertStatus(401);
    }

    public function test_refresh_token_rotates_and_old_one_dies(): void
    {
        [, , $account, $password] = $this->customer();
        $first = $this->login($account->username, $password)->json();
        $this->travel(61)->minutes();
        $this->as($first['access_token'])->getJson(self::API.'me')->assertStatus(401);
        $second = $this->postJson(self::API.'auth/refresh', ['refresh_token' => $first['refresh_token']])->assertOk()->json();
        // پاسخ قبلی در راه گم شده است: همان توکن یک بار دیگر پذیرفته می‌شود
        $third = $this->postJson(self::API.'auth/refresh', ['refresh_token' => $first['refresh_token']])->assertOk()->json();
        $this->as($second['access_token'])->getJson(self::API.'me')->assertStatus(401);
        $this->as($third['access_token'])->getJson(self::API.'me')->assertOk();
        // توکن تازه استفاده شده، پس توکن قدیمی دیگر کار نمی‌کند
        $this->postJson(self::API.'auth/refresh', ['refresh_token' => $first['refresh_token']])->assertStatus(401);
        $this->as($third['access_token'])->getJson(self::API.'me')->assertOk();
        $this->travel(61)->days();
        $this->postJson(self::API.'auth/refresh', ['refresh_token' => $third['refresh_token']])->assertStatus(401);
    }

    public function test_disabled_account_and_blocked_customer_are_signed_out_at_once(): void
    {
        [$user, , $account, $password] = $this->customer();
        $token = $this->login($account->username, $password)->json('access_token');
        app(CredentialService::class)->setActive($account, false);
        $this->as($token)->getJson(self::API.'me')->assertStatus(401);
        $this->login($account->username, $password)->assertStatus(403)->assertJsonPath('error', 'disabled');
        $account->update(['is_active' => true]);
        $token = $this->login($account->username, $password)->assertOk()->json('access_token');
        $user->update(['is_active' => false]);
        $this->as($token)->getJson(self::API.'me')->assertStatus(401);
    }

    public function test_changing_the_password_signs_other_devices_out(): void
    {
        [, , $account, $password] = $this->customer();
        $a = $this->login($account->username, $password, 'phone-one')->json('access_token');
        $b = $this->login($account->username, $password, 'phone-two')->json('access_token');
        $this->as($a)->putJson(self::API.'password', ['current' => 'nope', 'password' => 'NewPass12'])->assertStatus(422)->assertJsonPath('error', 'bad_credentials');
        $this->as($a)->putJson(self::API.'password', ['current' => $password, 'password' => 'short'])->assertStatus(422);
        $new = $this->as($a)->putJson(self::API.'password', ['current' => $password, 'password' => 'NewPass12'])->assertOk()->json('access_token');
        $this->as($b)->getJson(self::API.'me')->assertStatus(401);
        $this->as($a)->getJson(self::API.'me')->assertStatus(401);
        $this->as($new)->getJson(self::API.'me')->assertOk();
        $this->login($account->username, $password)->assertStatus(401);
        $this->login($account->username, 'NewPass12', 'phone-two')->assertOk();
    }

    public function test_mini_app_needs_a_genuine_fresh_signature(): void
    {
        $user = $this->user($this->shop);
        $good = $this->initData($user);
        $this->postJson(self::API.'auth/telegram', ['bot' => $this->shop->id, 'init_data' => $good])->assertOk();
        $evil = $this->user($this->shop);
        $stolen = str_replace((string) $user->telegram_id, (string) $evil->telegram_id, $good);
        foreach ([$stolen, $this->initData($user, [], '1:other'), $this->initData($user, ['auth_date' => (string) (time() - 90000)]), 'hash=', 'x'] as $bad) {
            $this->postJson(self::API.'auth/telegram', ['bot' => $this->shop->id, 'init_data' => $bad])->assertStatus(401)->assertJsonPath('error', 'bad_init_data');
        }
        $other = $this->bot();
        $this->postJson(self::API.'auth/telegram', ['bot' => $other->id, 'init_data' => $good])->assertStatus(401);
        $this->postJson(self::API.'auth/telegram', ['bot' => 9999, 'init_data' => $good])->assertNotFound();
    }

    public function test_mini_app_registers_new_people_and_keeps_the_bots_gates(): void
    {
        $friend = $this->user($this->shop);
        $new = new User(['bot_id' => $this->shop->id, 'telegram_id' => 5550001]);
        $new->setRelation('bot', $this->shop);
        $token = $this->postJson(self::API.'auth/telegram', ['bot' => $this->shop->id, 'init_data' => $this->initData($new, ['start_param' => 'ref_'.$friend->referral_code])])->assertOk()->json('access_token');
        $user = User::query()->where('telegram_id', 5550001)->sole();
        $this->assertSame($friend->id, $user->referrer_id);
        $this->as($token)->getJson(self::API.'me')->assertOk()->assertJsonPath('scope', 'owner')->assertJsonPath('user.id', $user->uuid)->assertJsonPath('user.name', 'علی & دوستان');

        $login = fn (): TestResponse => $this->postJson(self::API.'auth/telegram', ['bot' => $this->shop->id, 'init_data' => $this->initData($new), 'recheck' => true]);
        $this->settings(['bot.forced_join' => true]);
        RequiredChannel::query()->create(['title' => 'کانال ما', 'chat_id' => '@mychannel']);
        $this->telegram->respond('getChatMember', fn (): array => ['ok' => true, 'result' => ['status' => 'left']]);
        $this->assertSame([['title' => 'کانال ما', 'url' => 'https://t.me/mychannel']], $login()->assertStatus(403)->assertJsonPath('error', 'join_required')->json('channels'));
        $this->telegram->respond('getChatMember', fn (): array => ['ok' => true, 'result' => ['status' => 'member']]);
        $login()->assertOk();
        $this->settings(['general.maintenance' => true]);
        $login()->assertStatus(503)->assertJsonPath('error', 'maintenance');
        $this->settings(['general.maintenance' => false]);
        $user->update(['is_active' => false, 'block_reason' => 'اسپم']);
        $login()->assertStatus(403)->assertJsonPath('error', 'blocked');
        $this->as($token)->getJson(self::API.'me')->assertStatus(401);
    }

    public function test_owner_shops_with_coupon_from_wallet(): void
    {
        $user = $this->user($this->shop, ['balance' => 95000]);
        $product = $this->product();
        $hidden = $this->product(['audience' => 'reseller', 'name' => 'عمده']);
        $coupon = Coupon::query()->create(['code' => 'OFF10', 'type' => 'percent', 'value' => 10]);
        $api = $this->mini($user);
        $shop = $api->getJson(self::API.'shop')->assertOk()->json();
        $this->assertSame([$product->id], array_column($shop['products'], 'id'));
        $this->assertSame([100000, null], [$shop['products'][0]['price'], $shop['products'][0]['old_price']]);
        $api->getJson(self::API."products/{$hidden->id}")->assertNotFound();
        $order = $api->postJson(self::API.'orders', ['type' => 'new', 'product_id' => $product->id])->assertCreated()->json('order');
        $this->assertSame([5000, false, []], [$order['due'], $order['pay_from_wallet'], $order['methods']]);
        $api->postJson(self::API."orders/{$order['id']}/pay")->assertStatus(422);
        $api->postJson(self::API."orders/{$order['id']}/coupon", ['coupon' => 'NOPE'])->assertStatus(422);
        $order = $api->postJson(self::API."orders/{$order['id']}/coupon", ['coupon' => 'off10'])->assertOk()->json('order');
        $this->assertSame([90000, 10000, 0, true, 'OFF10'], [$order['total'], $order['discount'], $order['due'], $order['pay_from_wallet'], $order['coupon']]);
        $paid = $api->postJson(self::API."orders/{$order['id']}/pay")->assertOk()->json();
        $this->assertSame([5000, 'completed'], [$paid['balance'], $paid['order']['status']]);
        $this->assertSame(1, $coupon->fresh()->used_count);
        $api->postJson(self::API."orders/{$order['id']}/pay")->assertStatus(409)->assertJsonPath('error', 'order_closed');
        $this->assertSame([false, true], [$order['has_invoice'], $paid['order']['has_invoice']]);
        $this->assertStringStartsWith('%PDF', (string) $api->get(self::API."orders/{$order['id']}/invoice")->assertOk()->getContent());
        // لینک امضاشده بدون توکن باز می‌شود، ولی دستکاری یا گذشت زمان آن را باطل می‌کند
        $link = $api->getJson(self::API."orders/{$order['id']}/invoice/link")->assertOk()->json('url');
        $this->assertStringStartsWith('%PDF', (string) $this->flushHeaders()->get($link)->assertOk()->getContent());
        $this->get(str_replace("/invoice/{$order['id']}", '/invoice/999', $link))->assertForbidden();
        $this->travel(2)->hours();
        $this->get($link)->assertForbidden();
        $this->travelBack();
        $api = $this->mini($user);
        $this->settings(['invoice.enabled' => false]);
        $api->getJson(self::API."orders/{$order['id']}/invoice")->assertNotFound();
        $api->getJson(self::API."orders/{$order['id']}/invoice/link")->assertNotFound();
        $this->get($link)->assertNotFound();
        $this->assertSame([1, 5000], [Service::query()->count(), $user->fresh()->balance]);
        $services = $api->getJson(self::API.'services')->assertOk()->json('services');
        $this->assertSame([$paid['order']['service_id']], array_column($services, 'id'));
        $account = $api->getJson(self::API."services/{$services[0]['id']}/account")->assertOk()->json();
        $this->login($account['username'], $account['password'])->assertOk();
    }

    public function test_custom_plan_addons_and_moving(): void
    {
        $user = $this->user($this->shop, ['balance' => 1000000]);
        $de = $this->server(['location_id' => $this->location()->id]);
        $nl = $this->server(['name' => 'هلند ۱', 'location_id' => $this->location('هلند', 'NL')->id]);
        $product = $this->product(['type' => 'custom', 'volume_bytes' => 0, 'days' => 0, 'price' => 0, 'custom' => ['gb_price' => 2000, 'day_price' => 1000, 'min_gb' => 5, 'max_gb' => 100, 'min_days' => 10, 'max_days' => 60]], $de);
        $product->servers()->attach($nl);
        $this->settings(['services.gb_price' => 3000, 'services.day_price' => 1500, 'services.user_location' => true, 'services.location_price' => 7000]);
        $api = $this->mini($user);
        $detail = $api->getJson(self::API."products/{$product->id}")->assertOk()->json('product');
        $this->assertSame(['آلمان', 'هلند'], array_column($detail['locations'], 'name'));
        $quote = $api->getJson(self::API."products/{$product->id}/quote?gb=20&days=30")->assertOk()->json();
        $this->assertSame([70000, 0, 70000], [$quote['subtotal'], $quote['discount'], $quote['total']]);
        $api->getJson(self::API."products/{$product->id}/quote?gb=500&days=30")->assertStatus(422);
        $bad = ['type' => 'new', 'product_id' => $product->id, 'gb' => 500, 'days' => 30];
        $api->postJson(self::API.'orders', $bad)->assertStatus(422);
        $order = $api->postJson(self::API.'orders', ['gb' => 20, 'location_id' => $detail['locations'][0]['id']] + $bad)->assertCreated()->json('order');
        $this->assertSame(70000, $order['total']);
        $id = $api->postJson(self::API."orders/{$order['id']}/pay")->assertOk()->json('order.service_id');
        $this->assertSame([20 * 1024 ** 3, $de->id], [Service::query()->find($id)->volume_bytes, Service::query()->find($id)->server_id]);

        $add = $api->postJson(self::API.'orders', ['type' => 'volume', 'service_id' => $id, 'units' => 10])->assertCreated()->json('order');
        $this->assertSame(30000, $add['total']);
        $api->postJson(self::API."orders/{$add['id']}/pay")->assertOk();
        $this->assertSame(30 * 1024 ** 3, Service::query()->find($id)->volume_bytes);
        $api->postJson(self::API.'orders', ['type' => 'volume', 'service_id' => $id, 'units' => 6000])->assertStatus(422);
        $api->postJson(self::API.'orders', ['type' => 'days', 'service_id' => $id])->assertStatus(422)->assertJsonValidationErrors('units');

        // تغییر پروتکل روی همان سرور
        $api->getJson(self::API."services/{$id}/protocols")->assertStatus(422);
        FakePanel::$inbounds = [['id' => 1, 'name' => 'Reality', 'protocol' => 'vless'], ['id' => 2, 'name' => 'WS', 'protocol' => 'vmess']];
        app(InboundService::class)->refresh($de);
        $this->settings(['services.user_protocol' => true]);
        $choice = $api->getJson(self::API."services/{$id}/protocols")->assertOk()->json('protocols');
        $this->assertSame(['Reality', 'WS'], array_column($choice, 'name'));
        $api->postJson(self::API."services/{$id}/protocol", ['protocol_id' => 999])->assertStatus(422);
        $api->postJson(self::API."services/{$id}/protocol", ['protocol_id' => $choice[1]['id']])->assertOk()->assertJsonPath('service.can.protocol', true);
        $this->assertSame([2], Service::query()->find($id)->inbounds);

        $where = $api->getJson(self::API."services/{$id}/locations")->assertOk()->json();
        $this->assertSame([7000, [['server_id' => $nl->id, 'name' => 'هلند', 'country' => 'NL']]], [$where['price'], $where['locations']]);
        $move = $api->postJson(self::API.'orders', ['type' => 'location', 'service_id' => $id, 'server_id' => $nl->id])->assertCreated()->json('order');
        $api->postJson(self::API."orders/{$move['id']}/pay")->assertOk();
        $this->assertSame([$nl->id, 893000], [Service::query()->find($id)->server_id, $user->fresh()->balance]);
    }

    public function test_service_self_care_follows_the_shop_settings(): void
    {
        [$user, $service] = $this->customer();
        $api = $this->mini($user);
        $id = $service->id;
        $old = $service->sub_token;
        $api->postJson(self::API."services/{$id}/toggle", ['active' => false])->assertOk()->assertJsonPath('service.is_active', false);
        $this->assertFalse(FakePanel::$users[$service->server_id][$service->panel_username]['spec']->enabled);
        $api->postJson(self::API."services/{$id}/toggle", ['active' => true])->assertOk()->assertJsonPath('service.status', 'active');
        $api->postJson(self::API."services/{$id}/rename", ['name' => "  گوشی\nمامان  "])->assertOk()->assertJsonPath('service.name', 'گوشی مامان');
        $api->postJson(self::API."services/{$id}/auto-renew", ['on' => true])->assertOk()->assertJsonPath('service.auto_renew', true);
        $api->postJson(self::API."services/{$id}/revoke")->assertOk();
        $this->assertNotSame($old, $service->fresh()->sub_token);
        $api->postJson(self::API."services/{$id}/revoke")->assertStatus(422);
        $api->deleteJson(self::API."services/{$id}")->assertStatus(422); // سرویس فعال با یک لمس اشتباه پاک نمی‌شود
        $this->settings(['services.user_toggle' => false, 'services.user_revoke' => false]);
        $this->travel(2)->minutes();
        $api->postJson(self::API."services/{$id}/toggle", ['active' => false])->assertStatus(422);
        $api->postJson(self::API."services/{$id}/revoke")->assertStatus(422);
        $this->settings(['services.user_toggle' => true]);
        $service->refresh()->update(['is_active' => false, 'disabled_by' => 'admin', 'status' => ServiceStatus::Disabled]);
        $api->postJson(self::API."services/{$id}/toggle", ['active' => true])->assertStatus(422);
    }

    public function test_transfer_hands_the_service_over_completely(): void
    {
        [$user, $service, $account, $password] = $this->customer();
        $friend = $this->user($this->shop, ['username' => 'mina']);
        $stranger = $this->user($this->bot(), ['username' => 'zahra']);
        $api = $this->mini($user);
        $api->postJson(self::API."services/{$service->id}/transfer", ['to' => '@mina'])->assertStatus(422);
        $this->settings(['services.user_transfer' => true]);
        $api->postJson(self::API."services/{$service->id}/transfer", ['to' => '@zahra'])->assertStatus(422)->assertJsonPath('error', 'no_receiver');
        $token = $this->login($account->username, $password)->json('access_token');
        $old = $service->sub_token;
        $this->mini($user)->postJson(self::API."services/{$service->id}/transfer", ['to' => '@mina'])->assertOk();
        $this->assertSame($friend->id, $service->fresh()->user_id);
        $this->assertNotSame($old, $service->fresh()->sub_token);
        $this->as($token)->getJson(self::API.'me')->assertStatus(401);
        $this->login($account->username, $password)->assertStatus(401);
        $this->mini($user)->getJson(self::API."services/{$service->id}")->assertNotFound();
        $this->mini($friend)->getJson(self::API."services/{$service->id}")->assertOk();
        $this->assertSame(0, $stranger->services()->count());
    }

    public function test_wallet_top_up_by_card_receipt(): void
    {
        $user = $this->user($this->shop);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی رضایی']);
        $method = $this->method('card');
        $api = $this->mini($user);
        $api->getJson(self::API.'wallet/methods?amount=10')->assertStatus(422);
        $this->assertSame([$method->id], array_column($api->getJson(self::API.'wallet/methods?amount=50000')->assertOk()->json('methods'), 'id'));
        $payment = $api->postJson(self::API.'wallet/top-up', ['amount' => 50000, 'method_id' => $method->id])->assertCreated()->json('payment');
        $this->assertSame([50000, 'pending', false], [$payment['amount'], $payment['status'], $payment['action']['receipt_sent']]);
        $file = UploadedFile::fake()->createWithContent('r.jpg', base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='));
        $api->post(self::API."payments/{$payment['id']}/receipt", ['file' => UploadedFile::fake()->createWithContent('r.jpg', '<?php echo 1;')])->assertStatus(422);
        $sent = $api->post(self::API."payments/{$payment['id']}/receipt", ['file' => $file])->assertOk()->json('payment');
        $this->assertSame(['review', true], [$sent['status'], $sent['action']['receipt_sent']]);
        $api->deleteJson(self::API."payments/{$payment['id']}")->assertOk()->assertJsonPath('payment.status', 'review'); // رسید در حال بررسی لغو نمی‌شود
        $wallet = $api->getJson(self::API.'wallet')->assertOk()->json();
        $this->assertSame([0, 1], [$wallet['balance'], count($wallet['open_payments'])]);
        app(PaymentService::class)->approve(Payment::query()->find($payment['id']), null);
        $this->assertSame(50000, $api->getJson(self::API.'wallet')->json('balance'));
        $rows = $api->getJson(self::API.'wallet/transactions')->assertOk()->json();
        $this->assertSame([50000, false], [$rows['transactions'][0]['amount'], $rows['more']]);
    }

    public function test_gift_points_and_transfer_are_paid_once(): void
    {
        $user = $this->user($this->shop, ['balance' => 40000, 'points' => 150]);
        $friend = $this->user($this->shop, ['username' => 'mina']);
        GiftCard::query()->create(['code' => 'GIFT1234', 'amount' => 20000]);
        $this->settings(['loyalty.enabled' => true, 'loyalty.value' => 100, 'loyalty.min' => 100, 'wallet.transfer' => true]);
        $api = $this->mini($user);
        $api->postJson(self::API.'wallet/gift', ['code' => 'gift-1234'])->assertOk()->assertJson(['amount' => 20000, 'balance' => 60000]);
        $api->postJson(self::API.'wallet/gift', ['code' => 'gift-1234'])->assertStatus(422);
        $api->postJson(self::API.'wallet/points')->assertOk()->assertJson(['amount' => 15000, 'balance' => 75000]);
        $api->postJson(self::API.'wallet/points')->assertStatus(422);
        $send = ['to' => 'mina', 'amount' => 25000, 'key' => 'request-0001'];
        $api->postJson(self::API.'wallet/transfer', $send)->assertOk()->assertJson(['balance' => 50000]);
        $api->postJson(self::API.'wallet/transfer', $send); // برنامه همان درخواست را دوباره فرستاده است
        $this->assertSame([50000, 25000], [$user->fresh()->balance, $friend->fresh()->balance]);
        $api->postJson(self::API.'wallet/transfer', ['amount' => 60000, 'key' => 'request-0002'] + $send)->assertStatus(422);
        $this->settings(['wallet.transfer' => false]);
        $api->postJson(self::API.'wallet/transfer', ['key' => 'request-0003'] + $send)->assertStatus(422)->assertJsonPath('error', 'disabled');
    }

    public function test_tickets_with_attachment_and_rating(): void
    {
        [$user, $service] = $this->customer();
        $api = $this->mini($user);
        $jpeg = UploadedFile::fake()->createWithContent('a.jpg', base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='));
        $api->postJson(self::API.'tickets', [])->assertStatus(422);
        $ticket = $api->post(self::API.'tickets', ['body' => 'وصل نمی‌شود', 'service_id' => $service->id, 'file' => $jpeg])->assertCreated()->json('ticket');
        $this->assertSame(['open', 'photo', 'وصل نمی‌شود'], [$ticket['status'], $ticket['messages'][0]['file']['type'], $ticket['messages'][0]['body']]);
        $row = Ticket::query()->sole();
        $this->assertSame($service->id, $row->service_id);
        Storage::disk('local')->assertExists((string) $row->messages()->first()->file_path);
        $this->assertSame('image/jpeg', $this->flushHeaders()->get($ticket['messages'][0]['file']['url'])->assertOk()->headers->get('Content-Type'));
        $this->get(strtok($ticket['messages'][0]['file']['url'], '?') ?: '')->assertForbidden();
        $api = $this->mini($user);
        $api->postJson(self::API."tickets/{$ticket['id']}/messages", ['body' => 'هنوز هم'])->assertOk();
        $api->postJson(self::API."tickets/{$ticket['id']}/rate", ['stars' => 5])->assertStatus(422);
        $api->postJson(self::API."tickets/{$ticket['id']}/close")->assertOk()->assertJsonPath('ticket.status', 'closed');
        $api->postJson(self::API."tickets/{$ticket['id']}/rate", ['stars' => 5])->assertOk()->assertJsonPath('ticket.rating', 5);
        $this->mini($this->user($this->shop))->getJson(self::API."tickets/{$ticket['id']}")->assertNotFound();
    }

    public function test_content_notices_and_reports_stay_inside_the_bot(): void
    {
        $user = $this->user($this->shop);
        $other = $this->bot();
        Notice::query()->create(['title' => 'سرور تازه', 'body' => 'هلند اضافه شد']);
        Notice::query()->create(['title' => 'مال دیگری', 'body' => '-', 'bot_id' => $other->id]);
        Notice::query()->create(['title' => 'خاموش', 'body' => '-', 'is_active' => false]);
        Tutorial::query()->create(['os' => 'android', 'title' => 'اندروید', 'body' => '<b>نصب</b>', 'links' => [['text' => 'v2rayNG', 'url' => 'https://example.com/a.apk']]]);
        Faq::query()->create(['question' => 'چند دستگاه؟', 'answer' => 'دو تا']);
        $api = $this->mini($user);
        $this->assertSame(['سرور تازه'], array_column($api->getJson(self::API.'notices')->assertOk()->json('notices'), 'title'));
        $help = $api->getJson(self::API.'help')->assertOk()->json();
        $this->assertSame(['android', 'اندروید', 'چند دستگاه؟'], [$help['systems'][0]['key'], $help['tutorials'][0]['title'], $help['faqs'][0]['question']]);
        $api->putJson(self::API.'notifications', ['key' => 'volume', 'on' => false])->assertOk();
        $this->assertFalse($user->fresh()->wantsNotice('volume'));
        $this->assertStringContainsString('ref_'.$user->referral_code, $api->getJson(self::API.'referral')->assertOk()->json('link'));
        $config = $this->getJson(self::API.'config')->assertOk()->json();
        $this->assertSame([$this->shop->id, 'https://t.me/myshop_bot'], [$config['bot'], $config['bot_url']]);
    }

    public function test_wheel_is_spun_once_a_day(): void
    {
        $user = $this->user($this->shop);
        $wheel = Campaign::query()->create(['type' => 'wheel', 'name' => 'گردونه', 'config' => ['limit' => 'daily', 'prizes' => [['label' => 'پوچ', 'type' => 'nothing', 'weight' => 0], ['label' => '۵ هزار تومان', 'type' => 'balance', 'value' => 5000, 'weight' => 1]]]]);
        $api = $this->mini($user);
        $reward = $api->getJson(self::API.'rewards')->assertOk()->json('rewards.0');
        $this->assertSame([true, ['۵ هزار تومان']], [$reward['can_claim'], $reward['prizes']], 'جایزه‌ای که هیچ شانسی ندارد نباید نمایش داده شود');
        $win = $api->postJson(self::API."rewards/{$wheel->id}/claim")->assertOk()->json();
        $this->assertSame([true, 0, 5000, false], [$win['won'], $win['index'], $win['balance'], $win['reward']['can_claim']]);
        $api->postJson(self::API."rewards/{$wheel->id}/claim")->assertStatus(422);
        $this->assertSame(5000, $user->fresh()->balance);
    }

    public function test_the_rest_of_the_routes(): void
    {
        [$user, $service] = $this->customer();
        $api = $this->mini($user);
        $this->assertContains('expiry', array_column($api->getJson(self::API.'notifications')->assertOk()->json('notifications'), 'key'));
        $plans = $api->getJson(self::API."services/{$service->id}/plans")->assertOk()->json();
        $this->assertSame([$service->product_id, [$service->product_id]], [$plans['current'], array_column($plans['plans'], 'id')]);

        // رمز تازه، رمز قبلی را از کار می‌اندازد
        $before = $api->getJson(self::API."services/{$service->id}/account")->json('password');
        $after = $api->postJson(self::API."services/{$service->id}/account", ['action' => 'regenerate'])->assertOk()->json();
        $this->assertNotSame($before, $after['password']);
        $this->login($after['username'], $before)->assertStatus(401);
        $this->login($after['username'], $after['password'])->assertOk();
        $this->mini($user)->postJson(self::API."services/{$service->id}/account", ['action' => 'disable'])->assertOk()->assertJsonPath('active', false);
        $this->login($after['username'], $after['password'])->assertStatus(403);

        $api = $this->mini($user);
        $order = $api->postJson(self::API.'orders', ['type' => 'renew', 'service_id' => $service->id])->assertCreated()->json('order');
        $api->deleteJson(self::API."orders/{$order['id']}")->assertOk();
        $api->deleteJson(self::API."orders/{$order['id']}")->assertStatus(409);
        $this->assertSame(OrderStatus::Cancelled, Order::query()->find($order['id'])->status);

        $ticket = $api->postJson(self::API.'tickets', ['body' => 'سلام'])->assertCreated()->json('ticket');
        $this->assertSame([$ticket['id']], array_column($api->getJson(self::API.'tickets')->assertOk()->json('tickets'), 'id'));
        $api->getJson(self::API."tickets/{$ticket['id']}")->assertOk()->assertJsonPath('ticket.messages.0.from', 'user');

        $service->refresh()->update(['status' => ServiceStatus::Expired, 'expires_at' => now()->subDay()]);
        $api->deleteJson(self::API."services/{$service->id}")->assertOk();
        $this->assertArrayNotHasKey($service->panel_username, FakePanel::$users[$service->server_id] ?? []);
        $api->getJson(self::API."services/{$service->id}")->assertNotFound();
    }

    public function test_crypto_payment_is_confirmed_by_its_transaction_id(): void
    {
        $user = $this->user($this->shop);
        CryptoWallet::query()->create(['network' => 'trc20', 'address' => 'TWallet1', 'label' => 'اصلی']);
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
        $method = $this->method('usdt_trc20');
        $api = $this->mini($user);
        $payment = $api->postJson(self::API.'wallet/top-up', ['amount' => 500000, 'method_id' => $method->id])->assertCreated()->json('payment');
        $this->assertSame(['crypto', 'TWallet1'], [$payment['action']['type'], $payment['action']['address']]);
        $txid = str_repeat('ab', 32);
        $sent = [];
        Http::fake(['api.trongrid.io/*' => function () use (&$sent) {
            return Http::response(['data' => $sent]);
        }]);
        $api->postJson(self::API."payments/{$payment['id']}/check")->assertOk()->assertJsonPath('payment.status', 'pending');
        $api->postJson(self::API."payments/{$payment['id']}/txid", ['txid' => 'سلام'])->assertStatus(422);
        $sent = [['transaction_id' => $txid, 'token_info' => ['address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'decimals' => 6], 'block_timestamp' => time() * 1000, 'to' => 'TWallet1', 'type' => 'Transfer', 'value' => (string) (int) round((float) $payment['action']['amount'] * 1000000)]];
        $done = $api->postJson(self::API."payments/{$payment['id']}/txid", ['txid' => 'https://tronscan.org/#/transaction/'.$txid])->assertOk()->json();
        $this->assertSame(['paid', 500000, $txid], [$done['payment']['status'], $done['balance'], $done['payment']['reference']]);
    }

    public function test_answers_never_carry_internal_fields(): void
    {
        [$user, $service] = $this->customer();
        $api = $this->mini($user);
        $all = '';
        foreach (['me', 'services', "services/{$service->id}", "services/{$service->id}/configs", 'servers', 'shop', 'orders', 'orders/'.Order::query()->value('id'), 'wallet', 'wallet/transactions', 'config'] as $path) {
            $all .= $api->getJson(self::API.$path)->assertOk()->content();
        }
        foreach (['"cost"', '"secrets"', '"base_url"', '"panel_id"', '"token"', '"credentials"', '"admin_note"', '"reseller_id"', 'https:\/\/panel.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertSame(OrderStatus::Completed, Order::query()->first()->status);
    }

    /** باید آخرین تست این فایل بماند. */
    public function test_zz_every_documented_route_answered_successfully(): void
    {
        $this->assertEverythingWasCalled(count(array_filter(get_class_methods($this), fn (string $m): bool => str_starts_with($m, 'test_'))));
    }
}
