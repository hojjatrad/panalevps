<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Services\Resellers\ResellerService;
use Tests\BotTestCase;

/** مدیر گزارش نمایندگان را می‌بیند و بکاپ می‌گیرد؛ نماینده گزارش خودش را. */
final class ResellerReportBotTest extends BotTestCase
{
    public function test_admin_reads_reseller_reports_and_requests_a_reseller_backup(): void
    {
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $reseller = app(ResellerService::class)->create($this->user($this->shop));

        $boss->press('a.rr:month')->see('گزارش نمایندگان');
        $boss->press('a.rrv:'.$reseller->id.':month')->see('بدهی');
        $boss->press('a.rrb:'.$reseller->id.':month')->see('بکاپ نماینده ارسال نشد');
    }

    public function test_reseller_reads_his_own_report_in_the_bot(): void
    {
        $ali = $this->chatter('علی')->start();
        app(ResellerService::class)->create($ali->user());

        $ali->press('rsr:month')->see('گزارش شما', 'بدهی', 'فروش');
        $ali->press('rsr:week')->see('۷ روز');
    }
}
