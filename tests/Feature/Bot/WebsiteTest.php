<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Models\ApiKey;
use App\Models\Order;
use App\Models\RequiredChannel;
use App\Models\User;
use App\Services\Integrations\ExternalShop;
use App\Services\Orders\OrderService;
use Tests\BotTestCase;

/** وصل شدن ربات به سایت: لینک اختصاصی مشتری سایت و کلید API نماینده. */
final class WebsiteTest extends BotTestCase
{
    private function webCustomer(int $balance = 150000): User
    {
        $user = $this->user($this->shop, ['telegram_id' => null, 'external_id' => 'wp-7', 'first_name' => 'مشتری سایت', 'balance' => $balance, 'phone' => '09120000000']);
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($user, $this->product()));

        return $user->refresh();
    }

    public function test_website_customer_opens_the_bot_and_finds_everything(): void
    {
        $web = $this->webCustomer();
        $link = (string) ExternalShop::botLink($web);
        $this->assertStringStartsWith('https://t.me/myshop_bot?start=web_', $link);
        $payload = substr($link, strpos($link, '=') + 1);
        $this->assertLessThanOrEqual(64, strlen($payload));

        $this->chatter('دزد')->start(substr($payload, 0, -1).'x')->see('معتبر نیست');
        $sara = $this->chatter('سارا')->start($payload)->see('حساب سایت شما وصل شد', '۵۰٬۰۰۰');
        $sara->tap('سرویس‌های من')->see('یک‌ماهه');
        $user = $sara->user();
        $this->assertSame([50000, 'wp-7', 1, 1], [$user->balance, $user->external_id, $user->services()->count(), Order::query()->where('user_id', $user->id)->count()]);
        $this->assertSame([0, true], [User::query()->withTrashed()->find($web->id)->balance, User::query()->withTrashed()->find($web->id)->trashed()]);
        $this->assertNull(ExternalShop::botLink($user), 'حساب وصل‌شده لینک تازه نمی‌خواهد');
        $this->chatter('نفر دوم')->start($payload)->see('معتبر نیست');
        $this->assertSame(1, $user->services()->count());
    }

    public function test_link_survives_captcha_and_forced_join(): void
    {
        $payload = substr((string) strstr((string) ExternalShop::botLink($this->webCustomer()), '='), 1);
        $this->settings(['bot.captcha' => true, 'bot.forced_join' => true]);
        RequiredChannel::query()->create(['title' => 'کانال ما', 'chat_id' => '@ours']);
        $sara = $this->chatter('سارا')->start($payload);
        preg_match('/روی (\S+) بزنید/u', $sara->screen(), $m);
        $fruits = ['سیب' => '🍎', 'موز' => '🍌', 'انگور' => '🍇', 'هندوانه' => '🍉', 'توت‌فرنگی' => '🍓', 'لیمو' => '🍋', 'هویج' => '🥕', 'گیلاس' => '🍒'];
        $sara->tap($fruits[$m[1]])->see('کانال ما');
        $this->sim->members['@ours:'.$sara->id] = 'member';
        $sara->tap('عضو شدم')->see('حساب سایت شما وصل شد');
    }

    public function test_reseller_makes_and_rotates_an_api_key(): void
    {
        $owner = $this->chatter('نماینده')->start();
        $this->reseller($owner->user());
        $owner->press('rs')->tap('کلید API')->see('/api/v1', 'هنوز ساخته نشده')->tap('ساخت کلید');
        preg_match('/pvk_\w{44}/', $owner->screen(), $m);
        $key = ApiKey::resolve($m[0]);
        $this->assertNotNull($key);
        $this->assertSame([$owner->user()->id, ['shop.sell'], true], [$key->user_id, $key->abilities, $key->sells()]);
        $owner->tap('بازگشت')->see(substr($m[0], 0, 10))->dontSee($m[0])->tap('ساخت کلید تازه');
        $this->assertNull(ApiKey::resolve($m[0]), 'کلید قبلی باید باطل شود');
        $this->assertSame(1, ApiKey::query()->count());
        $this->settings(['reseller.api' => false]);
        $owner->press('rs')->dontSee('کلید API')->press('rskn');
        $this->assertSame(1, ApiKey::query()->count());
        $this->chatter('کاربر عادی')->start()->press('rskn');
        $this->assertSame(1, ApiKey::query()->count());
    }
}
