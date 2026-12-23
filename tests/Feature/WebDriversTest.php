<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * چرخه کامل کاربر روی پنل‌هایی که در محیط توسعه نصب نشده‌اند. پاسخ‌های ساختگی، قانون‌های خوانده‌شده
 * از سورس همان پنل‌ها را اجرا می‌کنند (مثل رد شدن تاریخ گذشته در Remnawave).
 */
final class WebDriversTest extends TestCase
{
    /** @var array<string,array<string,mixed>> */
    private array $users = [];

    /** @var list<string> */
    private array $calls = [];

    /** @return array<string,array{0:string,1:array<string,mixed>}> */
    public static function panels(): array
    {
        return [
            'remnawave' => ['remnawave', ['api_key' => 'tok']],
            'pasarguard' => ['pasarguard', ['api_key' => 'pg_key']],
            'hiddify' => ['hiddify', ['api_key' => '7f3d5b6e-1111-4222-8333-444455556666']],
            'wgeasy' => ['wg-easy', ['username' => 'admin', 'password' => 'p']],
            'outline' => ['outline', []],
        ];
    }

    /** @param array<string,mixed> $credentials */
    #[DataProvider('panels')]
    public function test_whole_life_of_a_user(string $panel, array $credentials): void
    {
        $driver = $this->driver($panel, $credentials);
        $driver->authenticate();
        $can = $driver->capabilities();
        $spec = fn (int $gb, bool $enabled = true): UserSpec => new UserSpec(username: 'u1_abc', volumeBytes: $gb * 1024 ** 3, expiresAt: CarbonImmutable::now()->addDays(30), days: 30, deviceLimit: 2, enabled: $enabled, telegramId: 55, note: 'n');

        $made = $driver->createUser($spec(10));
        $this->assertSame('u1_abc', $made->username);
        $this->assertSame('active', $made->status);
        $this->assertTrue($made->subscriptionUrl !== null || $made->links !== [], 'کاربر باید لینک یا کانفیگ داشته باشد');

        $user = $driver->updateUser($made->id, $spec(25));
        if ($driver->enforcesLimits()) {
            $this->assertSame(25 * 1024 ** 3, $user->volumeBytes);
            $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $user->expiresAt?->timestamp, 86400);
        }
        $this->assertSame('disabled', $driver->updateUser($made->id, $spec(25, false))->status);
        $driver->setEnabled($made->id, true);
        $this->assertSame('active', $driver->getUser($made->id)->status);
        $this->assertCount(1, iterator_to_array($driver->listUsers(), false));

        if ($can['reset']) {
            $driver->resetUsage($made->id);
            $this->assertSame(0, $driver->getUser($made->id)->usedBytes);
        }
        $id = $can['revoke'] ? $driver->revoke($made->id)->id : $made->id;
        $driver->deleteUser($id);
        $this->assertSame([], $this->users);
        try {
            $driver->getUser($id);
            $this->fail('کاربر حذف‌شده نباید پیدا شود');
        } catch (PanelException $e) {
            $this->assertSame('not_found', $e->kind);
        }
    }

    /** Remnawave تاریخ گذشته را رد می‌کند؛ تغییر سرویس منقضی نباید به خطا بخورد. */
    public function test_expired_user_can_still_be_changed_on_remnawave(): void
    {
        $driver = $this->driver('remnawave', ['api_key' => 'tok']);
        $driver->createUser(new UserSpec(username: 'u1_abc', volumeBytes: 10, expiresAt: CarbonImmutable::now()->addDay(), days: 1));
        $past = new UserSpec(username: 'u1_abc', volumeBytes: 99, expiresAt: CarbonImmutable::now()->subDay(), days: 1);

        $live = $driver->updateUser('u1_abc', $past);
        $this->assertTrue($live->expiresAt?->lte(now()->addMinutes(2)), 'کاربر زنده باید همان لحظه منقضی شود');
        $this->users['u1_abc']['expireAt'] = now()->subHour()->format('Y-m-d\TH:i:s.000\Z');
        $this->users['u1_abc']['status'] = 'EXPIRED';
        $user = $driver->updateUser('u1_abc', $past);
        $this->assertSame(99, $user->volumeBytes);
        $this->assertSame('expired', $user->status, 'کاربر منقضی نباید دوباره روشن شود');
    }

    public function test_wrong_key_is_reported_as_an_auth_problem(): void
    {
        foreach (self::panels() as $panel => [$key, $credentials]) {
            if ($credentials === []) {
                continue;
            }
            Http::fake(fn () => Http::response(['detail' => 'no'], 401));
            try {
                $this->make($key, $credentials)->authenticate();
                $this->fail($panel.' با کلید اشتباه هم وارد شد');
            } catch (PanelException $e) {
                $this->assertSame('auth', $e->kind, $panel);
            }
            $this->app->forgetInstance(Factory::class);
            Http::clearResolvedInstances();
        }
    }

    /** @param array<string,mixed> $credentials */
    private function make(string $panel, array $credentials): Driver
    {
        return app(PanelRegistry::class)->for(new Server(['driver' => $panel, 'name' => 's', 'base_url' => 'https://panel.test/secret', 'credentials' => $credentials, 'options' => []]));
    }

    /** @param array<string,mixed> $credentials */
    private function driver(string $panel, array $credentials): Driver
    {
        $handler = $this->{str_replace(['-', '_'], '', $panel)}(...);
        Http::fake(function (Request $request) use ($handler) {
            $path = trim(Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/secret'), '/');
            $this->calls[] = $request->method().' '.$path;

            return $handler($request, $request->method(), $path, (array) json_decode($request->body(), true)) ?? Http::response(['message' => 'not found'], 404);
        });

        return $this->make($panel, $credentials);
    }

    /** @param array<string,mixed> $in */
    private function remnawave(Request $request, string $method, string $path, array $in): mixed
    {
        if (! $request->hasHeader('Authorization', 'Bearer tok') || ! $request->hasHeader('X-Forwarded-Proto', 'https')) {
            return Http::response([], 401);
        }
        $ok = fn (mixed $value): mixed => Http::response(['response' => $value]);
        $one = fn (Closure $match): ?array => collect($this->users)->first($match);
        if ($path === 'api/internal-squads') {
            return $ok(['internalSquads' => [['uuid' => 'sq-1', 'name' => 'Default', 'info' => ['inboundsCount' => 2]]]]);
        }
        if ($path === 'api/users' && $method === 'POST') {
            $this->assertSame(['sq-1'], $in['activeInternalSquads']);
            $this->users[$in['username']] = [...$in, 'id' => 7, 'status' => 'ACTIVE', 'shortUuid' => 'short', 'subscriptionUrl' => 'https://sub.test/short', 'userTraffic' => ['usedTrafficBytes' => 5]];

            return $ok($this->users[$in['username']]);
        }
        if ($path === 'api/users' && $method === 'PATCH') {
            if (isset($in['expireAt']) && CarbonImmutable::parse($in['expireAt'])->isPast()) {
                return Http::response(['message' => 'Expiration date cannot be in the past'], 400);
            }
            $this->users[$in['username']] = [...$this->users[$in['username']], ...$in];

            return $ok($this->users[$in['username']]);
        }
        if ($path === 'api/users') {
            return $ok(['users' => array_values($this->users)]);
        }
        if (preg_match('#^api/users/by-username/(.+)$#', $path, $m) === 1) {
            return isset($this->users[$m[1]]) ? $ok($this->users[$m[1]]) : null;
        }
        if (preg_match('#^api/users/7(/actions/([a-z-]+))?$#', $path, $m) === 1 && ($user = $one(fn (array $u): bool => $u['id'] === 7)) !== null) {
            $name = $user['username'];
            if ($method === 'DELETE') {
                unset($this->users[$name]);

                return $ok(['isDeleted' => true]);
            }
            match ($m[2]) {
                'enable' => $this->users[$name]['status'] = 'ACTIVE', 'disable' => $this->users[$name]['status'] = 'DISABLED',
                'reset-traffic' => $this->users[$name]['userTraffic']['usedTrafficBytes'] = 0, default => $this->users[$name]['shortUuid'] = 'new',
            };

            return $ok($this->users[$name]);
        }

        return null;
    }

    /** @param array<string,mixed> $in */
    private function pasarguard(Request $request, string $method, string $path, array $in): mixed
    {
        if (! $request->hasHeader('X-Api-Key', 'pg_key')) {
            return Http::response([], 401);
        }
        if ($path === 'api/system') {
            return Http::response(['version' => '5.6.0', 'total_user' => 1]);
        }
        if ($path === 'api/groups') {
            return Http::response(['groups' => [['id' => 3, 'name' => 'g', 'inbound_tags' => ['a'], 'is_disabled' => false], ['id' => 4, 'name' => 'off', 'is_disabled' => true]]]);
        }
        if ($path === 'api/user' && $method === 'POST') {
            $this->assertSame([3], $in['group_ids'], 'گروه غیرفعال نباید انتخاب شود');
            $this->users[$in['username']] = [...$in, 'used_traffic' => 9, 'subscription_url' => '/sub/x'];

            return Http::response($this->users[$in['username']], 201);
        }
        if ($path === 'api/users') {
            return Http::response(['users' => array_values($this->users)]);
        }
        if (preg_match('#^api/user/([^/]+)(/(.+))?$#', $path, $m) !== 1 || ! isset($this->users[$m[1]])) {
            return null;
        }
        $user = &$this->users[$m[1]];
        $action = $m[3] ?? '';
        if ($method === 'DELETE') {
            unset($user, $this->users[$m[1]]);

            return Http::response([]);
        }
        if ($action === 'disabled') {
            $user['status'] = $in['disabled'] ? 'disabled' : 'active';
        } elseif ($action === 'reset') {
            $user['used_traffic'] = 0;
        } elseif ($action === 'revoke_sub') {
            $user['subscription_url'] = '/sub/y';
        } elseif ($method === 'PUT') {
            $user = [...$user, ...$in];
        }

        return Http::response($user);
    }

    /** @param array<string,mixed> $in */
    private function hiddify(Request $request, string $method, string $path, array $in): mixed
    {
        if (! $request->hasHeader('Hiddify-API-Key')) {
            return Http::response([], 401);
        }
        $path = Str::after($path, 'api/v2/');
        if ($path === 'admin/me') {
            return Http::response(['name' => 'admin']);
        }
        if ($path === 'admin/all-configs') {
            return Http::response(['chconfigs' => [['proxy_path_client' => 'clientpath']]]);
        }
        if ($path === 'admin/user') {
            if ($method === 'GET') {
                return Http::response(array_values($this->users));
            }
            $this->users[$in['uuid']] = [...$in, 'current_usage_GB' => 1];

            return Http::response($this->users[$in['uuid']]);
        }
        $id = Str::after($path, 'admin/user/');
        if (! isset($this->users[$id])) {
            return null;
        }
        if ($method === 'DELETE') {
            unset($this->users[$id]);

            return Http::response(['msg' => 'ok']);
        }
        if ($method === 'PATCH') {
            $user = [...$this->users[$id], ...$in];
            unset($this->users[$id]);
            $this->users[$user['uuid']] = $user;

            return Http::response($user);
        }

        return Http::response($this->users[$id]);
    }

    /** @param array<string,mixed> $in */
    private function wgeasy(Request $request, string $method, string $path, array $in): mixed
    {
        if ($path === 'api/session') {
            return Http::response(['loggedIn' => false], 401);
        }
        if (! $request->hasHeader('Authorization', 'Basic '.base64_encode('admin:p'))) {
            return Http::response([], 401);
        }
        if ($path === 'api/client') {
            if ($method === 'POST') {
                $this->users['12'] = ['id' => 12, 'name' => $in['name'], 'enabled' => true, 'transferRx' => 10, 'transferTx' => 5];

                return Http::response(['success' => true, 'clientId' => 12]);
            }

            return Http::response(array_values($this->users));
        }
        if (preg_match('#^api/client/(\d+)(/(.+))?$#', $path, $m) !== 1 || ! isset($this->users[$m[1]])) {
            return null;
        }
        if ($method === 'DELETE') {
            unset($this->users[$m[1]]);

            return Http::response(['success' => true]);
        }
        if (($m[3] ?? '') === 'configuration') {
            return Http::response("[Interface]\nPrivateKey = x\n", 200, ['Content-Type' => 'text/plain']);
        }
        $this->users[$m[1]]['enabled'] = $m[3] === 'enable';

        return Http::response(['success' => true]);
    }

    /** @param array<string,mixed> $in */
    private function outline(Request $request, string $method, string $path, array $in): mixed
    {
        if ($path === 'server') {
            return Http::response(['serverId' => 's', 'version' => '1.12']);
        }
        if ($path === 'metrics/transfer') {
            return Http::response(['bytesTransferredByUserId' => ['0' => 3]]);
        }
        if ($path === 'access-keys') {
            if ($method === 'GET') {
                return Http::response(['accessKeys' => array_values($this->users)]);
            }
            $this->users['k0'] = ['id' => '0', 'name' => $in['name'], 'accessUrl' => 'ss://abc@1.1.1.1:443/?outline=1', 'dataLimit' => $in['limit'] ?? null];

            return Http::response($this->users['k0'], 201);
        }
        if (! str_starts_with($path, 'access-keys/0') || $this->users === []) {
            return null;
        }
        if (str_ends_with($path, '/data-limit')) {
            $this->users['k0']['dataLimit'] = $method === 'DELETE' ? null : $in['limit'];

            return Http::response('', 204);
        }
        if ($method === 'DELETE') {
            $this->users = [];

            return Http::response('', 204);
        }

        return Http::response($this->users['k0']);
    }
}
