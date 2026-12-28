<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Models\AppAccount;
use App\Models\Bot;
use App\Models\Campaign;
use App\Models\Reseller;
use App\Models\ResellerRequest;
use App\Models\Service;
use App\Models\Ticket;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Services\Resellers\ResellerService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Hash;
use Tests\BotTestCase;
use Tests\Support\Chatter;
use Tests\Support\FakePanel;

final class CustomerTest extends BotTestCase
{
    private function buyer(int $balance = 1000000): Chatter
    {
        $sara = $this->chatter()->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, $balance, 'شارژ');

        return $sara;
    }

    private function owner(int $balance = 1000000): Chatter
    {
        $product = $this->product();
        $sara = $this->buyer($balance);
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($sara->user(), $product, [])->load('user.bot'));

        return $sara->start();
    }

    private function service(): Service
    {
        return Service::query()->orderBy('id')->firstOrFail();
    }

    public function test_link_page_has_a_qr_and_back_returns_to_text(): void
    {
        $sara = $this->owner()->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('لینک و کیوآر')->see('لینک اشتراک', 'کپی لینک');
        $this->assertSame('photo', array_values(array_slice($sara->messages(), -1))[0]['media']);
        $sara->tap('بازگشت')->see('مصرف')->tap('کانفیگ‌ها')->see('vless://')->tap('بازگشت')->see('مصرف');
    }

    public function test_renew_keeps_the_link_and_resets_usage(): void
    {
        $sara = $this->owner();
        $before = $this->service();
        FakePanel::use($before->server_id, $before->panel_username, 10 * 1024 ** 3);
        $this->travel(5)->minutes(); // مصرف تا دو دقیقه از دیتابیس خوانده می‌شود
        $sara->tap('سرویس‌های من')->tap('۳۰ گیگ')->see('۱۰ گیگابایت از ۳۰')->tap('تمدید')->see('از نو شروع می‌شود')->tap('۳۰ گیگ')->see('فاکتور')->tap('از کیف پول');
        $after = $this->service();
        $this->assertSame($before->sub_token, $after->sub_token);
        $this->assertSame(0, $after->used_bytes);
        $this->assertSame(800000, $sara->user()->balance);
        $this->assertStringContainsString('تمدید شد', $sara->history());
        $this->assertSame(1, Service::query()->count());
    }

    public function test_extra_volume_and_days(): void
    {
        $this->settings(['services.gb_price' => 1000, 'services.day_price' => 500]);
        $sara = $this->owner()->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('حجم اضافه')->send('۲۰')->see('۲۰٬۰۰۰')->tap('از کیف پول');
        $this->assertSame(50 * 1024 ** 3, $this->service()->volume_bytes);
        $end = $this->service()->expires_at;
        $sara->start()->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('زمان اضافه')->send('10')->tap('از کیف پول');
        $this->assertEqualsWithDelta(10, $end->diffInDays($this->service()->expires_at), 0.01);
        $this->assertSame(1000000 - 100000 - 20000 - 5000, $sara->user()->balance);
    }

    public function test_toggle_revoke_rename_and_auto_renew(): void
    {
        $sara = $this->owner()->tap('سرویس‌های من')->tap('۳۰ گیگ');
        $sara->tap('خاموش کردن');
        $this->assertSame(ServiceStatus::Disabled, $this->service()->status);
        $sara->tap('روشن کردن');
        $this->assertSame(ServiceStatus::Active, $this->service()->status);
        $links = $this->service()->links;
        $sara->tap('تعویض لینک')->see('از کار می‌افتد')->tap('بله، عوض کن')->see('لینک اشتراک');
        $this->assertNotSame($links, $this->service()->links);
        $sara->tap('بازگشت')->tap('تغییر نام')->send('گوشی <مامان>')->see('گوشی <مامان>');
        $sara->tap('تمدید خودکار: خاموش');
        $this->assertTrue($this->service()->auto_renew);
    }

    public function test_app_account_password_can_be_changed_and_is_hashed(): void
    {
        $sara = $this->owner()->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('حساب نرم‌افزار');
        $account = AppAccount::query()->sole();
        $sara->see($account->username, (string) $account->password_encrypted);
        $sara->tap('رمز دلخواه')->send('12345')->see('حداقل ۸ نویسه')->send('Abcd12345')->see('رمز عوض شد', 'Abcd12345');
        $this->assertTrue(Hash::check('Abcd12345', $account->refresh()->password));
        $this->assertStringNotContainsString('Abcd12345', (string) $account->getRawOriginal('password_encrypted'));
        $sara->tap('بستن موقت ورود')->see('خاموش');
        $this->assertFalse($account->refresh()->is_active);
    }

    public function test_transfer_moves_the_service_and_changes_its_link(): void
    {
        $this->settings(['services.user_transfer' => true]);
        $ali = $this->chatter('علی')->start();
        $sara = $this->owner();
        $links = $this->service()->links;
        $sara->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('انتقال به دیگری')->send('999')->see('پیدا نشد')->send((string) $ali->id)->see('منتقل شود')->tap('تأیید')->see('منتقل شد');
        $this->assertSame($ali->user()->id, $this->service()->user_id);
        $this->assertNotSame($links, $this->service()->links);
        $this->assertStringContainsString('به شما منتقل کرد', $ali->history());
        $sara->press('sv:'.$this->service()->id);
        $this->assertStringContainsString('پیدا نشد', $sara->toast);
    }

    public function test_another_users_service_and_payment_are_out_of_reach(): void
    {
        $this->owner();
        $id = $this->service()->id;
        $thief = $this->chatter('غریبه')->start();
        foreach (['sv', 'sl', 'sc', 'sr', 'st', 'sxx', 'sac', 'sap', 'sdd', 'sfc'] as $verb) {
            $thief->press("{$verb}:{$id}:1");
            $this->assertStringContainsString('پیدا نشد', $thief->toast, $verb);
        }
    }

    public function test_ticket_conversation_between_user_and_admin_group(): void
    {
        $this->settings(['notify.chat' => '-100900']);
        $boss = $this->chatter('مدیر')->start();
        $this->admin('support', $boss->id, 'مریم');
        $sara = $this->chatter()->start()->tap('پشتیبانی')->tap('تیکت تازه')->tap('پشتیبانی فنی')->send("وصل نمی‌شود\nکد #T999 و <script>");
        $ticket = Ticket::query()->sole();
        $note = array_key_last($this->sim->chats['-100900']);
        $this->assertStringContainsString('#T'.$ticket->id, $this->sim->chats['-100900'][$note]['text']);
        $boss->replyInGroup('-100900', $note, 'اشتراک را به‌روزرسانی کنید');
        $sara->see('پاسخ پشتیبانی', 'اشتراک را به‌روزرسانی کنید')->tap('پاسخ')->photo(self::jpeg(), 'این هم عکس')->see('فرستاده شد');
        $this->assertSame('waiting', $ticket->refresh()->status);
        $stranger = $this->chatter('غریبه')->start();
        $stranger->replyInGroup('-100900', $note, 'من مدیر نیستم');
        $this->assertSame(3, $ticket->messages()->count());
        $sara->tap('مشاهده گفتگو')->see('وصل نمی‌شود', 'این هم عکس')->tap('مشکل حل شد')->tap('⭐️⭐️⭐️⭐️⭐️');
        $this->assertSame(5, $ticket->refresh()->rating);
    }

    public function test_wallet_transfer_and_limits(): void
    {
        $this->settings(['wallet.transfer' => true]);
        $ali = $this->chatter('علی')->start();
        $sara = $this->buyer(100000);
        $sara->tap('کیف پول')->tap('انتقال به دوست')->send((string) $ali->id)->see('علی')->send('150000');
        $this->assertSame(0, $ali->user()->balance);
        $sara->start()->tap('کیف پول')->tap('انتقال به دوست')->send((string) $ali->id)->send('۴۰٬۰۰۰')->see('برگشت‌پذیر نیست')->tap('تأیید')->see('منتقل شد');
        $this->assertSame([60000, 40000], [$sara->user()->balance, $ali->user()->balance]);
        $sara->tap('بازگشت')->tap('تراکنش‌ها')->see('۴۰٬۰۰۰');
        $sara->start()->tap('کیف پول')->tap('افزایش موجودی')->send('50')->see('باید بین');
    }

    public function test_wheel_and_join_reward(): void
    {
        Campaign::query()->create(['type' => 'wheel', 'name' => 'گردونه یلدا', 'budget' => 100000, 'config' => ['limit' => 'daily', 'prizes' => [['label' => '۵ هزار تومان', 'type' => 'balance', 'value' => 5000, 'weight' => 1]]]]);
        Campaign::query()->create(['type' => 'join_reward', 'name' => 'کانال ما', 'budget' => 100000, 'config' => ['chat_id' => '@ourchannel', 'amount' => 3000, 'prize_type' => 'balance']]);
        $sara = $this->chatter()->start()->tap('جایزه‌ها')->tap('گردونه')->tap('بچرخان')->see('تبریک', '۵٬۰۰۰');
        $this->assertSame(5000, $sara->user()->balance);
        $wheel = Campaign::query()->where('type', 'wheel')->sole();
        $sara->press('cps:'.$wheel->id);
        $this->assertSame(5000, $sara->user()->balance);
        $sara->start()->tap('جایزه‌ها')->tap('کانال ما')->tap('عضو شدم');
        $this->assertStringContainsString('هنوز عضو', $sara->toast);
        $this->sim->members['@ourchannel:'.$sara->id] = 'member';
        $sara->tap('عضو شدم');
        $this->assertSame(8000, $sara->user()->balance);
    }

    public function test_referral_commission_and_notice_settings(): void
    {
        $this->settings(['referral.percent' => 10]);
        $product = $this->product();
        $ali = $this->chatter('علی')->start();
        $sara = $this->chatter()->start('ref_'.$ali->user()->referral_code);
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, 100000, 'شارژ');
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($sara->user(), $product, [])->load('user.bot'));
        $this->assertSame(10000, $ali->user()->balance);
        $this->assertStringContainsString('پورسانت گرفتید', $ali->history());
        $ali->start()->tap('دعوت از دوستان')->see('?start=ref_', '۱')->start()->tap('حساب من')->tap('اعلان‌ها');
    }

    public function test_reseller_request_approval_and_white_label_bot(): void
    {
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $product = $this->product();
        $ali = $this->chatter('علی')->start()->tap('نمایندگی')->see('برنزی', '۱۰٪')->tap('درخواست نمایندگی')->send('کم')->see('بیشتر درباره خودتان')->send('حدود ۵۰ مشتری دارم و در کانال تلگرام می‌فروشم')->see('درخواست شما ثبت شد');
        $boss->see('درخواست نمایندگی', '۵۰ مشتری')->tap('تأیید');
        $this->assertSame('approved', ResellerRequest::query()->sole()->status);
        $this->assertStringContainsString('درخواست نمایندگی شما تأیید شد', $ali->history());
        $this->assertSame(90000, app(PricingService::class)->unitPrice($ali->user(), $product)[0]);

        $ali->start()->tap('نمایندگی')->see('سطح', 'موجودی')->tap('ربات اختصاصی')->tap('ساخت ربات تازه')->send('توکن غلط')->see('شکل توکن درست نیست');
        $ali->send('1234567890:'.str_repeat('A', 35))->see('ربات شما آماده است');
        $bot = Bot::query()->where('type', 'reseller')->sole();
        $this->assertStringNotContainsString('AAAAAAAA', (string) $bot->getRawOriginal('token'));
        $this->assertContains('setWebhook', array_column($this->sim->calls, 'method'));

        // مشتری در ربات نماینده می‌خرد؛ هزینه عمده از کیف پول نماینده کم می‌شود
        app(WalletService::class)->apply($ali->user(), TxType::Deposit, 200000, 'شارژ');
        $customer = $this->chatter('مشتری', $bot)->start();
        app(WalletService::class)->apply($customer->user(), TxType::Deposit, 100000, 'شارژ');
        $customer->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول');
        $this->assertStringContainsString('سرویس شما آماده است', $customer->history());
        $this->assertSame(100000, $ali->user()->balance); // کیف پول با قیمت پایه کم می‌شود
        $this->assertSame(0, $customer->user()->balance);
        // مالک ربات در ربات خودش مدیر است و در ربات اصلی نه
        $this->chatter('علی', $bot, $ali->id)->start()->see('مدیریت');
        $ali->start()->dontSee('مدیریت');
    }

    public function test_reseller_with_empty_wallet_delivers_after_top_up(): void
    {
        $this->product();
        $ali = $this->chatter('علی')->start();
        $reseller = app(ResellerService::class)->create($ali->user());
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        $customer = $this->chatter('مشتری', $bot)->start();
        app(WalletService::class)->apply($customer->user(), TxType::Deposit, 100000, 'شارژ');
        $customer->tap('خرید سرویس')->tap('۳۰ گیگ')->tap('خرید')->tap('از کیف پول');
        $this->assertSame(0, Service::query()->where('status', ServiceStatus::Active)->count());
        $this->assertStringContainsString('موجودی عمده شما کافی نیست', $ali->history());
        app(WalletService::class)->apply($ali->user(), TxType::Deposit, 200000, 'شارژ');
        $this->assertSame(1, Service::query()->where('status', ServiceStatus::Active)->count());
        $this->assertStringContainsString('سرویس شما آماده است', $customer->history());
        $this->assertSame(100000, $ali->user()->balance); // کیف پول با قیمت پایه کم می‌شود
        $this->assertSame(1, Reseller::query()->count());
    }

    public function test_help_and_faq_pages(): void
    {
        $sara = $this->chatter()->start()->tap('آموزش اتصال')->tap('اندروید')->tap('v2rayNG')->see('v2rayNG', 'دانلود');
        $sara->tap('منوی اصلی')->tap('سؤالات متداول')->tap('تمدید چطور')->see('لینک اشتراک شما عوض نمی‌شود');
    }
}
