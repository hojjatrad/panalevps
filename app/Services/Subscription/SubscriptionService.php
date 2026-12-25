<?php

declare(strict_types=1);

namespace App\Services\Subscription;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\ServiceStatus;
use App\Models\Service;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * لینک اشتراک روی دامنه خودمان. خروجی از پنل VPN گرفته می‌شود تا با هر برنامه سازگار باشد؛
 * اگر پنل در دسترس نباشد، از کانفیگ‌های ذخیره‌شده ساخته می‌شود. با عوض شدن سرور، لینک کاربر عوض نمی‌شود.
 */
final class SubscriptionService
{
    /** سرآیندهایی از پنل که برنامه‌های کلاینت می‌خوانند. آدرس صفحه و پشتیبانی پنل رد نمی‌شوند، چون نشانی سرور اصلی را لو می‌دهند. */
    private const PASS = ['content-type', 'content-disposition', 'announce', 'routing', 'routing-enable'];

    /** @return array{body:string, headers:array<string,string>} */
    public function render(Service $service, string $agent): array
    {
        $upstream = (string) $service->upstream_url;
        $live = in_array($service->status, [ServiceStatus::Active, ServiceStatus::OnHold], true);
        $result = null;
        if ($live && $upstream !== '') { // سرویس تمام‌شده به‌جای کانفیگ‌های ازکارافتاده، پیام فارسی «تمدید کنید» می‌گیرد
            // نوع خروجی به برنامه کاربر بستگی دارد (Clash، sing-box و …)، پس کش هم جداست
            $family = strtolower((string) preg_replace('/[^a-z].*$/i', '', $agent)) ?: 'other';
            $key = "sub:{$service->id}:".sha1($upstream.$family);
            $result = Cache::get($key);
            if ($result === null && ($result = $this->fetch($service, $upstream, $agent)) !== null) {
                Cache::put($key, $result, 60);
            }
        }
        $result ??= ['body' => $live ? $this->own($service) : base64_encode(self::placeholder($this->notice($service))), 'headers' => ['content-type' => 'text/plain; charset=utf-8']];
        $title = trim((string) setting('subscription.title', '', $service->bot_id)) ?: (string) setting('general.brand', 'VPN', $service->bot_id);

        return ['body' => $result['body'], 'headers' => [...$result['headers'], 'profile-title' => 'base64:'.base64_encode($title.' | '.$service->name), 'profile-update-interval' => (string) max(1, (int) setting('subscription.interval', 12, $service->bot_id)), 'subscription-userinfo' => $this->userInfo($service), 'profile-web-page-url' => $service->subscriptionUrl(), ...$this->support($service)]];
    }

    /** @return array<string,string> دکمه پشتیبانی داخل برنامه مشتری */
    private function support(Service $service): array
    {
        $name = ltrim(trim((string) setting('general.support', '', $service->bot_id)), '@') ?: (string) $service->bot?->username;

        return preg_match('/^\w{4,64}$/', $name) === 1 ? ['support-url' => 'https://t.me/'.$name] : [];
    }

    /** حجم و زمان به شکلی که برنامه‌های VPN نشان می‌دهند. */
    public function userInfo(Service $service): string
    {
        return 'upload=0; download='.$service->used_bytes.'; total='.$service->volume_bytes.($service->expires_at !== null ? '; expire='.$service->expires_at->getTimestamp() : '');
    }

    /** @return array{body:string, headers:array<string,string>}|null */
    private function fetch(Service $service, string $url, string $agent): ?array
    {
        try {
            /** @var Response $response */
            $response = Http::connectTimeout(5)->timeout(12)->withOptions(['verify' => ! $service->server?->option('insecure_tls')])->withHeaders(['User-Agent' => $agent !== '' ? $agent : 'v2rayNG/1.8', 'Accept' => '*/*'])->get($url);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful() || trim($response->body()) === '' || str_contains((string) $response->header('Content-Type'), 'text/html')) {
            return null;
        }
        $headers = [];
        foreach (self::PASS as $name) {
            if (($value = $response->header($name)) !== '') {
                $headers[$name] = $value;
            }
        }

        return ['body' => $response->body(), 'headers' => $headers];
    }

    private function own(Service $service): string
    {
        $links = array_values(array_filter($service->links ?? [], fn (string $l): bool => ! str_contains($l, "\n")));

        return base64_encode(implode("\n", $links !== [] ? $links : [self::placeholder($this->notice($service))]));
    }

    private function notice(Service $service): string
    {
        return match ($service->status) {
            ServiceStatus::Expired => '🔴 زمان سرویس تمام شده؛ از ربات تمدید کنید', ServiceStatus::Limited => '🟠 حجم سرویس تمام شده؛ از ربات تمدید کنید', ServiceStatus::Disabled => '⚪️ سرویس خاموش است', default => '⏳ سرویس در حال آماده‌سازی است',
        };
    }

    /** کانفیگ بی‌اثر که نامش پیام وضعیت است و در فهرست برنامه دیده می‌شود. */
    private static function placeholder(string $text): string
    {
        return 'vless://00000000-0000-0000-0000-000000000000@127.0.0.1:1?type=tcp&security=none#'.rawurlencode($text);
    }

    /**
     * داده صفحه وب اشتراک که کاربر در مرورگر می‌بیند.
     *
     * @return array<string,mixed>
     */
    public function page(Service $service): array
    {
        return [
            'service' => $service, 'link' => $service->subscriptionUrl(), 'brand' => (string) setting('general.brand', '', $service->bot_id), 'color' => $service->bot->color ?? '#6366f1', 'status' => $service->status->label(), 'live' => in_array($service->status, [ServiceStatus::Active, ServiceStatus::OnHold], true),
            'used' => Fa::bytes($service->used_bytes), 'total' => $service->volume_bytes > 0 ? Fa::bytes($service->volume_bytes) : 'نامحدود', 'left' => $service->volume_bytes > 0 ? Fa::bytes((int) $service->remainingBytes()) : 'نامحدود', 'percent' => $service->volume_bytes > 0 ? min(100, round($service->usagePercent())) : null,
            'days' => $service->daysLeft() !== null ? Fa::days(max(0, (int) $service->daysLeft())) : ($service->status === ServiceStatus::OnHold ? Fa::days($service->days).' از اولین اتصال' : 'نامحدود'), 'expire' => $service->expires_at !== null ? Jalali::format($service->expires_at) : null,
            'configs' => array_values(array_filter($service->links ?? [], fn (string $l): bool => ! str_contains($l, "\n"))), 'bot' => $service->bot?->link('services'),
        ];
    }
}
