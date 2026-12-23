<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Security\Permissions;
use App\Models\BotButton;
use App\Models\CannedReply;
use App\Models\Faq;
use App\Models\ResellerTier;
use App\Models\Role;
use App\Models\TicketDepartment;
use App\Models\Tutorial;
use App\Telegram\BotRouter;
use App\Telegram\Pipeline\MenuService;
use Illuminate\Database\Seeder;

/** داده پایه نصب. اجرای دوباره آن بی‌خطر است و تغییرهای مدیر را بازنویسی نمی‌کند. */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->roles();
        $this->menu();
        $this->support();
        $this->tutorials();
        $this->faq();
        $this->tiers();
    }

    private function roles(): void
    {
        foreach (Permissions::defaultRoles() as $slug => $role) {
            Role::query()->withTrashed()->firstOrCreate(['slug' => $slug], ['name' => $role['name'], 'permissions' => $role['permissions'], 'is_system' => true]);
        }
    }

    /** دکمه‌های پیش‌فرض: قابل تغییر نام، جابه‌جایی و خاموش کردن، ولی نه حذف. */
    private function menu(): void
    {
        $layout = [
            [['shop', 'success']], [['services', 'primary'], ['test', null]], [['wallet', null], ['profile', null]], [['referral', null], ['rewards', null]], [['help', null], ['faq', null]], [['reseller', null], ['support', null]], [['terms', null]],
        ];
        $actions = app(BotRouter::class)->actions();
        foreach ($layout as $row => $buttons) {
            foreach ($buttons as $sort => [$section, $style]) {
                BotButton::query()->withTrashed()->firstOrCreate(['bot_id' => null, 'key' => $section], [
                    'text' => $actions[$section]['label'], 'emoji' => $actions[$section]['emoji'], 'style' => $style, 'action' => 'system', 'payload' => ['section' => $section], 'keyboard' => 'inline', 'row' => $row, 'sort' => $sort, 'is_system' => true,
                ]);
            }
        }
        MenuService::flush();
    }

    private function support(): void
    {
        if (TicketDepartment::query()->withTrashed()->exists()) {
            return;
        }
        $ids = [];
        foreach ([['پشتیبانی فنی', '🛠'], ['مالی و پرداخت', '💳'], ['فروش و نمایندگی', '🤝']] as $i => [$name, $emoji]) {
            $ids[] = TicketDepartment::query()->create(['name' => $name, 'emoji' => $emoji, 'sort' => $i])->id;
        }
        foreach ([
            [$ids[0], 'به‌روزرسانی لینک اشتراک', "سلام {name} عزیز 👋\nلطفاً در برنامه خود، اشتراک را یک بار Update کنید و دوباره وصل شوید. اگر مشکل باقی ماند، نام اپراتور اینترنت و نوع گوشی را بفرستید تا بررسی کنیم."],
            [$ids[0], 'تغییر سرور', "سلام {name} عزیز\nاز «سرویس‌های من» سرویس خود را باز کنید و لوکیشن دیگری را امتحان کنید. سرعت هر لوکیشن به اپراتور شما بستگی دارد."],
            [$ids[1], 'رسید تأیید شد', "سلام {name} عزیز\nپرداخت شما بررسی و تأیید شد. سپاس از صبوری شما 🌹"],
            [$ids[1], 'رسید ناخوانا', "سلام {name} عزیز\nعکس رسید واضح نیست. لطفاً رسید را طوری بفرستید که مبلغ، ساعت و شماره پیگیری دیده شود."],
        ] as $i => [$department, $title, $body]) {
            CannedReply::query()->create(['department_id' => $department, 'title' => $title, 'body' => $body, 'sort' => $i]);
        }
    }

    private function tutorials(): void
    {
        if (Tutorial::query()->withTrashed()->exists()) {
            return;
        }
        $steps = fn (string $app, string $extra = ''): string => "۱. برنامه <b>{$app}</b> را از دکمه زیر نصب کنید.\n۲. در ربات، «سرویس‌های من» را باز کنید و <b>لینک اشتراک</b> را کپی کنید.\n۳. در برنامه، دکمه ➕ را بزنید و «افزودن از کلیپ‌بورد» را انتخاب کنید.\n۴. اشتراک را به‌روزرسانی کنید و دکمه اتصال را بزنید.{$extra}";
        foreach ([
            ['android', 'اتصال با v2rayNG', $steps('v2rayNG'), [['title' => 'دانلود v2rayNG', 'url' => 'https://github.com/2dust/v2rayNG/releases/latest']]],
            ['android', 'اتصال با Hiddify', $steps('Hiddify', "\n\n💡 این برنامه بهترین سرور را خودش انتخاب می‌کند."), [['title' => 'دانلود Hiddify', 'url' => 'https://github.com/hiddify/hiddify-app/releases/latest']]],
            ['ios', 'اتصال با Streisand', $steps('Streisand'), [['title' => 'دانلود از App Store', 'url' => 'https://apps.apple.com/app/streisand/id6450534064']]],
            ['windows', 'اتصال با Hiddify', $steps('Hiddify', "\n\n💡 در ویندوز، برنامه را با Run as administrator باز کنید تا همه برنامه‌ها از VPN استفاده کنند."), [['title' => 'دانلود Hiddify', 'url' => 'https://github.com/hiddify/hiddify-app/releases/latest']]],
            ['windows', 'اتصال با v2rayN', $steps('v2rayN'), [['title' => 'دانلود v2rayN', 'url' => 'https://github.com/2dust/v2rayN/releases/latest']]],
            ['macos', 'اتصال با Hiddify', $steps('Hiddify'), [['title' => 'دانلود Hiddify', 'url' => 'https://github.com/hiddify/hiddify-app/releases/latest']]],
            ['linux', 'اتصال با Hiddify', $steps('Hiddify'), [['title' => 'دانلود Hiddify', 'url' => 'https://github.com/hiddify/hiddify-app/releases/latest']]],
        ] as $i => [$os, $title, $body, $links]) {
            Tutorial::query()->create(['os' => $os, 'title' => $title, 'body' => $body, 'links' => $links, 'sort' => $i]);
        }
    }

    private function faq(): void
    {
        if (Faq::query()->withTrashed()->exists()) {
            return;
        }
        foreach ([
            ['بعد از پرداخت، سرویس کی تحویل داده می‌شود؟', 'پرداخت آنلاین بلافاصله تحویل داده می‌شود. در کارت به کارت، بعد از تأیید رسید سرویس همین‌جا برایتان فرستاده می‌شود.'],
            ['سرویس وصل نمی‌شود، چه کنم؟', "۱. اشتراک را در برنامه به‌روزرسانی کنید.\n۲. یک کانفیگ دیگر را امتحان کنید.\n۳. اینترنت گوشی را یک بار خاموش و روشن کنید.\n\nاگر باز هم وصل نشد، از بخش پشتیبانی تیکت بفرستید."],
            ['چطور حجم باقی‌مانده را ببینم؟', 'از منوی اصلی «سرویس‌های من» را باز کنید و سرویس خود را انتخاب کنید. حجم، زمان باقی‌مانده و تاریخ پایان نمایش داده می‌شود.'],
            ['تمدید چطور انجام می‌شود؟', 'در صفحه سرویس دکمه «تمدید» را بزنید. لینک اشتراک شما عوض نمی‌شود و لازم نیست چیزی را دوباره وارد کنید.'],
        ] as $i => [$question, $answer]) {
            Faq::query()->create(['question' => $question, 'answer' => $answer, 'sort' => $i]);
        }
    }

    private function tiers(): void
    {
        if (ResellerTier::query()->withTrashed()->exists()) {
            return;
        }
        foreach ([['برنزی', '🥉', '#b45309', 10, 3, 0], ['نقره‌ای', '🥈', '#94a3b8', 15, 4, 20_000_000], ['طلایی', '🥇', '#f59e0b', 20, 5, 60_000_000]] as $i => [$name, $emoji, $color, $discount, $commission, $min]) {
            ResellerTier::query()->create(['name' => $name, 'emoji' => $emoji, 'color' => $color, 'discount_percent' => $discount, 'commission_percent' => $commission, 'min_sales' => $min, 'sort' => $i]);
        }
    }
}
