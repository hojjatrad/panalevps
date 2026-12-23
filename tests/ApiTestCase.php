<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApi;

/** پایه تست‌های API؛ هر پاسخی که تست‌ها بگیرند خودکار با مستندات سنجیده می‌شود. */
abstract class ApiTestCase extends TestCase
{
    protected const PREFIX = '';

    protected OpenApi $spec;

    /** @var array<string,mixed>|null */
    private ?array $cached = null;

    /** @var array<class-string,int> تعداد تست‌های اجراشده هر کلاس */
    private static array $ran = [];

    /** @return array<string,mixed> */
    abstract protected function build(): array;

    /** @return array<string,mixed> */
    protected function document(): array
    {
        return $this->cached ??= $this->build();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->spec = new OpenApi($this->document());
        self::$ran[static::class] = (self::$ran[static::class] ?? 0) + 1;
    }

    /**
     * @param  string  $method
     * @param  string  $uri
     * @param  array<string,mixed>  $parameters
     * @param  array<string,mixed>  $cookies
     * @param  array<string,mixed>  $files
     * @param  array<string,mixed>  $server
     * @param  string|null  $content
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null): TestResponse
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $route = $this->app['request']->route();
        if ($route instanceof RoutingRoute && str_starts_with('/'.$route->uri(), static::PREFIX)) {
            $path = $this->path($route);
            // بخش پنهان (مثل مدیران) عمداً در مستندات نیست و باید ۴۰۴ بدهد
            if (isset($this->document()['paths'][$path]) || $response->getStatusCode() !== 404) {
                $this->spec->check((string) $method, $path, $response->getStatusCode(), str_contains((string) $response->headers->get('Content-Type'), 'json') ? $response->json() : null);
            }
        }

        return $response;
    }

    protected function path(RoutingRoute $route): string
    {
        return substr('/'.$route->uri(), strlen(static::PREFIX)) ?: '/';
    }

    /** @return list<string> همه مسیرهای ثبت‌شده به شکل «get /path» */
    protected function routes(string $name): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (str_starts_with((string) $route->getName(), $name)) {
                $out[] = strtolower(array_values(array_diff($route->methods(), ['HEAD']))[0]).' '.$this->path($route);
            }
        }
        sort($out);

        return $out;
    }

    /**
     * آخرین تست هر کلاس: مسیری که هیچ تستی پاسخ موفقش را ندیده، پیدا می‌شود.
     * اگر فقط بخشی از تست‌ها اجرا شده باشد، نتیجه‌ای ندارد و رد می‌شود.
     */
    protected function assertEverythingWasCalled(int $tests): void
    {
        if (self::$ran[static::class] < $tests) {
            $this->markTestSkipped('فقط همراه همه تست‌های این کلاس معنا دارد.');
        }
        $this->assertSame([], array_values(array_diff($this->documented(), array_keys(OpenApi::$seen))), 'این مسیرها هیچ پاسخ موفقی در تست‌ها نداشته‌اند');
    }

    /** @return list<string> */
    protected function documented(): array
    {
        $out = [];
        foreach ($this->document()['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                $out[] = $method.' '.$path;
            }
        }
        sort($out);

        return $out;
    }
}
