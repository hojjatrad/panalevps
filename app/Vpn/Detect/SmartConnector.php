<?php

declare(strict_types=1);

namespace App\Vpn\Detect;

use App\Models\Server;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\PanelRegistry;
use App\Vpn\Ssh\SshDriver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * اتصال هوشمند: مدیر هر اطلاعاتی دارد وارد می‌کند، سیستم آدرس، نوع پنل، روش ورود و قابلیت‌ها را پیدا می‌کند.
 * همه درخواست‌های تشخیص GET و فقط‌خواندنی هستند.
 */
final class SmartConnector
{
    public function __construct(private readonly PanelRegistry $registry) {}

    /**
     * @param  array<string,mixed>  $input  url، api_key، username، password، ssh_host، ssh_port، ssh_user، ssh_password، ssh_key، insecure_tls، driver
     * @return array<string,mixed>
     */
    public function connect(array $input): array
    {
        $input = $this->normalizeInput($input);
        $forced = (string) ($input['driver'] ?? '');
        if (! empty($input['ssh_host'])) {
            return $this->connectSsh($input, $forced);
        }
        $candidates = $this->candidateUrls((string) ($input['url'] ?? ''));
        if ($candidates === []) {
            return $this->failure(new PanelException('input', 'آدرس پنل معتبر نیست.', 'نمونه درست: https://panel.example.com:2053/secretpath'));
        }
        $ranked = [];
        $unreachable = null;
        $reachable = false;
        foreach ($candidates as $url) {
            [$results, $error, $tlsIssue] = $this->probe($url, (bool) ($input['insecure_tls'] ?? false));
            if (! $results->reachable()) {
                $unreachable ??= $error;

                continue;
            }
            $reachable = true;
            foreach ($this->registry->all() as $key => $class) {
                $score = min(100, $class::fingerprint($results));
                if ($score >= 25 || $key === $forced) {
                    $ranked[] = ['driver' => $key, 'label' => $class::label(), 'color' => $class::color(), 'score' => $key === $forced ? max(100, $score) : $score, 'url' => $url, 'insecure' => $tlsIssue];
                }
            }
        }
        usort($ranked, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        if ($ranked === []) {
            // اگر یکی از آدرس‌ها جواب داده باشد، مشکل شبکه نیست؛ خطای آدرس حدسی دوم نباید مدیر را گمراه کند
            return $this->failure(! $reachable && $unreachable !== null ? $unreachable : new PanelException('unknown_panel', 'نوع پنل شناسایی نشد.', 'مسیر مخفی پنل را کامل وارد کنید، یا نوع پنل را دستی انتخاب کنید. برای پنل ناشناخته از «درایور سفارشی» استفاده کنید.'));
        }
        $firstError = null;
        foreach ($this->uniqueCandidates($ranked) as $candidate) {
            $server = $this->makeServer($candidate, $input);
            try {
                return $this->inspect($server, $candidate, $ranked);
            } catch (PanelException $e) {
                $firstError ??= $e;
            }
        }

        return $this->failure($firstError, $ranked);
    }

    /**
     * تست واقعی ساخت، خواندن و حذف با یک کاربر آزمایشی که در پایان پاک می‌شود.
     *
     * @return list<array{step:string,ok:bool,message:string}>
     */
    public function selfTest(Server $server): array
    {
        $driver = $this->registry->for($server);
        $steps = [];
        $made = null;
        $run = function (string $label, callable $action) use (&$steps): bool {
            try {
                $action();
                $steps[] = ['step' => $label, 'ok' => true, 'message' => 'موفق'];

                return true;
            } catch (Throwable $e) {
                $steps[] = ['step' => $label, 'ok' => false, 'message' => $e instanceof PanelException ? trim($e->getMessage().' '.$e->hint) : $e->getMessage()];

                return false;
            }
        };
        $inbounds = array_values(array_map(fn (array $i) => $i['id'], array_slice($server->structure['inbounds'] ?? [], 0, 1)));
        $spec = new UserSpec(username: 'pvtest'.random_int(10000, 99999), volumeBytes: 1024 ** 3, expiresAt: CarbonImmutable::now()->addDay(), days: 1, inbounds: $inbounds, note: 'panalevps self-test');
        $created = $run('ساخت کاربر آزمایشی', function () use ($driver, $spec, &$made): void {
            $made = $driver->createUser($spec);
        });
        if ($created && $made !== null) {
            $id = $made->id;
            $run('خواندن کاربر و لینک', function () use ($driver, $id, $made): void {
                $user = $driver->getUser($id);
                // بعضی سرویس‌ها (مثل ocserv) رمز را هش می‌کنند و کانفیگ را فقط هنگام ساخت می‌دهند
                if ($user->subscriptionUrl === null && $user->links === [] && $made->links === []) {
                    throw new PanelException('links', 'پنل لینک اشتراک یا کانفیگ برنگرداند.', 'آدرس Subscription را در تنظیمات پنل کامل کنید.');
                }
            });
            $run('حذف کاربر آزمایشی', fn () => $driver->deleteUser($id));
        }

        return $steps;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function normalizeInput(array $input): array
    {
        $url = trim((string) ($input['url'] ?? ''));
        // خروجی نصب Outline به شکل JSON است
        if (str_starts_with($url, '{')) {
            $json = json_decode($url, true);
            $url = is_array($json) ? (string) ($json['apiUrl'] ?? '') : '';
            $input['insecure_tls'] = true;
        }
        // لینک مدیریت Hiddify شناسه ادمین را در خود دارد: https://domain/proxy_path/uuid/
        if (preg_match('#^(.+?/[^/]+)/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(/.*)?$#i', $url, $m)) {
            $url = $m[1];
            $input['api_key'] = ($input['api_key'] ?? '') ?: $m[2];
        }
        $input['url'] = $url;

        return $input;
    }

    /**
     * اگر http یا https نوشته نشده باشد هر دو امتحان می‌شود؛ مسیرهای اضافه مثل /login و /dashboard هم حذف می‌شود.
     *
     * @return list<string>
     */
    private function candidateUrls(string $url): array
    {
        $url = preg_replace('#/(login|dashboard|panel|admin)(/.*)?$#i', '', rtrim(trim($url), '/')) ?? '';
        if ($url === '') {
            return [];
        }
        $schemes = preg_match('#^(https?)://(.+)$#i', $url, $m) ? [strtolower($m[1])] : ['https', 'http'];
        $rest = $m[2] ?? $url;
        if (! preg_match('#^[A-Za-z0-9.\-\[\]:]+(/.*)?$#', $rest)) {
            return [];
        }
        $host = explode('/', $rest)[0];
        $out = [];
        foreach ($schemes as $scheme) {
            $out[] = "{$scheme}://{$rest}";
            if ($rest !== $host) {
                $out[] = "{$scheme}://{$host}";
            }
        }
        // http نوشته‌شده ممکن است در واقع https باشد
        if ($schemes === ['http']) {
            $out[] = "https://{$rest}";
        }

        return array_slice($out, 0, 4);
    }

    /**
     * همه مسیرهای همه درایورها یک‌جا و موازی بررسی می‌شوند.
     *
     * @return array{0:ProbeResults,1:?PanelException,2:bool}
     */
    private function probe(string $url, bool $insecure): array
    {
        $paths = [];
        foreach ($this->registry->all() as $class) {
            $paths = [...$paths, ...$class::probes()];
        }
        $paths = array_values(array_unique($paths));
        $headers = ['Accept' => 'application/json, text/html;q=0.5'];
        $request = function (bool $verify) use ($url, $paths, &$headers): array {
            return Http::pool(fn (Pool $pool): array => array_map(
                fn (string $path) => $pool->as($path)->connectTimeout(5)->timeout(9)->withOptions(['verify' => $verify, 'allow_redirects' => false])->withHeaders($headers)->get($url.'/'.ltrim($path, '/')),
                $paths
            ));
        };
        $responses = $request(! $insecure);
        $errors = array_filter($responses, fn ($r): bool => $r instanceof Throwable);
        $tlsIssue = $insecure;
        if (! $insecure && $errors !== [] && count($errors) === count($responses) && PanelException::connection(reset($errors))->kind === 'tls') {
            $responses = $request(false);
            $errors = array_filter($responses, fn ($r): bool => $r instanceof Throwable);
            $tlsIssue = true;
        }
        if ($errors !== [] && count($errors) === count($responses) && preg_match('/cURL error (52|56)/', reset($errors)->getMessage()) === 1) {
            // Remnawave بدون پروکسی HTTPS اتصال را بی‌جواب می‌بندد؛ وقتی ربات روی همان سرور است، آدرس مستقیم هم باید کار کند
            $headers += ['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Proto' => 'https'];
            $again = $request(! $tlsIssue);
            $responses = array_filter($again, fn ($r): bool => $r instanceof Response) !== [] ? $again : $responses;
            $errors = array_filter($responses, fn ($r): bool => $r instanceof Throwable);
        }
        $error = $errors !== [] ? PanelException::connection(reset($errors)) : null;

        return [new ProbeResults(array_map(fn ($r): ?Response => $r instanceof Response ? $r : null, $responses)), $error, $tlsIssue];
    }

    /**
     * @param  list<array<string,mixed>>  $ranked
     * @return list<array<string,mixed>>
     */
    private function uniqueCandidates(array $ranked): array
    {
        $seen = [];
        foreach ($ranked as $candidate) {
            $seen[$candidate['driver'].'|'.$candidate['url']] ??= $candidate;
        }

        return array_slice(array_values($seen), 0, 4);
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @param  array<string,mixed>  $input
     */
    private function makeServer(array $candidate, array $input): Server
    {
        $keys = ['api_key', 'username', 'password', 'ssh_host', 'ssh_port', 'ssh_user', 'ssh_password', 'ssh_key'];

        return new Server([
            'driver' => $candidate['driver'], 'base_url' => $candidate['url'], 'options' => ['insecure_tls' => (bool) ($candidate['insecure'] ?? false)],
            'credentials' => array_filter(array_intersect_key($input, array_flip($keys)), fn ($v): bool => $v !== null && $v !== ''),
        ]);
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @param  list<array<string,mixed>>  $ranked
     * @return array<string,mixed>
     */
    private function inspect(Server $server, array $candidate, array $ranked): array
    {
        $driver = $this->registry->for($server);
        $started = microtime(true);
        $driver->authenticate();
        $ping = (int) round((microtime(true) - $started) * 1000);
        $stats = $this->quiet(fn (): array => $driver->stats());
        $structure = $this->quiet(fn (): array => $driver->structure());

        return [
            'ok' => true, 'driver' => $candidate['driver'], 'label' => $candidate['label'], 'color' => $candidate['color'], 'confidence' => $candidate['score'], 'url' => $candidate['url'],
            'version' => $stats['version'] ?? null, 'users' => $stats['users'] ?? null, 'online' => $stats['online'] ?? null, 'ping' => $ping,
            'capabilities' => $driver->capabilities(), 'labels' => Driver::CAPABILITIES, 'structure' => $structure,
            'warnings' => $this->warnings((string) $candidate['url'], (bool) ($candidate['insecure'] ?? false)),
            'alternatives' => $this->alternatives($ranked, $candidate['driver']), 'insecure_tls' => (bool) $server->option('insecure_tls'),
        ];
    }

    /** @return list<string> */
    private function warnings(string $url, bool $insecure): array
    {
        $local = in_array((string) parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost', '::1'], true);

        return match (true) {
            str_starts_with($url, 'https://') && $insecure => ['گواهی SSL این پنل Self-Signed است. اتصال رمزنگاری می‌شود ولی هویت سرور تأیید نمی‌شود.'],
            str_starts_with($url, 'http://') && ! $local => ['این پنل بدون SSL باز شد؛ رمز پنل و کانفیگ‌ها در مسیر رمزنگاری نمی‌شوند. اگر پنل SSL دارد، آدرس https آن را وارد کنید.'],
            default => [],
        };
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function connectSsh(array $input, string $forced): array
    {
        $ranked = [];
        $error = null;
        foreach ($this->registry->all() as $key => $class) {
            if (! is_subclass_of($class, SshDriver::class) || ($forced !== '' && $forced !== $key)) {
                continue;
            }
            $candidate = ['driver' => $key, 'label' => $class::label(), 'color' => $class::color(), 'score' => 100, 'url' => 'ssh://'.$input['ssh_host'], 'insecure' => false];
            try {
                $driver = $this->registry->for($this->makeServer($candidate, $input));
                if ($driver instanceof SshDriver && $driver->installed()) {
                    $ranked[] = $candidate;
                }
            } catch (PanelException $e) {
                $error ??= $e;
                if ($e->kind !== 'missing') {
                    break; // خطای ورود SSH برای همه درایورها یکی است
                }
            }
        }
        if ($ranked === []) {
            return $this->failure($error ?? new PanelException('missing', 'روی این سرور WireGuard، OpenVPN، ocserv یا سرویس شناخته‌شده دیگری پیدا نشد.', 'ابتدا سرویس VPN را روی سرور نصب کنید.'));
        }
        try {
            return $this->inspect($this->makeServer($ranked[0], $input), $ranked[0], $ranked);
        } catch (PanelException $e) {
            return $this->failure($e, $ranked);
        }
    }

    /**
     * @param  callable():array<string,mixed>  $callback
     * @return array<string,mixed>
     */
    private function quiet(callable $callback): array
    {
        try {
            return $callback();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<array<string,mixed>>  $ranked
     * @return list<array<string,mixed>>
     */
    private function alternatives(array $ranked, string $except): array
    {
        $out = [];
        foreach ($ranked as $row) {
            if ($row['driver'] !== $except) {
                $out[$row['driver']] ??= ['driver' => $row['driver'], 'label' => $row['label'], 'score' => $row['score']];
            }
        }

        return array_slice(array_values($out), 0, 3);
    }

    /**
     * @param  list<array<string,mixed>>  $ranked
     * @return array<string,mixed>
     */
    private function failure(?PanelException $e, array $ranked = []): array
    {
        return ['ok' => false, 'kind' => $e->kind ?? 'unknown', 'message' => $e?->getMessage() ?? 'اتصال ناموفق بود.', 'hint' => $e->hint ?? '', 'alternatives' => $this->alternatives($ranked, '')];
    }
}
