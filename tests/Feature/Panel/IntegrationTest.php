<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use App\Models\Admin;
use App\Models\ApiKey;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Orders\OrderService;
use App\Services\Resellers\ResellerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\PanelTestCase;

/** کلید API و وب‌هوک خروجی از پنل، برای مدیر اصلی و نماینده. */
final class IntegrationTest extends PanelTestCase
{
    public function test_api_key_belongs_to_a_reseller_wallet_only_when_it_exists(): void
    {
        $user = $this->user($this->bot());
        $this->acting()->save('api-keys', ['name' => 'همکار', 'abilities' => [], 'user_id' => $user->id])->assertSessionHas('error');
        $this->reseller($user);
        // دسترسی بیشتر برای کلید نماینده نادیده گرفته می‌شود
        $this->save('api-keys', ['name' => 'همکار', 'abilities' => ['users.*'], 'user_id' => $user->id, 'is_active' => true])->assertSessionHasNoErrors()->assertSessionHas('copy');
        $key = ApiKey::query()->sole();
        $this->assertSame([['shop.sell'], $user->id], [$key->abilities, $key->user_id]);
        $this->save('api-keys', ['name' => 'بد', 'abilities' => ['shop.sell'], 'allowed_ips' => ['1.2.3.4/99']])->assertSessionHas('error');
        $this->save('api-keys', ['name' => 'بد', 'abilities' => ['shop.sell'], 'allowed_ips' => ['example.com']])->assertSessionHas('error');
        $this->save('api-keys', ['name' => 'بد', 'abilities' => ['nothing.here']])->assertSessionHas('error');
        $this->assertSame(1, ApiKey::query()->count());
    }

    public function test_rotating_a_key_shows_the_new_one_and_stops_the_old_one(): void
    {
        [$key, $plain] = ApiKey::issue(['name' => 'سایت', 'abilities' => ['shop.sell']]);
        $this->acting()->post("/panel/r/api-keys/{$key->id}/action/rotate")->assertRedirect()->assertSessionHas('result');
        $fresh = (string) session('result')['copy']['کلید API'];
        $this->assertNull(ApiKey::resolve($plain));
        $this->assertSame($key->id, ApiKey::resolve($fresh)?->id);
    }

    public function test_reseller_cannot_give_a_key_more_than_he_has(): void
    {
        $main = $this->bot();
        $owner = $this->user($main);
        $reseller = $this->reseller($owner);
        $own = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $login = Admin::query()->findOrFail(app(ResellerService::class)->create($owner)->admin_id);
        $this->acting($login)->save('api-keys', ['name' => 'سایت من', 'bot_id' => $own->id, 'abilities' => ['shop.sell', 'users.view', 'discounts.*'], 'is_active' => true])->assertSessionHasNoErrors();
        $key = ApiKey::query()->sole();
        $this->assertSame($own->id, $key->bot_id);
        foreach ([['servers.view'], ['users.*'], ['catalog.edit']] as $more) {
            $this->save('api-keys', ['name' => 'x', 'bot_id' => $own->id, 'abilities' => $more])->assertSessionHas('error');
        }
        $this->settings(['reseller.api' => false]);
        $this->save('api-keys', ['name' => 'خاموش', 'bot_id' => $own->id, 'abilities' => ['shop.sell']])->assertSessionHas('error');
        $this->settings(['reseller.api' => true]);
        $this->save('api-keys', ['name' => 'x', 'bot_id' => $main->id, 'abilities' => ['shop.sell']]);
        $this->save('api-keys', ['name' => 'x', 'bot_id' => '', 'abilities' => ['shop.sell']]);
        $this->save('api-keys', ['name' => 'x', 'bot_id' => $own->id, 'abilities' => ['shop.sell'], 'user_id' => $owner->id]);
        $this->assertSame([], ApiKey::query()->where(fn ($q) => $q->whereNull('bot_id')->orWhere('bot_id', '!=', $own->id)->orWhereNotNull('user_id'))->pluck('id')->all(), 'کلید نماینده فقط برای ربات خودش ساخته می‌شود');
    }

    public function test_webhook_is_signed_limited_to_its_bot_and_retried(): void
    {
        config(['platform.allow_private_webhooks' => true]);
        $first = $this->bot();
        $second = $this->bot();
        $this->acting()->save('webhooks', ['name' => 'همه', 'url' => 'https://all.test/hook', 'events' => ['order.completed'], 'is_active' => true])->assertSessionHas('copy');
        $this->save('webhooks', ['name' => 'یک ربات', 'url' => 'https://one.test/hook', 'bot_id' => $second->id, 'events' => ['order.completed', 'user.registered'], 'is_active' => true])->assertSessionHasNoErrors();
        Http::fake(['all.test/*' => Http::sequence()->push('no', 500)->push('ok')->push('ok')->push('ok'), 'one.test/*' => Http::response('ok')]);
        $orders = app(OrderService::class);
        foreach ([$first, $second] as $bot) {
            $orders->pay($orders->buy($this->user($bot, ['balance' => 100000])->load('bot'), $this->product()));
        }
        $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
        $this->assertSame(1, $sent->filter(fn (Request $r): bool => str_contains($r->url(), 'one.test'))->count(), 'ربات دیگر نباید خبر داده شود');
        $request = $sent->first(fn (Request $r): bool => str_contains($r->url(), 'one.test'));
        $this->assertNotNull($request);
        $endpoint = WebhookEndpoint::query()->where('name', 'یک ربات')->sole();
        $this->assertSame(hash_hmac('sha256', $request->header('X-Webhook-Timestamp')[0].'.'.$request->body(), (string) $endpoint->secret), $request->header('X-Webhook-Signature')[0]);
        $data = json_decode($request->body(), true);
        $this->assertSame(['order.completed', $second->id, 'completed'], [$data['event'], $data['data']['bot_id'], $data['data']['order']['status']]);
        $this->assertStringNotContainsString('vless://', $request->body());
        $this->assertStringNotContainsString('/sub/', $request->body());
        $this->assertSame([500, null], [WebhookDelivery::query()->orderBy('id')->first()?->status_code, WebhookDelivery::query()->orderBy('id')->first()?->delivered_at], 'پاسخ ۵۰۰ تحویل حساب نمی‌شود');
    }

    public function test_invoice_is_downloaded_only_for_paid_orders_of_the_admins_own_bot(): void
    {
        $bot = $this->bot(['name' => 'نت‌آزاد']);
        $orders = app(OrderService::class);
        $user = $this->user($bot, ['balance' => 100000]);
        $paid = $orders->pay($orders->buy($user->load('bot'), $this->product()));
        $open = $orders->buy($user->fresh()->load('bot'), $this->product());
        $this->acting()->post("/panel/r/orders/{$paid->id}/action/invoice")->assertSessionHas('result');
        $this->assertStringEndsWith("/panel/orders/{$paid->id}/invoice", (string) session('result')['download']);
        $this->assertStringStartsWith('%PDF', (string) $this->get("/panel/orders/{$paid->id}/invoice")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        $this->get("/panel/orders/{$open->id}/invoice")->assertNotFound();
        $orders->refund($paid->fresh()->load('user'), 'آزمایش');
        $this->get("/panel/orders/{$paid->id}/invoice")->assertOk();
        $this->acting($this->admin('sales', ['bot_ids' => [$this->bot()->id]]))->get("/panel/orders/{$paid->id}/invoice")->assertNotFound();
        $this->acting($this->admin('super', ['is_active' => true]));
    }

    public function test_webhook_never_reaches_the_inner_network(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        foreach (['http://127.0.0.1:6379/', 'http://169.254.169.254/latest', 'http://10.0.0.5/x', 'http://[::1]/x', 'http://localhost/x'] as $url) {
            $endpoint = WebhookEndpoint::query()->create(['name' => 'x', 'url' => $url, 'secret' => 's', 'events' => ['order.paid']]);
            $this->acting()->post("/panel/r/webhooks/{$endpoint->id}/action/test")->assertSessionHas('error');
        }
        Http::assertNothingSent();
        $public = WebhookEndpoint::query()->create(['name' => 'x', 'url' => 'https://93.184.216.34/hook', 'secret' => 's', 'events' => ['order.paid']]);
        $this->post("/panel/r/webhooks/{$public->id}/action/test")->assertSessionHas('message');
        Http::assertSentCount(1);
    }
}
