<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Environment\Environment;
use Illuminate\Config\Repository;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Predis\Client;
use Predis\PredisException;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/** قطع و وصل شدن Redis نباید کاری را در صف جا بگذارد. */
final class QueueGuardTest extends TestCase
{
    private string $file;

    private ?string $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = storage_path('framework/cache/redis-state.json');
        $this->before = is_file($this->file) ? (string) file_get_contents($this->file) : null;
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->before === null ? @unlink($this->file) : file_put_contents($this->file, $this->before);
        $this->forget();
        parent::tearDown();
    }

    private function forget(): void
    {
        (new ReflectionProperty(Environment::class, 'redis'))->setValue(null, null);
    }

    private function redis(bool $up): void
    {
        file_put_contents($this->file, json_encode(['ok' => $up, 'at' => time()]));
    }

    public function test_auto_drivers_follow_redis_even_after_the_config_is_cached(): void
    {
        $config = new Repository(['cache' => ['default' => 'auto'], 'session' => ['driver' => 'auto'], 'queue' => ['default' => 'auto'], 'database' => ['redis' => ['client' => 'predis']]]);
        $this->redis(false);
        Environment::applyDrivers($config);
        $this->assertSame(['file', 'file', 'database'], [$config->get('cache.default'), $config->get('session.driver'), $config->get('queue.default')]);

        // همان مقدارها مثل config:cache دوباره خوانده می‌شوند، ولی حالا Redis وصل است
        $this->forget();
        $this->redis(true);
        Environment::applyDrivers($config);
        $this->assertSame(['redis', 'redis', 'redis'], [$config->get('cache.default'), $config->get('session.driver'), $config->get('queue.default')]);

        // مقداری که مدیر خودش نوشته دست نمی‌خورد
        $fixed = new Repository(['cache' => ['default' => 'file'], 'session' => ['driver' => 'auto'], 'queue' => ['default' => 'database'], 'database' => ['redis' => ['client' => 'predis']]]);
        Environment::applyDrivers($fixed);
        $this->assertSame(['file', 'redis', 'database'], [$fixed->get('cache.default'), $fixed->get('session.driver'), $fixed->get('queue.default')]);
    }

    public function test_a_running_worker_restarts_when_redis_comes_or_goes(): void
    {
        config(['platform.auto_drivers' => ['queue.default']]);
        $this->redis(false);
        $this->assertFalse(Environment::redisAvailable());
        $worker = $this->app->make('queue.worker');
        $worker->shouldQuit = false;

        $this->travel(1)->minutes();
        Event::dispatch(new Looping('database', 'default'));
        $this->assertFalse(Environment::driversChanged());

        $this->redis(true);
        $this->assertTrue(Environment::driversChanged());
        $this->assertFalse(Environment::redisAvailable(), 'همین پردازه تا پایان با درایور قبلی کار می‌کند');

        config(['platform.auto_drivers' => []]);
        $this->assertFalse(Environment::driversChanged(), 'وقتی درایور ثابت است چیزی برای عوض شدن نیست');
    }

    public function test_a_lost_connection_is_noticed_at_once(): void
    {
        $this->redis(true);
        report(new RuntimeException('خطای بی‌ربط'));
        $this->assertFileExists($this->file);
        try {
            (new Client(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]))->ping(); // هیچ سرویسی روی این پورت نیست
            $this->fail('اتصال باید رد شود');
        } catch (PredisException $lost) {
            report(new RuntimeException('در لایه بالاتر', 0, $lost));
        }
        $this->assertFileDoesNotExist($this->file);
    }
}
