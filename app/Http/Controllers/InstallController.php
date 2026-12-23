<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Environment\Environment;
use App\Exceptions\ShopException;
use App\Services\System\HealthService;
use App\Services\System\Installer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** صفحه نصب گرافیکی. هیچ نشست یا دیتابیسی لازم ندارد، چون پیش از ساخته شدن آن‌ها اجرا می‌شود. */
final class InstallController
{
    public function __construct(private readonly Installer $installer) {}

    public function show(Request $request): View
    {
        return view('install', ['boot' => [
            'token' => (string) $request->attributes->get('install_token'), 'url' => $request->getSchemeAndHttpHost(), 'secure' => $request->isSecure(), 'subfolder' => trim($request->getBasePath(), '/') !== '', 'version' => (string) config('platform.version'), 'steps' => Installer::STEPS,
            // نشانه پروکسی: Cloudflare یا سرآیند ارسال‌شده از وب‌سرور جلویی
            'proxied' => $request->headers->has('CF-Connecting-IP') || $request->headers->has('X-Forwarded-For'), 'token_file' => 'storage/app/install.token', 'has_key' => str_starts_with((string) config('app.key'), 'base64:'),
        ]]);
    }

    public function check(): JsonResponse
    {
        $rows = Environment::requirements();

        return response()->json(['kind' => Environment::LABELS[Environment::kind()], 'php' => Environment::phpBinary(), 'rows' => $rows, 'ok' => array_filter($rows, fn (array $r): bool => $r['status'] === 'error') === []]);
    }

    public function database(Request $request): JsonResponse
    {
        return $this->answer(fn (): array => $this->installer->database((array) $request->input('db', [])));
    }

    public function site(Request $request): JsonResponse
    {
        return $this->answer(fn (): array => ['url' => $this->installer->url((string) $request->input('url')), ...$this->installer->site((string) $request->input('url'))]);
    }

    public function bot(Request $request): JsonResponse
    {
        return $this->answer(fn (): array => $this->installer->bot((string) $request->input('token'), (string) $request->input('api_base'), (string) $request->input('proxy')));
    }

    public function run(Request $request, string $step): JsonResponse
    {
        return $this->answer(fn (): array => $this->installer->run($step, $request->all()));
    }

    /** بعد از نصب، صفحه پایان با این مسیر می‌فهمد کران واقعاً اجرا شده است. */
    public function status(HealthService $health): JsonResponse
    {
        $checks = array_column($health->checks(), null, 'key');

        return response()->json(['cron' => $checks['cron']['status'] === 'ok', 'queue' => ($checks['queue']['status'] ?? '') !== 'fail', 'webhook' => $checks['webhook']['status'] === 'ok']);
    }

    public function ping(): Response
    {
        return response('pong', 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    /** @param callable():array<string,mixed> $work */
    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (ShopException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            // هنوز پنلی برای دیدن لاگ نیست؛ نصب‌کننده فقط برای صاحب سایت باز است، پس متن خطا نشان داده می‌شود
            return response()->json(['message' => 'خطای غیرمنتظره: '.mb_strimwidth($e->getMessage(), 0, 300, '…')], 500);
        }
    }
}
