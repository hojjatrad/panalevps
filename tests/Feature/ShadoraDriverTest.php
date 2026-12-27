<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** SHADORA روی شبیه‌ساز Seller External API: ساخت، خواندن، فهرست، تمدید، خاموش و روشن، حذف. */
final class ShadoraDriverTest extends TestCase
{
    private const BASE = 'https://seller-api.connectix.vip/externel/v1';

    /** @var array<string,array<string,mixed>> */
    private array $clients = [];

    /** @var list<int> */
    private array $extended = [];

    public function test_whole_life_of_a_client(): void
    {
        Http::fake(fn (Request $request) => $this->panel($request));
        $driver = app(PanelRegistry::class)->for(new Server(['driver' => 'shadora', 'name' => 's', 'base_url' => self::BASE, 'credentials' => ['api_key' => 'tok'], 'options' => []]));

        $driver->authenticate();
        $this->assertTrue($driver->capabilities()['create']);
        $this->assertFalse($driver->capabilities()['reset']);
        $this->assertSame(['plan-1'], array_column($driver->structure()['inbounds'], 'id'));

        $spec = new UserSpec(username: 'ignored', volumeBytes: 10 * 1024 ** 3, expiresAt: CarbonImmutable::now()->addDays(30), days: 30, inbounds: ['plan-1'], telegramId: 55);
        $made = $driver->createUser($spec);
        $this->assertSame('sel_abc', $made->username, 'نام کاربری را پنل می‌سازد');
        $this->assertSame('active', $made->status);
        $this->assertSame(10 * 1024 ** 3, $made->volumeBytes);
        $this->assertSame('https://sub.test/abc', $made->subscriptionUrl);

        $user = $driver->updateUser($made->id, new UserSpec(username: 'x', volumeBytes: 10 * 1024 ** 3, expiresAt: CarbonImmutable::now()->addDays(40), days: 40));
        $this->assertSame([10], $this->extended, 'تمدید باید همان ده روز اختلاف را بدهد');
        $this->assertSame('disabled', $driver->updateUser($made->id, new UserSpec(username: 'x', volumeBytes: 10 * 1024 ** 3, enabled: false))->status);
        $this->assertSame('active', $driver->updateUser($made->id, new UserSpec(username: 'x', volumeBytes: 10 * 1024 ** 3, enabled: true))->status);
        $this->assertCount(1, iterator_to_array($driver->listUsers(), false));

        $driver->deleteUser($made->id);
        $this->assertSame([], $this->clients);
        $this->expectException(PanelException::class);
        $driver->getUser($made->id);
    }

    public function test_wrong_token_is_an_auth_problem(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $driver = app(PanelRegistry::class)->for(new Server(['driver' => 'shadora', 'name' => 's', 'base_url' => self::BASE, 'credentials' => ['api_key' => 'bad'], 'options' => []]));

        try {
            $driver->authenticate();
            $this->fail('توکن اشتباه نباید وارد شود');
        } catch (PanelException $e) {
            $this->assertSame('auth', $e->kind);
        }
    }

    private function panel(Request $request): mixed
    {
        if (! $request->hasHeader('Authorization', 'Bearer tok')) {
            return Http::response(['message' => 'Unauthenticated.'], 401);
        }
        $path = trim(Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/externel/v1'), '/');
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $in = $request->data();
        $plan = ['id' => 'cp-1', 'plan_id' => 'plan-1', 'title' => '1 Device - 10 GB', 'is_active' => true, 'is_in_queue' => false, 'used_traffic' => 0, 'traffic_amount' => 10, 'expire_date' => now()->addDays(30)->toIso8601String()];

        return match (true) {
            $path === 'seller/balance' => Http::response(['wallet_balance' => 1, 'currency' => 'IRT']),
            $path === 'clients/get-enabled-plans' => Http::response(['plans' => [['id' => 'plan-1', 'title' => '1 Device - 10 GB', 'full_period_text' => '1 Months']]]),
            $path === 'clients/store' && $request->method() === 'POST' => $this->store($request),
            $path === 'clients/show' => isset($this->clients[$query['id'] ?? '']) ? Http::response(['client' => $this->clients[$query['id']]]) : Http::response(['message' => 'not found'], 404),
            $path === 'clients' => Http::response(['total_clients' => count($this->clients), 'clients' => ['data' => array_values($this->clients), 'current_page' => 1, 'last_page' => 1]]),
            $path === 'clients/update-is-active' => $this->mutate($in['id'], fn (array &$c) => $c['is_active'] = (bool) $in['is_active']),
            $path === 'clients/extend-plan' => $this->extend($in),
            $path === 'clients/delete' => $this->delete($in['id']),
            default => Http::response(['message' => 'not found'], 404),
        };
    }

    private function store(Request $request): mixed
    {
        if (! str_contains($request->body(), 'plan-1')) {
            return Http::response(['message' => 'plan missing'], 422);
        }
        $this->clients['c-1'] = ['id' => 'c-1', 'username' => 'sel_abc', 'password' => '12345', 'is_active' => true, 'is_expired' => false, 'subscription_link' => 'https://sub.test/abc', 'active_plan' => ['id' => 'cp-1', 'plan_id' => 'plan-1', 'is_in_queue' => false, 'used_traffic' => 0, 'traffic_amount' => 10, 'expire_date' => now()->addDays(30)->toIso8601String()]];

        return Http::response(['message' => 'client has been created', 'client_id' => 'c-1']);
    }

    /** @param  array<string,mixed>  $in */
    private function extend(array $in): mixed
    {
        $this->extended[] = (int) $in['extend_days'];

        return $this->mutate($in['id'], function (array &$c) use ($in): void {
            $c['active_plan']['expire_date'] = CarbonImmutable::parse($c['active_plan']['expire_date'])->addDays((int) $in['extend_days'])->toIso8601String();
        });
    }

    private function delete(string $id): mixed
    {
        unset($this->clients[$id]);

        return Http::response(['message' => 'client has been deleted']);
    }

    private function mutate(string $id, callable $change): mixed
    {
        if (! isset($this->clients[$id])) {
            return Http::response(['message' => 'not found'], 404);
        }
        $change($this->clients[$id]);

        return Http::response(['message' => 'client has been updated', 'client' => $this->clients[$id]]);
    }
}
