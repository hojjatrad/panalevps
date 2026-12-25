<?php

declare(strict_types=1);

namespace Modules\PanelXui;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use App\Vpn\Support\LinkBuilder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** پایه مشترک خانواده X-UI که کاربر را داخل Inbound نگه می‌دارند (addClient و updateClient). */
abstract class XuiDriver extends Driver
{
    /** کاربر خاموشی که فقط برای خالی نشدن Inbound نگه داشته می‌شود و در هیچ فهرستی نمی‌آید. */
    private const PLACEHOLDER = 'pv-empty-';

    /** پروتکل‌هایی که چند کاربر جدا دارند؛ روی بقیه (http، tunnel و …) نمی‌شود سرویس فروخت. */
    private const MULTI_USER = ['vless', 'vmess', 'trojan', 'shadowsocks', 'hysteria', 'hysteria2', 'tuic'];

    /** پیشوند مسیرهای Inbound، مثل panel/api/inbounds */
    abstract protected function inboundsPath(): string;

    abstract protected function listPath(): string;

    abstract protected function settingsPath(): string;

    abstract protected function statusPath(): string;

    public static function optionFields(): array
    {
        return [
            Field::text('sub_base', 'آدرس Subscription پنل')->ltr()->placeholder('https://sub.example.com:2096/sub/')->help('اگر خالی باشد از تنظیمات پنل خوانده می‌شود.'),
            Field::text('host', 'آدرس سرور داخل کانفیگ')->ltr()->help('اگر خالی باشد، دامنه خود پنل استفاده می‌شود.'),
            Field::select('flow', 'Flow برای VLESS', ['' => 'بدون Flow', 'xtls-rprx-vision' => 'xtls-rprx-vision'])->default(''),
        ];
    }

    public function authenticate(): void
    {
        $this->forgetSession();
        $this->api('GET', $this->listPath());
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => true, 'subscription' => $this->subBase() !== '', 'links' => true, 'revoke' => true, 'device_limit' => true, 'on_hold' => true];
    }

    public function structure(): array
    {
        $inbounds = [];
        foreach ($this->inbounds() as $in) {
            $inbounds[] = ['id' => (int) $in['id'], 'name' => ($in['remark'] ?? '') ?: 'inbound-'.$in['id'], 'protocol' => $in['protocol'], 'port' => (int) $in['port'], 'enabled' => (bool) ($in['enable'] ?? true), 'clients' => count($this->clients($in))];
        }

        return ['inbounds' => $inbounds, 'label' => 'Inbound'];
    }

    public static function inboundPresets(): array
    {
        return ['vless_reality' => 'VLESS + Reality (بدون دامنه، پیشنهادی)', 'vless_ws' => 'VLESS + WebSocket (برای CDN)', 'vmess_ws' => 'VMess + WebSocket (برای CDN)', 'trojan_tls' => 'Trojan + TLS (با گواهی دامنه)', 'shadowsocks' => 'Shadowsocks 2022'];
    }

    /** کمترین نسخه Xray برای هر الگو؛ با نسخه قدیمی‌تر، Xray اصلاً بالا نمی‌آید و همه کاربران آن سرور قطع می‌شوند. */
    private const NEEDS_XRAY = ['vless_reality' => '1.8.0', 'shadowsocks' => '1.6.0'];

    private function assertXray(string $preset): void
    {
        $needed = self::NEEDS_XRAY[$preset] ?? null;
        $status = $needed !== null ? (array) ($this->quietApi('GET', $this->statusPath()) ?? $this->quietApi('POST', $this->statusPath())) : [];
        $installed = ltrim((string) ($status['xray']['version'] ?? ''), 'v');
        if ($needed !== null && preg_match('/^\d+\.\d+/', $installed) === 1 && version_compare($installed, $needed, '<')) {
            throw new PanelException('unsupported', "Xray این پنل نسخه {$installed} است و این الگو به نسخه {$needed} یا بالاتر نیاز دارد.", 'اول Xray را در خود پنل به‌روز کنید یا الگوی WebSocket را انتخاب کنید.');
        }
    }

    public function createInbound(array $input): string
    {
        $this->assertXray((string) ($input['preset'] ?? 'vless_reality'));
        $used = array_map(fn (array $i): int => (int) ($i['port'] ?? 0), $this->inbounds());
        $port = (int) ($input['port'] ?? 0);
        if ($port > 0 && in_array($port, $used, true)) {
            throw new PanelException('conflict', "پورت {$port} روی این پنل قبلاً استفاده شده است.", 'پورت دیگری بنویسید یا خالی بگذارید تا خودکار انتخاب شود.');
        }
        while ($port < 1 || in_array($port, $used, true)) {
            $port = random_int(20000, 60000);
        }
        $body = InboundTemplate::make((string) ($input['preset'] ?? 'vless_reality'), $input);
        $created = $this->api('POST', $this->inboundsPath().'/add', ['up' => 0, 'down' => 0, 'total' => 0, 'enable' => true, 'expiryTime' => 0, 'listen' => '', 'remark' => trim((string) ($input['name'] ?? '')) ?: 'inbound-'.$port, 'port' => $port, ...array_map(fn (mixed $v): mixed => is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : $v, $body)]);
        $id = is_array($created) ? (int) ($created['id'] ?? $created['Id'] ?? 0) : 0;

        return (string) ($id ?: collect($this->inbounds())->firstWhere('port', $port)['id'] ?? throw new PanelException('rejected', 'پنل اینباند را نساخت.'));
    }

    public function switchInbound(string $id, bool $on): void
    {
        try {
            $this->api('POST', $this->inboundsPath().'/setEnable/'.$id, ['enable' => $on]);
        } catch (PanelException $e) {
            if ($e->kind !== 'not_found') {
                throw $e;
            }
            // نسخه‌هایی که این مسیر را ندارند، همه اینباند را با وضعیت تازه می‌گیرند
            $inbound = collect($this->inbounds())->first(fn (array $i): bool => (string) $i['id'] === $id) ?? throw PanelException::notFound('Inbound');
            $this->api('POST', $this->inboundsPath().'/update/'.$id, [...array_diff_key($inbound, ['clientStats' => 1]), 'enable' => $on]);
        }
    }

    public function deleteInbound(string $id): void
    {
        $this->api('POST', $this->inboundsPath().'/del/'.$id);
    }

    public function stats(): array
    {
        $status = (array) $this->api('GET', $this->statusPath());

        return ['version' => $status['panelVersion'] ?? $this->pageVersion() ?? (isset($status['xray']['version']) ? 'Xray '.$status['xray']['version'] : null), 'users' => $this->countUsers(), 'online' => count((array) $this->quietApi('POST', $this->inboundsPath().'/onlines'))];
    }

    /** یک کاربر ممکن است به چند Inbound وصل باشد؛ فقط ایمیل‌های یکتا شمرده می‌شوند. */
    protected function countUsers(): int
    {
        $emails = [];
        foreach ($this->inbounds() as $inbound) {
            foreach ($this->clients($inbound) as $client) {
                $emails[(string) $client['email']] = true;
            }
        }

        return count($emails);
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $inbound = $this->pickInbound($spec);
        $client = $this->clientPayload($spec, $inbound, $spec->keep);
        $this->api('POST', $this->inboundsPath().'/addClient', ['id' => (int) $inbound['id'], 'settings' => json_encode(['clients' => [$client]])]);

        return $this->toUser($client, $inbound, null);
    }

    public function getUser(string $id): PanelUser
    {
        [$inbound, $client, $traffic] = $this->locate($id);

        return $this->toUser($client, $inbound, $traffic);
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        [$inbound, $client, $traffic] = $this->locate($id);
        $key = $this->clientKey($inbound, $client);
        $client = [...$client, 'totalGB' => $spec->volumeBytes, 'expiryTime' => $this->expiry($spec), 'enable' => $spec->enabled, 'limitIp' => $spec->deviceLimit];
        $this->saveClient($inbound, $key, $client);

        return $this->toUser($client, $inbound, $traffic);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        [$inbound, $client] = $this->locate($id);
        $this->saveClient($inbound, $this->clientKey($inbound, $client), [...$client, 'enable' => $enabled]);
    }

    public function deleteUser(string $id): void
    {
        [$inbound, $client] = $this->locate($id);
        $path = $this->inboundsPath()."/{$inbound['id']}/delClient/".rawurlencode($this->clientKey($inbound, $client));
        try {
            $this->api('POST', $path);
        } catch (PanelException $e) {
            if (! str_contains(strtolower($e->getMessage()), 'no client remained')) {
                throw $e;
            }
            // این پنل‌ها آخرین کاربر یک Inbound را حذف نمی‌کنند؛ یک کاربر خاموش جای او می‌نشیند و حذف تکرار می‌شود
            $spec = new UserSpec(self::PLACEHOLDER.$inbound['id'], enabled: false);
            $this->api('POST', $this->inboundsPath().'/addClient', ['id' => (int) $inbound['id'], 'settings' => json_encode(['clients' => [$this->clientPayload($spec, $inbound)]])]);
            $this->api('POST', $path);
        }
    }

    public function resetUsage(string $id): void
    {
        [$inbound] = $this->locate($id);
        $this->api('POST', $this->inboundsPath()."/{$inbound['id']}/resetClientTraffic/".rawurlencode($id));
    }

    public function revoke(string $id): PanelUser
    {
        [$inbound, $client, $traffic] = $this->locate($id);
        $key = $this->clientKey($inbound, $client);
        $client = [...$client, ...$this->secrets($inbound, []), 'subId' => Str::lower(Str::random(16))];
        $this->saveClient($inbound, $key, $client);

        return $this->toUser($client, $inbound, $traffic);
    }

    public function listUsers(): iterable
    {
        $seen = [];
        foreach ($this->inbounds() as $inbound) {
            $stats = collect((array) ($inbound['clientStats'] ?? []))->keyBy('email');
            foreach ($this->clients($inbound) as $client) {
                if (isset($seen[$client['email']])) {
                    continue;
                }
                $seen[$client['email']] = true;
                yield $this->toUser($client, $inbound, $stats[$client['email']] ?? null, false);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    protected function inbounds(): array
    {
        return array_values((array) $this->api('GET', $this->listPath()));
    }

    /** @param array<string,mixed> $data */
    protected function api(string $method, string $path, array $data = []): mixed
    {
        $response = $this->send($this->authorized(), $method, $path, $data);
        if ($this->credential('api_key') === '' && in_array($response->status(), [401, 403, 307, 302], true)) {
            $this->forgetSession(); // نشست پنل منقضی شده؛ یک بار دوباره وارد می‌شویم
            $response = $this->send($this->authorized(), $method, $path, $data);
        }

        return $this->unwrap($response);
    }

    /** @param array<string,mixed> $data */
    protected function quietApi(string $method, string $path, array $data = []): mixed
    {
        try {
            return $this->api($method, $path, $data);
        } catch (PanelException) {
            return null;
        }
    }

    protected function unwrap(Response $response): mixed
    {
        $this->ensureOk($response);
        $json = $response->json();
        if (! is_array($json) || ! array_key_exists('success', $json)) {
            throw new PanelException('not_found', 'پاسخ پنل X-UI معتبر نیست.', 'مسیر مخفی پنل (webBasePath) را کامل وارد کنید.');
        }
        if ($json['success'] !== true) {
            $message = (string) ($json['msg'] ?? '');
            $lower = strtolower($message);
            throw match (true) {
                str_contains($lower, 'not found') => PanelException::notFound(),
                str_contains($lower, 'duplicate') || str_contains($lower, 'already in use') || str_contains($lower, 'already exist') => new PanelException('conflict', 'این نام کاربری از قبل روی پنل وجود دارد.'),
                default => new PanelException('rejected', 'پنل درخواست را رد کرد: '.mb_substr($message, 0, 200)),
            };
        }

        return $json['obj'] ?? null;
    }

    protected function authorized(): PendingRequest
    {
        $request = $this->http()->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        if ($this->credential('api_key') !== '') {
            return $request->withToken($this->credential('api_key'));
        }
        /** @var array{cookies:array<string,string>,csrf:string} $session */
        $session = $this->session(fn (): array => $this->login());

        return $request->withHeaders(array_filter(['Cookie' => $this->cookieHeader($session['cookies']), 'X-CSRF-Token' => $session['csrf']]));
    }

    /** @return array{cookies:array<string,string>,csrf:string} */
    private function login(): array
    {
        if ($this->credential('username') === '') {
            throw PanelException::auth('نام کاربری وارد نشده است');
        }
        // نسخه‌های جدید پیش از ورود توکن CSRF می‌خواهند؛ نسخه‌های قدیمی این مسیر را ندارند
        $first = $this->send($this->http()->withHeaders(['X-Requested-With' => 'XMLHttpRequest']), 'GET', 'csrf-token');
        $cookies = $this->cookies($first);
        $csrf = $first->successful() ? (string) ($first->json('obj') ?? '') : '';
        $response = $this->send($this->http()->asForm()->withHeaders(array_filter(['X-Requested-With' => 'XMLHttpRequest', 'Cookie' => $this->cookieHeader($cookies), 'X-CSRF-Token' => $csrf])), 'POST', 'login', ['username' => $this->credential('username'), 'password' => $this->credential('password')]);
        if ($response->status() === 404) {
            throw PanelException::response(404, '');
        }
        if ($response->json('success') !== true) {
            throw PanelException::auth(mb_substr((string) $response->json('msg'), 0, 100));
        }
        $cookies = [...$cookies, ...$this->cookies($response)];
        if ($csrf !== '') {
            $again = $this->send($this->http()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Cookie' => $this->cookieHeader($cookies)]), 'GET', 'csrf-token');
            $csrf = (string) ($again->json('obj') ?? $csrf);
            $cookies = [...$cookies, ...$this->cookies($again)];
        }

        return ['cookies' => $cookies, 'csrf' => $csrf];
    }

    /** @return array<string,string> */
    private function cookies(Response $response): array
    {
        $out = [];
        foreach ($response->cookies()->toArray() as $cookie) {
            $out[(string) $cookie['Name']] = (string) $cookie['Value'];
        }

        return $out;
    }

    /** @param array<string,string> $cookies */
    private function cookieHeader(array $cookies): string
    {
        return implode('; ', array_map(fn (string $k, string $v): string => "{$k}={$v}", array_keys($cookies), $cookies));
    }

    /** @return array<string,mixed> */
    protected function pickInbound(UserSpec $spec): array
    {
        $wanted = (int) ($spec->inbounds[0] ?? 0);
        foreach ($this->inbounds() as $inbound) {
            // بدون انتخاب مدیر، اولین اینباند روشنی برداشته می‌شود که اصلاً کاربر می‌پذیرد
            if ($wanted === 0 ? ($inbound['enable'] ?? true) && in_array($inbound['protocol'] ?? '', self::MULTI_USER, true) : (int) $inbound['id'] === $wanted) {
                return $inbound;
            }
        }
        throw PanelException::notFound('Inbound');
    }

    /**
     * @param  array<string,mixed>  $inbound
     * @return list<array<string,mixed>>
     */
    protected function clients(array $inbound): array
    {
        $settings = is_array($inbound['settings'] ?? null) ? $inbound['settings'] : (array) json_decode((string) ($inbound['settings'] ?? ''), true);

        return array_values(array_filter((array) ($settings['clients'] ?? []), fn (mixed $c): bool => is_array($c) && ! str_starts_with((string) ($c['email'] ?? ''), self::PLACEHOLDER)));
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>|null} */
    protected function locate(string $email): array
    {
        foreach ($this->inbounds() as $inbound) {
            foreach ($this->clients($inbound) as $client) {
                if (($client['email'] ?? '') === $email) {
                    return [$inbound, $client, collect((array) ($inbound['clientStats'] ?? []))->firstWhere('email', $email)];
                }
            }
        }
        throw PanelException::notFound();
    }

    /**
     * @param  array<string,mixed>  $inbound
     * @param  array<string,mixed>  $client
     */
    protected function clientKey(array $inbound, array $client): string
    {
        return (string) match ($inbound['protocol']) {
            'trojan' => $client['password'] ?? '', 'shadowsocks' => $client['email'], 'hysteria', 'hysteria2' => $client['auth'] ?? '', default => $client['id'] ?? '',
        };
    }

    /**
     * @param  array<string,mixed>  $inbound
     * @param  array<string,mixed>  $client
     */
    protected function saveClient(array $inbound, string $key, array $client): void
    {
        $this->api('POST', $this->inboundsPath().'/updateClient/'.rawurlencode($key), ['id' => (int) $inbound['id'], 'settings' => json_encode(['clients' => [$client]])]);
    }

    /** زمان منفی یعنی شمارش از اولین اتصال شروع شود. */
    protected function expiry(UserSpec $spec): int
    {
        if ($spec->onHold && $spec->days > 0) {
            return -$spec->days * 86_400_000;
        }

        return $spec->expiresAt !== null ? $spec->expiresAt->getTimestamp() * 1000 : 0;
    }

    /**
     * @param  array<string,mixed>  $inbound
     * @param  array<string,mixed>  $keep
     * @return array<string,mixed>
     */
    protected function clientPayload(UserSpec $spec, array $inbound, array $keep = []): array
    {
        return [
            ...$this->secrets($inbound, $keep), 'email' => $spec->username, 'flow' => $inbound['protocol'] === 'vless' ? ($spec->flow ?: (string) $this->server->option('flow', '')) : '', 'limitIp' => $spec->deviceLimit,
            'totalGB' => $spec->volumeBytes, // با وجود نام این فیلد، واحد آن در همه نسخه‌ها بایت است
            'expiryTime' => $this->expiry($spec), 'enable' => $spec->enabled, 'tgId' => '', 'subId' => (string) ($keep['subId'] ?? Str::lower(Str::random(16))), 'reset' => 0,
        ];
    }

    /**
     * @param  array<string,mixed>  $inbound
     * @param  array<string,mixed>  $keep
     * @return array<string,mixed>
     */
    protected function secrets(array $inbound, array $keep): array
    {
        $settings = is_array($inbound['settings'] ?? null) ? $inbound['settings'] : (array) json_decode((string) ($inbound['settings'] ?? ''), true);
        $method = (string) ($settings['method'] ?? '');

        return match ($inbound['protocol']) {
            'trojan' => ['password' => (string) ($keep['password'] ?? Str::random(20))],
            'shadowsocks' => ['password' => $this->shadowsocksKey($method, (string) ($keep['password'] ?? '')), 'method' => str_starts_with($method, '2022-') ? '' : $method],
            'hysteria', 'hysteria2' => ['auth' => (string) ($keep['auth'] ?? Str::random(20))],
            default => ['id' => (string) ($keep['id'] ?? Str::uuid())],
        };
    }

    /** کلید روش‌های 2022 باید طول دقیق داشته باشد؛ کلید قبلی فقط اگر با روش این Inbound بخواند نگه داشته می‌شود. */
    protected function shadowsocksKey(string $method, string $previous = ''): string
    {
        $bytes = str_contains($method, '128') ? 16 : 32;
        if ($previous !== '' && (! str_starts_with($method, '2022-') || strlen((string) base64_decode($previous, true)) === $bytes)) {
            return $previous;
        }

        return base64_encode(random_bytes($bytes));
    }

    /** نسخه خود پنل از آدرس فایل‌های صفحه ورود خوانده می‌شود؛ نسخه‌های قدیمی آن را در API ندارند. */
    protected function pageVersion(): ?string
    {
        $page = $this->send($this->http(), 'GET', '');

        return preg_match('/\.(?:css|js)\?v?(\d+\.\d+(?:\.\d+)?)/', $page->body(), $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  array<string,mixed>  $client
     * @param  array<string,mixed>  $inbound
     * @param  array<string,mixed>|null  $traffic
     */
    protected function toUser(array $client, array $inbound, ?array $traffic, bool $withLinks = true): PanelUser
    {
        $used = (int) ($traffic['up'] ?? 0) + (int) ($traffic['down'] ?? 0);
        $total = (int) ($client['totalGB'] ?? 0);
        $expiry = (int) ($client['expiryTime'] ?? 0);
        $link = $withLinks ? LinkBuilder::xray($inbound, $client, $this->host(), (string) (($inbound['remark'] ?? '') ?: 'VPN').'-'.$client['email']) : null;

        return new PanelUser(
            id: (string) $client['email'], username: (string) $client['email'], status: $this->status((bool) ($client['enable'] ?? true), $used, $total, $expiry), usedBytes: $used, volumeBytes: $total, expiresAt: self::time($expiry),
            subscriptionUrl: $withLinks ? $this->subUrl((string) ($client['subId'] ?? '')) : null, links: array_values(array_filter([$link])),
            onlineAt: self::time($traffic['lastOnline'] ?? null), meta: ['keep' => array_intersect_key($client, array_flip(['id', 'password', 'auth', 'subId'])), 'inbounds' => [(int) $inbound['id']]],
        );
    }

    protected function status(bool $enabled, int $used, int $total, int $expiryMs): string
    {
        return match (true) {
            $total > 0 && $used >= $total => 'limited',
            $expiryMs > 0 && $expiryMs < now()->getTimestampMs() => 'expired',
            ! $enabled => 'disabled',
            $expiryMs < 0 => 'on_hold',
            default => 'active',
        };
    }

    protected function host(): string
    {
        return (string) ($this->server->option('host') ?: parse_url($this->base(), PHP_URL_HOST));
    }

    protected function subUrl(string $subId): ?string
    {
        return $subId !== '' && $this->subBase() !== '' ? rtrim($this->subBase(), '/').'/'.$subId : null;
    }

    protected function subBase(): string
    {
        $configured = (string) ($this->server->option('sub_base') ?? '');
        if ($configured !== '') {
            return $configured;
        }
        $key = 'xui-sub:'.sha1($this->base());
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        $settings = $this->quietApi('POST', $this->settingsPath());
        $base = is_array($settings) && ($settings['subEnable'] ?? true) ? (string) ($settings['subURI'] ?? '') : '';
        // پاسخ ناموفق فقط کوتاه کش می‌شود تا با روشن شدن Subscription در پنل، لینک‌ها زود درست شوند
        Cache::put($key, $base, $base !== '' ? 600 : 30);

        return $base;
    }
}
