<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Enums\TxType;
use App\Models\Service;
use App\Services\Orders\OrderService;
use App\Services\WalletService;
use Tests\BotTestCase;
use Tests\Support\Chatter;

/** رزرو سرویس از داخل ربات: از تمدید شروع می‌شود، پول کم می‌کند و قابل لغو است. */
final class ReservationBotTest extends BotTestCase
{
    private function owner(int $balance = 1000000): Chatter
    {
        $product = $this->product();
        $sara = $this->chatter()->start();
        app(WalletService::class)->apply($sara->user(), TxType::Deposit, $balance, 'شارژ');
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($sara->user(), $product, [])->load('user.bot'));

        return $sara->start();
    }

    public function test_reserve_another_service_from_the_renew_screen_then_cancel(): void
    {
        $sara = $this->owner();

        $sara->tap('سرویس‌های من')->tap('۳۰ گیگ')->tap('تمدید')->tap('رزرو برای سرویس دیگر')
            ->see('رزرو سرویس')
            ->tap('۳۰ گیگ')
            ->see('بعد از پایان کدام سرویس')
            ->tap('همین سرویس')
            ->see('فاکتور')
            ->tap('از کیف پول');

        $this->assertStringContainsString('رزرو ثبت شد', $sara->history());
        $this->assertSame(1, Service::query()->count(), 'سرویس رزروی هنوز ساخته نشده');
        $this->assertSame(800000, $sara->user()->balance);

        $sara->tap('سرویس‌های من')->tap('رزروهای من')->see('رزروهایی که')->tap('لغو:');

        $this->assertStringContainsString('رزرو لغو شد', $sara->history());
        $this->assertSame(900000, $sara->user()->balance, 'مبلغ کامل رزرو باید برگردد');
    }
}
