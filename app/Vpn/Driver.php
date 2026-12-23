<?php

declare(strict_types=1);

namespace App\Vpn;

use App\Models\Server;
use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use stdClass;

/** قرارداد مشترک همه پنل‌ها. افزودن پنل جدید یعنی یک ماژول با یک کلاس از این نوع. */
abstract class Driver
{
    public const CAPABILITIES = [
        'read' => 'خواندن کاربر', 'list' => 'لیست کاربران', 'create' => 'ساخت کاربر', 'update' => 'تمدید و تغییر حجم', 'toggle' => 'فعال و غیرفعال کردن', 'delete' => 'حذف کاربر', 'usage' => 'دریافت مصرف',
        'reset' => 'صفر کردن مصرف', 'subscription' => 'لینک اشتراک', 'links' => 'کانفیگ تکی', 'revoke' => 'تعویض لینک', 'device_limit' => 'محدودیت اتصال همزمان', 'on_hold' => 'شروع از اولین اتصال',
    ];

    final public function __construct(protected readonly Server $server) {}

    abstract public static function key(): string;

    abstract public static function label(): string;

    public static function color(): string
    {
        return '#0ea5e9';
    }

    /**
     * راه‌های اتصال این پنل: api_key، password، url یا ssh.
     *
     * @return list<string>
     */
    public static function authMethods(): array
    {
        return ['password'];
    }

    /**
     * تنظیمات اختصاصی این پنل در فرم سرور.
     *
     * @return list<Field>
     */
    public static function optionFields(): array
    {
        return [];
    }

    /**
     * مسیرهای فقط‌خواندنی برای تشخیص نوع پنل.
     *
     * @return list<string>
     */
    public static function probes(): array
    {
        return [];
    }

    /** امتیاز ۰ تا ۱۰۰ بر اساس پاسخ مسیرهای probes. */
    public static function fingerprint(ProbeResults $probes): int
    {
        return 0;
    }

    /** ورود واقعی؛ در صورت شکست PanelException پرتاب می‌کند. */
    abstract public function authenticate(): void;

    /** @return array<string,bool> */
    abstract public function capabilities(): array;

    /** آیا خود پنل پس از پایان حجم یا زمان کاربر را قطع می‌کند؟ اگر نه، ربات این کار را انجام می‌دهد. */
    public function enforcesLimits(): bool
    {
        return true;
    }

    /** @return array{inbounds?:list<array<string,mixed>>,nodes?:list<array<string,mixed>>,label?:string} */
    public function structure(): array
    {
        return ['inbounds' => []];
    }

    /**
     * الگوهای آماده ساخت Inbound از راه API پنل؛ خالی یعنی این پنل چنین چیزی ندارد.
     *
     * @return array<string,string>
     */
    public static function inboundPresets(): array
    {
        return [];
    }

    /**
     * @param  array<string,mixed>  $input  preset، name، port، sni، path، host، cert و key
     * @return string شناسه روی پنل
     */
    public function createInbound(array $input): string
    {
        throw PanelException::unsupported('ساخت Inbound');
    }

    public function switchInbound(string $id, bool $on): void
    {
        throw PanelException::unsupported('روشن و خاموش کردن Inbound');
    }

    public function deleteInbound(string $id): void
    {
        throw PanelException::unsupported('حذف Inbound');
    }

    /** @return array{version?:?string,users?:?int,online?:?int} */
    public function stats(): array
    {
        return [];
    }

    abstract public function createUser(UserSpec $spec): PanelUser;

    abstract public function getUser(string $id): PanelUser;

    /** حجم، انقضا، محدودیت و وضعیت را مطابق spec تنظیم می‌کند. */
    abstract public function updateUser(string $id, UserSpec $spec): PanelUser;

    abstract public function setEnabled(string $id, bool $enabled): void;

    abstract public function deleteUser(string $id): void;

    public function resetUsage(string $id): void
    {
        throw PanelException::unsupported('صفر کردن مصرف');
    }

    public function revoke(string $id): PanelUser
    {
        throw PanelException::unsupported('تعویض لینک');
    }

    /** @return iterable<PanelUser> */
    public function listUsers(): iterable
    {
        throw PanelException::unsupported('لیست کاربران');
    }

    protected function credential(string $key, string $default = ''): string
    {
        return trim((string) ($this->server->credentials[$key] ?? $default));
    }

    protected function base(): string
    {
        return rtrim((string) $this->server->base_url, '/');
    }

    protected function http(): PendingRequest
    {
        $request = Http::baseUrl($this->base().'/')->connectTimeout(6)->timeout(20)->acceptJson();

        // گواهی Self-Signed فقط وقتی پذیرفته می‌شود که مدیر آن را آگاهانه تأیید کرده باشد
        return $this->server->option('insecure_tls') ? $request->withoutVerifying() : $request;
    }

    /**
     * درخواست با ترجمه خطای شبکه به پیام قابل فهم.
     *
     * @param  array<string,mixed>  $data
     */
    protected function send(PendingRequest $request, string $method, string $path, array $data = []): Response
    {
        try {
            return match (strtoupper($method)) {
                'GET' => $request->get($path, $data === [] ? null : $data),
                'DELETE' => $request->delete($path, $data),
                'PUT' => $request->put($path, $data === [] ? new stdClass : $data),
                'PATCH' => $request->patch($path, $data === [] ? new stdClass : $data),
                default => $request->post($path, $data === [] ? new stdClass : $data),
            };
        } catch (ConnectionException $e) {
            throw PanelException::connection($e);
        }
    }

    protected function ensureOk(Response $response): Response
    {
        if (! $response->successful()) {
            throw PanelException::response($response->status(), $response->body());
        }

        return $response;
    }

    /** توکن یا کوکی ورود را کش می‌کند؛ کلید به مشخصات ورود وابسته است تا با تغییر رمز بی‌اعتبار شود. */
    protected function session(Closure $login, int $ttl = 1800): mixed
    {
        $known = Cache::get($this->sessionKey());
        if ($known === null) {
            $known = $login();
            Cache::put($this->sessionKey(), $known, $ttl);
        }

        return $known;
    }

    protected function forgetSession(): void
    {
        Cache::forget($this->sessionKey());
    }

    private function sessionKey(): string
    {
        return 'panel-session:'.hash('sha256', static::key().$this->base().json_encode($this->server->credentials));
    }

    protected static function time(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (is_numeric($value)) {
            $value = (int) $value;

            return $value <= 0 ? null : CarbonImmutable::createFromTimestampUTC($value > 9_999_999_999 ? intdiv($value, 1000) : $value);
        }
        $time = CarbonImmutable::parse((string) $value, 'UTC')->utc();

        return $time->year < 2000 || $time->year >= 2099 ? null : $time;
    }

    /** لینک اشتراک نسبی را به آدرس کامل تبدیل می‌کند. */
    protected function absolute(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (preg_match('#^https?://#', $url)) {
            return $url;
        }
        $origin = (string) ($this->server->sub_domain ?: preg_replace('#^(https?://[^/]+).*$#', '$1', $this->base()));

        return rtrim($origin, '/').'/'.ltrim($url, '/');
    }
}
