<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Enums\PaymentStatus;
use App\Models\BankCard;
use App\Models\Bot;
use App\Models\Broadcast;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ResellerInvoice;
use App\Models\ResellerRequest;
use App\Models\Service;
use App\Services\Resellers\ResellerService;
use App\Services\Vpn\InboundService;
use Tests\BotTestCase;
use Tests\Support\Chatter;
use Tests\Support\FakePanel;

/** دکمه‌هایی که خزنده به آن‌ها نمی‌رسد، چون پیش‌نیاز خاصی دارند. */
final class ButtonsTest extends BotTestCase
{
    private function boss(string $role = 'super'): Chatter
    {
        $boss = $this->chatter('مدیر')->start();
        $this->admin($role, $boss->id);

        return $boss;
    }

    public function test_customer_moves_a_service_to_another_location(): void
    {
        $this->settings(['services.user_location' => true, 'services.location_price' => 7000]);
        $de = $this->server(['location_id' => $this->location()->id]);
        $nl = $this->server(['name' => 'هلند ۱', 'location_id' => $this->location('هلند', 'NL')->id]);
        $product = $this->product([], $de);
        $product->servers()->attach($nl);
        $sara = $this->chatter()->start();
        $sara->user()->update(['balance' => 110000]);
        $sara->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('آلمان')->tap('از کیف پول');
        $service = Service::query()->sole();
        $sara->press('sm:'.$service->id)->see('آلمان', '۷٬۰۰۰', 'هلند')->tap('هلند')->see('۷٬۰۰۰')->tap('از کیف پول');
        $this->assertSame([$nl->id, 3000], [$service->refresh()->server_id, $sara->user()->balance]);
        $this->assertStringContainsString('هلند', $sara->history());
        // سرور ناشناخته یا سرویس دیگران
        $sara->press('smm:'.$service->id.':9999');
        $this->chatter('علی')->start()->press('smm:'.$service->id.':'.$de->id);
        $this->assertSame($nl->id, $service->refresh()->server_id);
    }

    public function test_customer_changes_the_protocol(): void
    {
        $this->settings(['services.user_protocol' => true]);
        $server = $this->server();
        $this->product([], $server);
        FakePanel::$inbounds = [['id' => 1, 'name' => 'Reality', 'protocol' => 'vless'], ['id' => 2, 'name' => 'تروجان <ویژه>', 'protocol' => 'trojan']];
        app(InboundService::class)->refresh($server);
        $sara = $this->chatter()->start();
        $sara->user()->update(['balance' => 100000]);
        $sara->press('shop')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول');
        $service = Service::query()->sole();
        $sara->press('sv:'.$service->id)->tap('تغییر پروتکل')->see('لینک اشتراک همان می‌ماند')->tap('تروجان')->see('پروتکل عوض شد');
        $this->assertSame([2], $service->refresh()->inbounds);
        // سرویس دیگران
        $this->chatter('علی')->start()->press('spp:'.$service->id.':1');
        $this->assertSame([2], $service->refresh()->inbounds);
    }

    /** @return list<array<string,mixed>> */
    private function documents(): array
    {
        return array_values(array_map(fn (array $c): array => $c['params'], array_filter($this->sim->calls, fn (array $c): bool => $c['method'] === 'sendDocument')));
    }

    public function test_orders_page_continues_unpaid_orders_and_sends_the_invoice(): void
    {
        $this->product();
        $sara = $this->chatter()->start();
        $sara->press('oh')->see('هنوز سفارشی ثبت نکرده‌اید');
        $sara->user()->update(['balance' => 250000]);
        $sara->press('shop')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول')->tap('فاکتور PDF');
        $sent = $this->documents();
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith('%PDF', $sent[0]['document']->body());
        $sara->press('shop')->tap('۳۰ گیگ')->tap('خرید');
        [$paid, $open] = Order::query()->orderBy('id')->get()->all();
        $sara->press('w')->tap('سفارش‌ها و فاکتورها')->see('سفارش‌های شما');
        $sara->press('ov:'.$paid->id)->see($paid->code, 'تکمیل‌شده', '۱۰۰٬۰۰۰')->tap('سرویس این سفارش');
        // سفارش پرداخت‌نشده همان فاکتور قابل پرداخت است و فایل PDF ندارد
        $sara->press('ov:'.$open->id)->see('مبلغ نهایی', 'لغو سفارش');
        $sara->press('oi:'.$open->id);
        $this->assertStringContainsString('بعد از پرداخت', (string) json_encode(end($this->sim->answers), JSON_UNESCAPED_UNICODE));
        $this->chatter('علی')->start()->press('ov:'.$paid->id)->press('oi:'.$paid->id)->dontSee($paid->code);
        $this->assertCount(1, $this->documents());
    }

    public function test_pages_open_by_link_or_directly(): void
    {
        $this->settings(['bot.terms' => 'قوانین ما']);
        $this->product(['name' => 'تست رایگان', 'type' => 'test', 'price' => 0]);
        Campaign::query()->create(['type' => 'wheel', 'name' => 'گردونه یلدا', 'config' => ['prizes' => [['label' => 'پوچ', 'type' => 'nothing', 'weight' => 1]]]]);
        $sara = $this->chatter()->start();
        $sara->press('test')->see('تست رایگان');
        $sara->press('terms')->see('قوانین ما');
        $sara->press('cp')->see('گردونه یلدا');
        $sara->press('cpw')->see('بچرخان');
        $sara->start('test')->see('تست رایگان');
        $sara->press('stars'); // دکمه نیست و نباید کاری بکند
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_reseller_switches_the_bot_off_and_sees_invoices(): void
    {
        $ali = $this->chatter('علی')->start();
        $reseller = app(ResellerService::class)->create($ali->user());
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id, 'username' => 'alivpn_bot']);
        $other = $this->bot(['type' => 'reseller', 'reseller_id' => app(ResellerService::class)->create($this->chatter('رضا')->start()->user())->id]);
        $ali->press('rsb')->see('alivpn_bot')->tap('خاموش کن');
        $this->assertFalse($bot->refresh()->is_active);
        $ali->see('روشن کن')->press('rst:'.$other->id);
        $this->assertTrue($other->refresh()->is_active, 'ربات نماینده دیگر نباید تغییر کند');
        $ali->press('rst:'.$this->shop->id);
        $this->assertTrue(Bot::query()->find($this->shop->id)->is_active);

        ResellerInvoice::query()->create(['reseller_id' => $reseller->id, 'title' => 'قسط اول', 'amount' => 900000, 'paid_amount' => 200000, 'due_at' => now()->addDays(5)]);
        $ali->press('rs')->tap('اقساط')->see('قسط اول', '۷۰۰٬۰۰۰');
    }

    public function test_admin_opens_a_receipt_changes_their_mind_and_rejects_with_a_ready_reason(): void
    {
        $this->method('card', ['title' => 'کارت به کارت']);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        $boss = $this->boss();
        $sara = $this->chatter()->start()->tap('کیف پول')->tap('افزایش موجودی')->send('۵۰٬۰۰۰')->tap('کارت به کارت');
        $sara->photo(self::jpeg('رسید'));
        $payment = Payment::query()->sole();
        $boss->press('a.pv:'.$payment->id)->see('رسید پرداخت')->tap('رد')->see('رسید خوانا نیست')->tap('انصراف')->dontSee('رسید خوانا نیست')->see('تأیید');
        $this->assertSame(PaymentStatus::Review, $payment->refresh()->status);
        $boss->tap('رد')->tap('رسید خوانا نیست');
        $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);
        $this->assertStringContainsString('رسید خوانا نیست', $sara->history());
        $this->assertSame(0, $sara->user()->balance);
        // بعد از لغو، متن بعدی مدیر نباید دلیل رد حساب شود
        $sara->press('a.prx:'.$payment->id.':0');
        $this->assertNotSame('', $sara->toast);
    }

    public function test_cancelling_a_rejection_also_ends_the_typed_question(): void
    {
        $this->method('card', ['title' => 'کارت به کارت']);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        $boss = $this->boss();
        $this->chatter()->start()->tap('کیف پول')->tap('افزایش موجودی')->send('۵۰٬۰۰۰')->tap('کارت به کارت')->photo(self::jpeg('رسید'));
        $boss->tap('رد')->tap('انصراف')->send('سلام، این یک پیام معمولی است');
        $this->assertSame(PaymentStatus::Review, Payment::query()->sole()->status, 'بعد از انصراف، متن مدیر نباید رسید را رد کند');
    }

    public function test_admin_opens_orders_and_servers_from_notices(): void
    {
        $boss = $this->boss();
        $server = $this->server(['name' => 'آلمان طلایی']);
        $sara = $this->chatter()->start();
        $sara->user()->update(['balance' => 100000]);
        $this->product([], $server);
        $sara->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول');
        $order = $sara->user()->orders()->sole();
        $boss->press('a.ov:'.$order->id)->see($order->code);
        $boss->press('a.sv:'.$server->id)->see('آلمان طلایی');
        $before = $sara->screen();
        $sara->press('a.ov:'.$order->id);
        $this->assertSame([$before, true], [$sara->screen(), $sara->toast !== ''], 'مشتری نباید صفحه مدیر را ببیند');
        $support = $this->boss('accountant');
        $support->press('a.sv:'.$server->id)->dontSee('آلمان طلایی');
    }

    public function test_reseller_request_is_rejected_from_the_bot(): void
    {
        $boss = $this->boss();
        $ali = $this->chatter('علی')->start()->tap('نمایندگی')->tap('درخواست نمایندگی')->send('حدود ۵۰ مشتری دارم و در کانال می‌فروشم');
        $request = ResellerRequest::query()->sole();
        $boss->see('درخواست نمایندگی')->press('a.qr:'.$request->id);
        $this->assertSame('rejected', $request->refresh()->status);
        $this->assertStringContainsString('فعلاً تأیید نشد', $ali->history());
        $boss->press('a.qa:'.$request->id);
        $this->assertSame('rejected', $request->refresh()->status, 'درخواست بررسی‌شده دوباره تأیید نمی‌شود');
    }

    public function test_broadcast_can_be_tried_on_the_admin_first(): void
    {
        $sara = $this->chatter('سارا')->start();
        $boss = $this->boss();
        $boss->press('a.bc')->send('تخفیف ویژه {name}');
        $broadcast = Broadcast::query()->sole();
        $boss->press('a.bs:'.$broadcast->id.':all')->press('a.bt:'.$broadcast->id);
        $this->assertNotSame('', $boss->toast);
        $this->assertStringContainsString('تخفیف ویژه', $boss->history());
        $this->assertStringNotContainsString('تخفیف ویژه', $sara->history(), 'آزمایش فقط برای خود مدیر فرستاده می‌شود');
        $this->assertNotSame('done', $broadcast->refresh()->status);
    }

    public function test_reseller_gets_a_fresh_panel_login_from_the_bot(): void
    {
        $ali = $this->chatter('علی')->start();
        app(ResellerService::class)->create($ali->user());
        $ali->press('rsl')->see('ورود به پنل نماینده', 'رمز:');
    }
}
