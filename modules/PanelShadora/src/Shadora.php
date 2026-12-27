<?php

declare(strict_types=1);

namespace Modules\PanelShadora;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * SHADORA (Seller External API v1.2.0).
 *
 * حجم و مدت کاربر از «پلن» فروشنده خوانده می‌شود، پس هر پلن فروشنده به‌عنوان Inbound دیده می‌شود
 * و محصول ربات با انتخاب آن پلن، کاربر را می‌سازد. تمدید روی همان پلن با افزودن روز انجام می‌شود.
 * تغییر مستقیم حجم روی این پنل ممکن نیست؛ ربات آن را نادیده می‌گیرد و در گزارش یادآوری می‌شود.
 */
final class Shadora extends Driver
{
    private const GB = 1024 ** 3;

    /** آدرس پیش‌فرض Seller External API. آدرس پنل وب فقط برای ورود کاربر است و API روی آن جواب JSON نمی‌دهد. */
    public const API_BASE = 'https://seller-api.connectix.vip/externel/v1';

    /** حداکثر روزی که یک بار به extend-plan داده می‌شود (طبق مستندات API). */
    private const MAX_EXTEND_DAYS = 100;

    public static function key(): string
    {
        return 'shadora';
    }

    public static function label(): string
    {
        return 'SHADORA';
    }

    public static function color(): string
    {
        return '#7c3aed';
    }

    public static function authMethods(): array
    {
        return ['api_key'];
    }

    /** @return list<Field> */
    public static function optionFields(): array
    {
        return [Field::text('api_base', 'آدرس API فروشنده (فقط SHADORA)')->ltr()->default(self::API_BASE)->help('آدرس API، نه آدرس صفحه ورود. همین مقدار پیش‌فرض را نگه دارید.')];
    }

    /** آدرس API؛ اگر تنظیم نشده باشد، آدرس پیش‌فرض SHADORA استفاده می‌شود. */
    private function apiBase(): string
    {
        $base = trim((string) $this->server->option('api_base', ''));

        return rtrim($base !== '' ? $base : self::API_BASE, '/');
    }

    /** همه درخواست‌های API به آدرس API می‌روند؛ آدرس پنل وب فقط برای نمایش و ورود است. */
    protected function http(): PendingRequest
    {
        $request = Http::baseUrl($this->apiBase().'/')->connectTimeout(6)->timeout(20)->acceptJson();

        return $this->server->option('insecure_tls') ? $request->withoutVerifying() : $request;
    }

    public static function probes(): array
    {
        return ['seller/balance', 'clients/get-enabled-plans', 'plans/options'];
    }

    /** بدون توکن، هر سه مسیر اختصاصی این API باید 401 یا 403 بدهند. */
    public static function fingerprint(ProbeResults $probes): int
    {
        $locked = count(array_filter(self::probes(), fn (string $path): bool => in_array($probes->status($path), [401, 403], true)));

        return match ($locked) {
            3 => 95,
            2 => 60,
            default => 0,
        };
    }

    public function authenticate(): void
    {
        $this->api('GET', 'seller/balance');
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => true, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => true, 'reset' => false, 'subscription' => true, 'links' => false, 'revoke' => false, 'device_limit' => false, 'on_hold' => true];
    }

    public function enforcesLimits(): bool
    {
        return false;
    }

    /** @return array{label:string,inbounds:list<array<string,mixed>>} */
    public function structure(): array
    {
        return [
            'label' => 'پلن',
            'inbounds' => array_values(array_map(fn (array $plan): array => [
                'id' => (string) $plan['id'], 'name' => (string) ($plan['title'] ?? 'پلن'), 'protocol' => (string) ($plan['full_period_text'] ?? ''), 'port' => null, 'enabled' => true,
            ], $this->plans())),
        ];
    }

    public function stats(): array
    {
        $total = $this->api('GET', 'clients', ['page' => 1, 'recordPerPage' => 1])['total_clients'] ?? null;

        return ['version' => null, 'users' => is_numeric($total) ? (int) $total : null, 'online' => null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $plan = (string) ($spec->inbounds[0] ?? ($this->plans()[0]['id'] ?? ''));
        if ($plan === '') {
            throw new PanelException('missing', 'روی SHADORA پلن قابل فروشی پیدا نشد.', 'در پنل فروشنده یک پلن بسازید و گزینه نمایش در پنل را روشن کنید.');
        }
        $this->assertCanSell();
        // نام کاربری را خود پنل با پیشوند فروشنده می‌سازد؛ نام پیشنهادی ربات استفاده نمی‌شود
        $created = $this->api('POST', 'clients/store', [
            'password' => (string) ($spec->keep['password'] ?? Str::random(8)),
            'plan_id' => $plan,
            // فیلد بولی را فقط وقتی می‌فرستیم که true باشد؛ مقدار false در فرم multipart پذیرفته نمی‌شود (۴۲۲)
            ...($spec->onHold ? ['enable_plan_after_first_login' => '1'] : []),
            ...($spec->telegramId !== null ? ['telegram_id' => (string) $spec->telegramId] : []),
        ], true);
        $id = (string) ($created['client_id'] ?? '');
        if ($id === '') {
            throw new PanelException('response', 'SHADORA کاربر را ساخت اما شناسه‌ای برنگرداند.', 'کاربر را در پنل فروشنده بررسی کنید و دوباره امتحان کنید.');
        }
        if (! $spec->enabled) {
            $this->setEnabled($id, false);
        }

        return $this->getUser($id);
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser($this->client($id));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $client = $this->client($id);
        $plan = $this->activePlan($client);
        // فقط افزایش مدت پشتیبانی می‌شود؛ کاهش تاریخ انقضا روی این پنل ممکن نیست
        $current = self::time($plan['expire_date'] ?? null);
        if ($spec->expiresAt !== null && $current !== null && ! ($plan['is_in_queue'] ?? false)) {
            $days = (int) round(($spec->expiresAt->getTimestamp() - $current->getTimestamp()) / 86400);
            for ($left = $days; $left > 0; $left -= self::MAX_EXTEND_DAYS) {
                $this->api('POST', 'clients/extend-plan', ['id' => $id, 'client_plan_id' => (string) $plan['id'], 'extend_days' => min(self::MAX_EXTEND_DAYS, $left)]);
            }
        }
        if ((bool) ($client['is_active'] ?? true) !== $spec->enabled) {
            $this->setEnabled($id, $spec->enabled);
        }

        return $this->getUser($id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->api('POST', 'clients/update-is-active', ['id' => $id, 'is_active' => $enabled]);
    }

    public function deleteUser(string $id): void
    {
        $this->api('POST', 'clients/delete', ['id' => $id]);
    }

    public function listUsers(): iterable
    {
        for ($page = 1; ; $page++) {
            $result = (array) ($this->api('GET', 'clients', ['page' => $page, 'recordPerPage' => 100])['clients'] ?? []);
            foreach ((array) ($result['data'] ?? []) as $client) {
                if (is_array($client)) {
                    yield $this->toUser($client);
                }
            }
            if ($page >= (int) ($result['last_page'] ?? 1)) {
                return;
            }
        }
    }

    /** @return array<string,mixed> */
    private function client(string $id): array
    {
        $client = $this->api('GET', 'clients/show', ['id' => $id])['client'] ?? null;
        if (! is_array($client)) {
            throw PanelException::notFound();
        }

        return $client;
    }

    /**
     * @param  array<string,mixed>  $client
     * @return array<string,mixed>
     */
    private function activePlan(array $client): array
    {
        $plan = $client['active_plan'] ?? null;
        if (! is_array($plan)) {
            throw new PanelException('not_found', 'این کاربر روی SHADORA پلن فعال ندارد.', 'پلن را از پنل فروشنده اضافه کنید.');
        }

        return $plan;
    }

    /** @return list<array<string,mixed>> */
    private function plans(): array
    {
        return array_values(array_filter((array) ($this->api('GET', 'clients/get-enabled-plans')['plans'] ?? []), 'is_array'));
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function api(string $method, string $path, array $data = [], bool $form = false): array
    {
        $request = $this->http()->withToken($this->credential('api_key'));
        if ($form) {
            $request = $request->asMultipart();
        }

        $response = $this->send($request, $method, $path, $data);
        // ۴۰۳ روی این API یعنی توکن معتبر است ولی فروشنده اجازه این کار را ندارد (موجودی، فاکتور یا دسترسی)،
        // نه این‌که ورود ناموفق باشد. پیام خود پنل را هم نشان می‌دهیم.
        if ($response->status() === 403 && $path !== 'seller/balance') {
            $detail = trim((string) $response->json('message'));

            throw new PanelException('forbidden', 'SHADORA این کار را رد کرد (کد 403)'.($detail !== '' ? ': '.$detail : '').'.', 'وضعیت حساب فروشنده را در پنل SHADORA بررسی کنید: فاکتور پرداخت‌نشده، کمبود موجودی یا اعتبار، یا نبودن دسترسی لازم. این خطا به معنی رمز یا توکن اشتباه نیست.');
        }

        $this->ensureOk($response);
        // اگر در درخواست خواندن، پاسخ JSON نباشد (مثلاً صفحه HTML پنل وب)، نباید آن را «فهرست خالی» بخوانیم
        if ($method === 'GET' && trim($response->body()) !== '' && ! is_array($response->json())) {
            throw new PanelException('response', 'پاسخ SHADORA JSON نبود؛ آدرس API اشتباه است.', 'در تنظیمات سرور، «آدرس API فروشنده» را بررسی کنید. باید همین باشد: '.self::API_BASE.' و آدرس پنل وب را آنجا نگذارید.');
        }

        return (array) $response->json();
    }

    /** پیش از ساخت کاربر وضعیت مالی فروشنده را می‌خواند تا خطای قابل فهم بدهد، نه ۴۰۳ کلی. */
    private function assertCanSell(): void
    {
        $balance = $this->api('GET', 'seller/balance');
        if (($balance['is_blocked_by_unpaid_invoice'] ?? false) === true) {
            throw new PanelException('forbidden', 'حساب فروشنده در SHADORA به‌خاطر فاکتور پرداخت‌نشده مسدود است.', 'ابتدا فاکتور معوق را در پنل SHADORA پرداخت کنید.');
        }
        if (is_numeric($balance['available_credit'] ?? null) && (float) $balance['available_credit'] < 0) {
            throw new PanelException('forbidden', 'اعتبار فروشنده در SHADORA منفی است و پلن جدیدی ساخته نمی‌شود.', 'موجودی کیف پول فروشنده را در پنل SHADORA افزایش دهید.');
        }
    }

    /** @param array<string,mixed> $client */
    private function toUser(array $client): PanelUser
    {
        $plan = is_array($client['active_plan'] ?? null) ? $client['active_plan'] : [];
        // حجم و مصرف پلن بر حسب گیگابایت است؛ traffic_amount = null یعنی نامحدود (صفر در ربات)
        $volume = is_numeric($plan['traffic_amount'] ?? null) ? (int) round((float) $plan['traffic_amount'] * self::GB) : 0;
        $used = (int) round((float) ($plan['used_traffic'] ?? 0) * self::GB);
        $status = match (true) {
            ! ($client['is_active'] ?? true) => 'disabled',
            ($client['is_expired'] ?? false) || $plan === [] => 'expired',
            (bool) ($plan['is_in_queue'] ?? false) => 'on_hold',
            $volume > 0 && $used >= $volume => 'limited',
            default => 'active',
        };
        $password = (string) ($client['password'] ?? '');
        $link = $client['subscription_link'] ?? null;

        return new PanelUser(
            id: (string) $client['id'], username: (string) ($client['username'] ?? $client['id']), status: $status, usedBytes: $used, volumeBytes: $volume,
            expiresAt: self::time($plan['expire_date'] ?? $client['expire_date'] ?? null), subscriptionUrl: is_string($link) ? $this->absolute($link) : null,
            meta: ['keep' => $password !== '' ? ['password' => $password] : []],
        );
    }
}
