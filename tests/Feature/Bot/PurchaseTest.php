<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Models\BankCard;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Service;
use App\Services\WalletService;
use App\Vpn\PanelException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\BotTestCase;
use Tests\Support\Chatter;
use Tests\Support\FakePanel;

final class PurchaseTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function rich(int $amount = 500000): Chatter
    {
        $sara = $this->chatter()->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, $amount, 'شارژ');

        return $sara;
    }

    public function test_buying_from_the_wallet_delivers_the_service(): void
    {
        $this->product(['device_limit' => 2]);
        $sara = $this->rich();
        $sara->tap('خرید سرویس')->see('۳۰ گیگ یک‌ماهه', '۱۰۰٬۰۰۰ تومان')->tap('۳۰ گیگ')->see('حجم', '۲ دستگاه');
        $sara->tap('خرید')->see('فاکتور', 'موجودی شما')->tap('از کیف پول');
        $this->assertStringContainsString('با موفقیت انجام شد', $sara->history());
        $this->assertStringContainsString('سرویس شما آماده است', $sara->history());
        $this->assertStringContainsString('https://shop.test/sub/', $sara->history());
        $this->assertStringContainsString('ورود به نرم‌افزار اختصاصی', $sara->history());
        $this->assertSame(400000, $sara->user()->balance);
        $service = Service::query()->sole();
        $this->assertSame(ServiceStatus::Active, $service->status);
        $sara->tap('سرویس‌های من')->see('سرویس‌های من')->tap($service->name)->see('مصرف', 'باقی‌مانده', 'تمدید');
    }

    public function test_back_never_gets_stuck_when_there_is_only_one_category(): void
    {
        $this->product();
        $sara = $this->rich()->tap('خرید سرویس')->see('یک‌ماهه');
        $sara->tap('بازگشت')->see('کیف پول', 'سرویس‌های من');
        Category::query()->create(['name' => 'سه‌ماهه', 'brand_id' => Category::query()->value('brand_id')]);
        $sara->tap('خرید سرویس')->see('سه‌ماهه', 'دسته')->tap('📁 یک‌ماهه')->see('۳۰ گیگ')->tap('بازگشت')->see('سه‌ماهه')->tap('بازگشت')->see('کیف پول');
    }

    public function test_card_to_card_with_receipt_and_group_approval(): void
    {
        $this->settings(['notify.chat' => '-100900', 'notify.topics' => true]);
        $this->product();
        $this->method('card', ['title' => 'کارت به کارت', 'config' => ['unique' => true]]);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی رضایی', 'bank' => 'ملی']);
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id, 'رضا');
        $sara = $this->chatter()->start()->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('کارت به کارت');
        $payment = Payment::query()->sole();
        $sara->see('6037991234567893', 'علی رضایی', 'عکس رسید');
        $this->assertGreaterThan(1000000, $payment->payable_rial, 'مبلغ یکتا چند ریال بیشتر از فاکتور است');
        $this->assertSame(100000, $payment->amount);
        $sara->send('واریز کردم')->see('عکس یا فایل رسید');
        $sara->photo(self::jpeg('یک'))->see('رسید شما ثبت شد');
        $group = $this->sim->chats['-100900'];
        $note = array_values(array_filter($group, fn (array $m): bool => str_contains($m['text'], 'رسید پرداخت')))[0];
        $this->assertSame('photo', $note['media']);

        // کسی که مدیر نیست نمی‌تواند در گروه تأیید کند
        $stranger = $this->chatter('غریبه')->start();
        $stranger->press('a.pa:'.$payment->id, $note, '-100900');
        $this->assertStringContainsString('دسترسی ندارید', $stranger->toast);
        $this->assertSame(PaymentStatus::Review, $payment->refresh()->status);

        $boss->press('a.pa:'.$payment->id, $note, '-100900');
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertStringContainsString('تأیید شد', $this->sim->chats['-100900'][$note['id']]['text']);
        $this->assertStringContainsString('رضا', $this->sim->chats['-100900'][$note['id']]['text']);
        $this->assertStringContainsString('سرویس شما آماده است', $sara->history());
        $this->assertSame(OrderStatus::Completed, Order::query()->sole()->status);
        $this->assertSame(0, $sara->user()->balance);

        // زدن دوباره تأیید پول دوباره نمی‌نشاند
        $boss->press('a.pa:'.$payment->id, $note, '-100900');
        $this->assertSame(0, $sara->user()->balance);
        $this->assertSame(1, Service::query()->count());
    }

    public function test_receipt_can_be_rejected_with_a_reason_and_duplicates_are_flagged(): void
    {
        $this->method('card', ['title' => 'کارت به کارت']);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $image = self::jpeg('همان');
        $sara = $this->chatter()->start()->tap('کیف پول')->tap('افزایش موجودی')->send('۵۰٬۰۰۰')->tap('کارت به کارت');
        $sara->photo($image);
        $this->assertStringContainsString('رسید پرداخت', $boss->history());
        $boss->tap('رد')->see('رسید خوانا نیست');
        $this->assertStringContainsString('دلیل را انتخاب کنید', $boss->toast);
        $boss->send('مبلغ واریز نشده است');
        $this->assertStringContainsString('مبلغ واریز نشده است', $sara->history());
        $this->assertSame(PaymentStatus::Rejected, Payment::query()->sole()->status);

        $ali = $this->chatter('علی')->start()->tap('کیف پول')->tap('افزایش موجودی')->send('50000')->tap('کارت به کارت');
        $ali->photo($image);
        $this->assertStringContainsString('همین عکس رسید قبلاً هم فرستاده شده', $boss->history());
        $boss->tap('تأیید');
        $this->assertSame(50000, $ali->user()->balance);
        $this->assertSame(0, $sara->user()->balance);
    }

    public function test_receipt_step_survives_pressing_check(): void
    {
        $this->method('card', ['title' => 'کارت به کارت']);
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        $sara = $this->chatter()->start()->tap('کیف پول')->tap('افزایش موجودی')->send('50000')->tap('کارت به کارت');
        $sara->press('pc:'.Payment::query()->sole()->id);
        $this->assertStringContainsString('عکس رسید', $sara->toast);
        $sara->photo(self::jpeg())->see('رسید شما ثبت شد');
    }

    public function test_online_payment_button_and_cancel(): void
    {
        Http::fake(['payment.zarinpal.com/pg/v4/payment/request.json' => Http::response(['data' => ['code' => 100, 'authority' => 'A0001'], 'errors' => []])]);
        $this->product();
        $this->method('zarinpal', ['title' => 'زرین‌پال', 'config' => ['merchant_id' => '11111111-1111-4111-8111-111111111111']]);
        $sara = $this->chatter()->start()->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('زرین‌پال')->see('پرداخت آنلاین', '۱۰۰٬۰۰۰');
        $this->assertSame('https://payment.zarinpal.com/pg/StartPay/A0001', $sara->url('ورود به صفحه پرداخت'));
        $sara->tap('انصراف')->see('لغو شد');
        $this->assertSame(PaymentStatus::Expired, Payment::query()->sole()->status);
    }

    public function test_stars_payment_completes_the_order(): void
    {
        $this->product();
        $this->method('stars', ['title' => 'ستاره', 'config' => ['toman_per_star' => 1500]]);
        $sara = $this->chatter()->start()->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('ستاره');
        $payment = Payment::query()->sole();
        $this->assertSame(67, (int) $payment->meta['stars']);
        $from = ['id' => $sara->id, 'is_bot' => false, 'first_name' => 'سارا'];
        $sara->dispatch(['pre_checkout_query' => ['id' => 'x1', 'from' => $from, 'currency' => 'XTR', 'total_amount' => 60, 'invoice_payload' => $payment->uuid]]);
        $this->assertFalse(end($this->sim->calls)['params']['ok'], 'مبلغ اشتباه نباید پذیرفته شود');
        $sara->dispatch(['pre_checkout_query' => ['id' => 'x2', 'from' => $from, 'currency' => 'XTR', 'total_amount' => 67, 'invoice_payload' => $payment->uuid]]);
        $this->assertTrue(end($this->sim->calls)['params']['ok']);
        $sara->dispatch(['message' => ['message_id' => 9, 'from' => $from, 'chat' => ['id' => $sara->id, 'type' => 'private'], 'successful_payment' => ['currency' => 'XTR', 'total_amount' => 67, 'invoice_payload' => $payment->uuid, 'telegram_payment_charge_id' => 'ch_1']]]);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(1, Service::query()->count());
    }

    public function test_coupon_custom_plan_and_partial_wallet(): void
    {
        $this->product(['name' => 'دلخواه', 'type' => 'custom', 'price' => 0, 'volume_bytes' => 0, 'days' => 0, 'custom' => ['gb_price' => 2000, 'day_price' => 500, 'min_gb' => 10, 'max_gb' => 100, 'min_days' => 30, 'max_days' => 90]]);
        Coupon::query()->create(['code' => 'YALDA', 'type' => 'percent', 'value' => 20]);
        $sara = $this->rich(200000);
        $sara->tap('خرید سرویس')->tap('دلخواه')->tap('خرید')->see('چند گیگ')->send('۵')->see('مجاز نیست');
        $sara->send('۵۰')->see('چند روز')->send('60')->see('فاکتور', '۱۳۰٬۰۰۰');
        $sara->tap('کد تخفیف')->send('غلط')->see('کد تخفیف');
        $sara->send('yalda')->see('کد اعمال شد', '۱۰۴٬۰۰۰')->tap('از کیف پول')->see('موفقیت');
        $this->assertSame(96000, $sara->user()->balance);
        $service = Service::query()->sole();
        $this->assertSame(50 * 1024 ** 3, $service->volume_bytes);
        $this->assertSame(60, $service->days);
    }

    public function test_failed_provisioning_refunds_the_wallet(): void
    {
        $server = $this->server();
        $this->product([], $server);
        $this->settings(['shop.provision_retries' => 1]);
        FakePanel::$failCreate[$server->id] = new PanelException('timeout', 'پنل پاسخ نداد.');
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $sara = $this->chatter('سارا', null, null, [PanelException::class])->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, 100000, 'شارژ');
        $sara->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول');
        $this->assertSame(100000, $sara->user()->balance);
        $this->assertStringContainsString('به کیف پول شما برگشت', $sara->history());
        $this->assertStringContainsString('سفارش ناموفق', $boss->history());
        $this->assertSame([], FakePanel::$users[$server->id] ?? []);
    }

    public function test_test_service_is_given_once(): void
    {
        $this->product(['name' => 'تست', 'type' => 'test', 'price' => 0, 'volume_bytes' => 200 * 1024 ** 2, 'days' => 1]);
        $sara = $this->chatter()->start()->tap('سرویس تست')->tap('دریافت سرویس تست');
        $this->assertStringContainsString('سرویس شما آماده است', $sara->history());
        $sara->start()->tap('سرویس تست')->tap('دریافت سرویس تست');
        $this->assertStringContainsString('قبلاً', $sara->toast);
        $this->assertSame(1, Service::query()->count());
    }

    public function test_quantity_and_gift_card(): void
    {
        $this->product(['quantity_discounts' => [['min' => 3, 'percent' => 10]]]);
        $sara = $this->rich(1000000);
        $sara->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید چندتایی')->tap('۳ عدد')->see('۲۷۰٬۰۰۰')->tap('از کیف پول');
        $this->assertSame(3, Service::query()->count());
        $this->assertSame(3, substr_count($sara->history(), 'سرویس شما آماده است'));
        $this->assertSame(['۳۰ گیگ یک‌ماهه ۱', '۳۰ گیگ یک‌ماهه ۲', '۳۰ گیگ یک‌ماهه ۳'], Service::query()->orderBy('id')->pluck('name')->all());
        $sara->start()->tap('کیف پول')->tap('خرید کارت هدیه')->send('100000')->tap('از کیف پول');
        $card = GiftCard::query()->sole();
        $this->assertStringContainsString($card->code, $sara->history());
        $ali = $this->chatter('علی')->start('gift_'.$card->code);
        $this->assertSame(100000, $ali->user()->balance);
        $ali->start('gift_'.$card->code);
        $this->assertSame(100000, $ali->user()->balance);
    }
}
