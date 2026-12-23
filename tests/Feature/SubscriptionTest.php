<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ServiceStatus;
use App\Models\Bot;
use App\Models\Service;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** لینک اشتراک مشتری: خروجی پنل، قطعی پنل، صفحه مرورگر و پنهان ماندن سرور اصلی. */
final class SubscriptionTest extends TestCase
{
    private function sold(?Bot $bot = null): Service
    {
        $user = $this->user($bot ?? $this->bot(['name' => 'نت‌آزاد', 'username' => 'netazad_bot']), ['balance' => 1000000]);
        $orders = app(OrderService::class);

        return $orders->pay($orders->buy($user->load('bot'), $this->product()))->refresh()->service ?? $this->fail('سرویس ساخته نشد');
    }

    private function app(Service $service, string $agent = 'v2rayNG/1.8.5'): TestResponse
    {
        return $this->get('/sub/'.$service->sub_token, ['User-Agent' => $agent, 'Accept' => '*/*']);
    }

    public function test_app_gets_the_panels_own_output_without_the_panels_address(): void
    {
        $this->settings(['general.support' => '@help_me']);
        $service = $this->sold();
        $body = base64_encode('vless://uuid@de.example.com:443#a');
        Http::fake(['panel*.test/*' => Http::response($body, 200, ['Content-Type' => 'text/plain', 'profile-web-page-url' => 'https://panel1.test/sub/x', 'support-url' => 'https://t.me/panel', 'announce' => 'سلام', 'X-Secret' => 'no'])]);
        $response = $this->app($service)->assertOk();
        $this->assertSame($body, $response->getContent());
        $this->assertSame([$service->subscriptionUrl(), 'https://t.me/help_me', 'سلام', null], [$response->headers->get('profile-web-page-url'), $response->headers->get('support-url'), $response->headers->get('announce'), $response->headers->get('X-Secret')]);
        $this->assertStringContainsString('total='.$service->volume_bytes, (string) $response->headers->get('subscription-userinfo'));
        $this->assertStringNotContainsString('panel1.test', (string) $response->headers);
        // برنامه‌ها مرتب لینک را می‌خوانند؛ پنل در هر دقیقه فقط یک بار صدا زده می‌شود
        $this->app($service)->assertOk();
        Http::assertSentCount(1);
        $this->app($service, 'clash-verge/1.5')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_link_keeps_working_when_the_panel_is_down(): void
    {
        $service = $this->sold();
        Http::fake(['*' => Http::response('bad gateway', 502)]);
        $configs = base64_decode((string) $this->app($service)->assertOk()->getContent(), true);
        $this->assertStringContainsString('vless://', (string) $configs);
        // صفحه HTML خطای پنل هم نباید به برنامه برسد
        Cache::flush();
        Http::fake(['*' => Http::response('<html>login</html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertStringNotContainsString('<html>', (string) $this->app($service)->getContent());
    }

    public function test_expired_service_explains_itself_inside_the_app(): void
    {
        $service = $this->sold();
        Http::fake();
        $service->update(['status' => ServiceStatus::Expired, 'expires_at' => now()->subDay()]);
        $body = (string) base64_decode((string) $this->app($service)->assertOk()->getContent(), true);
        $this->assertStringNotContainsString($service->links[0] ?? 'vless://x', $body);
        $this->assertNotSame('', $body);
        Http::assertNothingSent();
    }

    public function test_browser_sees_a_page_and_wrong_links_are_hidden(): void
    {
        $service = $this->sold();
        $page = $this->get('/sub/'.$service->sub_token, ['User-Agent' => 'Mozilla/5.0 Chrome/120', 'Accept' => 'text/html'])->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $page->assertSee('گیگابایت')->assertSee('data:image/png;base64', false);
        $this->get('/sub/'.str_repeat('a', 32))->assertNotFound();
        $service->delete();
        $this->app($service)->assertNotFound();
    }

    public function test_reseller_customers_never_see_the_main_shop(): void
    {
        $main = $this->bot(['name' => 'فروشگاه اصلی']);
        $this->settings(['general.brand' => 'برند اصلی', 'general.support' => '@main_support', 'general.channel' => '@main', 'invoice.seller' => 'شرکت اصلی', 'bot.terms' => 'قوانین برند اصلی']);
        $own = $this->bot(['type' => 'reseller', 'name' => 'وی‌پی‌ان پارسا', 'username' => 'parsa_vpn_bot', 'reseller_id' => $this->reseller($this->user($main, ['balance' => 5000000]))->id]);
        $this->assertSame('وی‌پی‌ان پارسا', setting('general.brand', null, $own->id));
        $this->assertSame(['', null, ''], [setting('general.support', '', $own->id), setting('general.channel', null, $own->id), setting('invoice.seller', '', $own->id)]);
        $this->assertSame('برند اصلی', setting('general.brand', null, $main->id));
        $this->assertSame('برند اصلی', setting('general.brand', null, $this->bot(['type' => 'branch', 'name' => 'شعبه دو'])->id), 'شعبه خود فروشنده همان برند را دارد');

        $service = $this->sold($own);
        Http::fake(['*' => Http::response('bad', 500)]);
        $response = $this->app($service)->assertOk();
        $this->assertStringContainsString('وی‌پی‌ان پارسا', (string) base64_decode(substr((string) $response->headers->get('profile-title'), 7), true));
        $this->assertSame('https://t.me/parsa_vpn_bot', $response->headers->get('support-url'));
        $this->get('/sub/'.$service->sub_token, ['User-Agent' => 'Mozilla/5.0 Chrome/120', 'Accept' => 'text/html'])->assertSee('وی‌پی‌ان پارسا')->assertDontSee('برند اصلی');
        $this->settings(['general.brand' => 'پارسا نت'], $own->id);
        $this->assertSame('پارسا نت', setting('general.brand', null, $own->id));
    }
}
