<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Hooks\Hooks;
use App\Exceptions\ShopException;
use App\Jobs\DeliverWebhook;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** وب‌هوک خروجی: رویدادهای فروش با امضای HMAC به سایت یا برنامه دیگر فرستاده می‌شوند. */
final class WebhookDispatcher
{
    public const EVENTS = ['user.registered' => 'کاربر جدید', 'order.paid' => 'پرداخت سفارش', 'order.completed' => 'تحویل سفارش', 'order.failed' => 'سفارش ناموفق', 'order.refunded' => 'بازگشت وجه', 'payment.paid' => 'پرداخت موفق', 'service.status_changed' => 'تغییر وضعیت سرویس'];

    /** بعد از این تعداد خطای پشت سر هم، آدرس خودکار خاموش می‌شود. */
    private const MAX_FAILURES = 30;

    public static function register(Hooks $hooks): void
    {
        foreach (array_keys(self::EVENTS) as $event) {
            $hooks->on($event, function (mixed $subject) use ($event): void {
                app(self::class)->fire($event, $subject);
            }, 90);
        }
    }

    public function fire(string $event, mixed $subject): void
    {
        $payload = $this->payload($subject);
        foreach (WebhookEndpoint::query()->active()->whereJsonContains('events', $event)->get() as $endpoint) {
            if ($endpoint->bot_id !== null && $endpoint->bot_id !== ($payload['bot_id'] ?? null)) {
                continue;
            }
            $delivery = $endpoint->deliveries()->create(['uuid' => (string) Str::uuid(), 'event' => $event, 'payload' => $payload]);
            DeliverWebhook::dispatch($delivery->id)->afterCommit();
        }
    }

    public function deliver(WebhookDelivery $delivery): bool
    {
        $endpoint = $delivery->endpoint;
        $delivery->increment('attempts');
        [$status, $error] = $this->post($endpoint, $delivery->uuid, $delivery->event, $delivery->payload);
        $ok = $status !== null && $status >= 200 && $status < 300;
        $delivery->update(['status_code' => $status, 'error' => $ok ? null : Str::limit((string) $error, 1000), 'delivered_at' => $ok ? now() : null]);
        $failures = $ok ? 0 : $endpoint->failures + 1;
        WebhookEndpoint::query()->whereKey($endpoint->id)->toBase()->update(['failures' => $failures, 'is_active' => $failures < self::MAX_FAILURES && $endpoint->is_active]);

        return $ok;
    }

    public function test(WebhookEndpoint $endpoint): string
    {
        [$status, $error] = $this->post($endpoint, (string) Str::uuid(), 'test', ['message' => 'این یک پیام آزمایشی است.']);
        if ($status === null || $status < 200 || $status >= 300) {
            throw new ShopException('آدرس پاسخ درست نداد: '.($status !== null ? 'کد '.$status : $error));
        }

        return 'پیام آزمایشی با موفقیت دریافت شد.';
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{0:?int,1:?string}
     */
    private function post(WebhookEndpoint $endpoint, string $id, string $event, array $payload): array
    {
        $ip = $this->publicAddress($endpoint->url);
        if ($ip === null) {
            return [null, 'آدرس داخلی شبکه مجاز نیست.'];
        }
        $body = (string) json_encode(['id' => $id, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        try {
            $response = Http::connectTimeout(5)->timeout(12)->withoutRedirecting()->withOptions($this->pin($endpoint->url, $ip))->withBody($body)->withHeaders(['X-Webhook-Id' => $id, 'X-Webhook-Event' => $event, 'X-Webhook-Timestamp' => $timestamp, 'X-Webhook-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, (string) $endpoint->secret)])->post($endpoint->url);

            return [$response->status(), Str::limit($response->body(), 500)];
        } catch (ConnectionException $e) {
            return [null, $e->getMessage()];
        }
    }

    /** جلوگیری از SSRF: آدرس نباید به شبکه داخلی سرور اشاره کند. خروجی آی‌پی بررسی‌شده است و null یعنی غیرمجاز. */
    private function publicAddress(string $url): ?string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        if ($host === '' || config('platform.allow_private_webhooks')) {
            return $host !== '' ? '' : null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
        }

        return $ips[0] ?? null;
    }

    /**
     * اتصال به همان آی‌پی بررسی‌شده؛ دامنه‌ای که بین بررسی و اتصال آدرسش عوض شود یا IPv6 داخلی داشته باشد به شبکه داخلی راه پیدا نمی‌کند.
     *
     * @return array<string,mixed>
     */
    private function pin(string $url, string $ip): array
    {
        if ($ip === '' || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }
        $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443);

        return ['curl' => [CURLOPT_RESOLVE => [trim((string) parse_url($url, PHP_URL_HOST), '[]').':'.$port.':'.$ip]]];
    }

    /** @return array<string,mixed> بدون رمز، لینک و کانفیگ */
    private function payload(mixed $subject): array
    {
        return match (true) {
            $subject instanceof Order => ['bot_id' => $subject->bot_id, 'order' => ['id' => $subject->id, 'code' => $subject->code, 'type' => $subject->type->value, 'status' => $subject->status->value, 'total' => $subject->total, 'discount' => $subject->discount, 'product_id' => $subject->product_id, 'service_id' => $subject->service_id, 'ref' => ExternalShop::ref($subject)], 'user' => $this->user($subject->user)],
            $subject instanceof Payment => ['bot_id' => $subject->bot_id, 'payment' => ['id' => $subject->uuid, 'gateway' => $subject->gateway, 'amount' => $subject->amount, 'status' => $subject->status->value, 'reference' => $subject->reference, 'order_id' => $subject->order_id], 'user' => $this->user($subject->user)],
            $subject instanceof Service => ['bot_id' => $subject->bot_id, 'service' => ['id' => $subject->id, 'uuid' => $subject->uuid, 'name' => $subject->name, 'status' => $subject->status->value, 'volume_bytes' => $subject->volume_bytes, 'used_bytes' => $subject->used_bytes, 'expires_at' => $subject->expires_at?->toIso8601String()], 'user' => $this->user($subject->user)],
            $subject instanceof User => ['bot_id' => $subject->bot_id, 'user' => $this->user($subject)],
            default => [],
        };
    }

    /** @return array<string,mixed>|null */
    private function user(?User $user): ?array
    {
        return $user !== null ? ['id' => $user->uuid, 'customer' => $user->external_id, 'telegram_id' => $user->telegram_id, 'username' => $user->username, 'name' => $user->displayName()] : null;
    }
}
