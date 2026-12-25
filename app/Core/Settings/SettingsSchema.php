<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Panel\Field;

/** تعریف همه تنظیمات. ماژول‌ها با extend گروه یا فیلد اضافه می‌کنند. */
final class SettingsSchema
{
    /** تنظیم‌هایی که مدیر محدود به یک ربات (مثل نماینده) می‌تواند برای ربات خودش عوض کند؛ بقیه روی کل مجموعه یا هزینه‌ها اثر دارند. */
    public const PER_BOT = [
        'general.brand', 'general.support', 'general.channel', 'general.maintenance', 'bot.*', 'mini.*', 'shop.order_ttl', 'shop.choose_location', 'services.user_toggle', 'services.user_revoke', 'services.user_transfer', 'services.user_location', 'services.user_protocol', 'services.location_price', 'services.gb_price', 'services.day_price', 'services.auto_renew',
        'test.*', 'subscription.title', 'subscription.interval', 'wallet.*', 'payments.ttl', 'invoice.*', 'referral.*', 'loyalty.*', 'reseller.requests', 'notify.*',
    ];

    /** هویت فروشگاه. ربات نماینده (White Label) هیچ‌وقت این‌ها را از مجموعه اصلی به ارث نمی‌برد تا نام فروشنده اصلی دیده نشود. */
    public const IDENTITY = ['general.brand', 'general.support', 'general.channel', 'bot.terms', 'subscription.title', 'invoice.seller', 'invoice.note', 'notify.chat'];

    /** @var array<string, array{label:string,icon:string,color:string,fields:list<Field>}> */
    private array $groups;

    public function __construct()
    {
        $this->groups = [
            'general' => ['label' => 'عمومی', 'icon' => 'gear-six', 'color' => 'slate', 'fields' => [
                Field::text('general.brand', 'نام مجموعه')->default('فروشگاه VPN'),
                Field::text('general.support', 'آیدی پشتیبانی تلگرام')->ltr()->placeholder('@support'),
                Field::text('general.channel', 'کانال اطلاع‌رسانی')->ltr()->placeholder('@channel'),
                Field::toggle('general.maintenance', 'حالت تعمیرات')->help('ربات فقط به ادمین‌ها جواب می‌دهد.'),
                Field::image('appearance.logo', 'لوگوی پنل')->tab('ظاهر پنل'),
                Field::color('appearance.primary', 'رنگ اصلی پنل')->default('#6366f1')->tab('ظاهر پنل'),
            ]],
            'bot' => ['label' => 'رفتار ربات', 'icon' => 'robot', 'color' => 'sky', 'fields' => [
                Field::toggle('bot.forced_join', 'عضویت اجباری در کانال')->help('کانال‌ها را از بخش «کانال‌های اجباری» اضافه کنید.'),
                Field::toggle('bot.phone_required', 'ثبت شماره تلفن اجباری باشد'),
                Field::toggle('bot.phone_iran_only', 'فقط شماره ایران پذیرفته شود')->showIf('bot.phone_required', true),
                Field::toggle('bot.captcha', 'کپچا برای کاربران جدید'),
                Field::number('bot.rate_limit', 'حداکثر پیام هر کاربر در دقیقه')->default(40),
                Field::textarea('bot.terms', 'قوانین استفاده')->full(),
                Field::toggle('mini.enabled', 'مینی‌اپ روشن باشد')->default(true)->tab('مینی‌اپ')->help('نسخه تصویری ربات که داخل تلگرام باز می‌شود: خرید، مدیریت سرویس، کیف پول و پشتیبانی.'),
                Field::toggle('mini.menu', 'دکمه کنار کادر پیام')->default(true)->tab('مینی‌اپ')->showIf('mini.enabled', true)->help('اگر خاموش باشد، تلگرام به‌جای آن فهرست دستورها را نشان می‌دهد. برای دکمه داخل منو، در منوساز یک دکمه از نوع «مینی‌اپ» بسازید.'),
                Field::text('mini.button', 'متن این دکمه')->default('پنل من')->rules('max:30')->tab('مینی‌اپ')->showIf('mini.enabled', true),
            ]],
            'shop' => ['label' => 'فروش', 'icon' => 'storefront', 'color' => 'orange', 'fields' => [
                Field::number('shop.order_ttl', 'مهلت پرداخت سفارش')->suffix('دقیقه')->default(60),
                Field::toggle('shop.choose_location', 'کاربر لوکیشن را انتخاب کند')->default(true),
                Field::toggle('shop.auto_refund', 'اگر ساخت سرویس شکست خورد، پول خودکار به کیف پول برگردد')->default(true),
                Field::number('shop.provision_retries', 'تعداد تلاش برای ساخت سرویس')->default(3),
                Field::select('shop.balancing', 'روش تقسیم بار سرورها', ['least' => 'کمترین تعداد کاربر', 'weighted' => 'وزنی', 'random' => 'تصادفی'])->default('least'),
                Field::text('shop.username_prefix', 'پیشوند نام کاربر در پنل VPN')->ltr()->default('u')->rules('regex:/^[A-Za-z0-9_]{0,12}$/'),
            ]],
            'services' => ['label' => 'سرویس کاربران', 'icon' => 'package', 'color' => 'teal', 'fields' => [
                Field::toggle('services.user_toggle', 'کاربر بتواند سرویسش را خاموش و روشن کند')->default(true),
                Field::toggle('services.user_revoke', 'کاربر بتواند لینک را عوض کند')->default(true),
                Field::toggle('services.user_transfer', 'کاربر بتواند سرویس را به کاربر دیگر منتقل کند')->default(false),
                Field::toggle('services.user_location', 'کاربر بتواند لوکیشن را عوض کند')->default(false),
                Field::toggle('services.user_protocol', 'کاربر بتواند پروتکل را عوض کند')->default(false)->help('از بین اینباندهای روشن همان سرور؛ نامی که در بخش «اینباندها» گذاشته‌اید به کاربر نشان داده می‌شود.'),
                Field::money('services.location_price', 'هزینه تغییر لوکیشن')->default(0),
                Field::money('services.gb_price', 'قیمت هر گیگ حجم اضافه')->default(0)->help('صفر یعنی فروش حجم اضافه خاموش باشد.'),
                Field::money('services.day_price', 'قیمت هر روز زمان اضافه')->default(0),
                Field::select('services.renew_mode', 'هنگام تمدید', ['reset' => 'حجم و زمان از نو شروع شود', 'add' => 'به باقی‌مانده اضافه شود'])->default('reset'),
                Field::toggle('services.auto_renew', 'تمدید خودکار از کیف پول')->default(true),
                Field::number('services.delete_after', 'حذف سرویس منقضی از پنل بعد از')->suffix('روز')->default(0)->help('صفر یعنی هرگز'),
                Field::toggle('test.phone', 'برای سرویس تست شماره تلفن لازم باشد')->default(false)->tab('سرویس تست'),
                Field::number('test.min_age_hours', 'حداقل زمان عضویت در ربات')->suffix('ساعت')->default(0)->tab('سرویس تست'),
            ]],
            'subscription' => ['label' => 'لینک اشتراک', 'icon' => 'link', 'color' => 'cyan', 'fields' => [
                Field::toggle('subscription.proxy', 'لینک اشتراک روی دامنه خودتان')->default(true)->help('با عوض شدن سرور، لینک کاربر تغییر نمی‌کند.'),
                Field::text('subscription.domain', 'دامنه لینک اشتراک')->ltr()->placeholder('https://sub.example.com')->rules('url'),
                Field::text('subscription.title', 'عنوان در برنامه کاربر'),
                Field::number('subscription.interval', 'فاصله به‌روزرسانی')->suffix('ساعت')->default(12),
            ]],
            'credentials' => ['label' => 'نرم‌افزار اختصاصی', 'icon' => 'device-mobile', 'color' => 'violet', 'fields' => [
                Field::toggle('credentials.enabled', 'ساخت نام کاربری و رمز همراه هر سرویس')->default(true),
                Field::select('credentials.mode', 'نوع حساب', ['service' => 'حساب جدا برای هر سرویس', 'user' => 'یک حساب برای همه سرویس‌ها'])->default('service')->help('حساب جدا فقط همان سرویس را می‌بیند و به کیف پول مشتری دسترسی ندارد؛ پس می‌شود آن را به فرد دیگری داد.'),
                Field::text('credentials.pattern', 'الگوی نام کاربری')->ltr()->default('vpn{number}')->help('{number} عدد تصادفی و {letters} حروف تصادفی است.')->rules('regex:/\{(number|letters)\}/'),
                Field::select('credentials.storage', 'نمایش دوباره رمز', ['encrypted' => 'رمز قابل نمایش باشد (رمزنگاری‌شده)', 'reset' => 'فقط ساخت رمز جدید'])->default('encrypted'),
                Field::number('credentials.max_devices', 'حداکثر دستگاه همزمان')->default(2),
                Field::text('app.latest_version', 'آخرین نسخه نرم‌افزار')->ltr()->placeholder('1.4.0')->tab('به‌روزرسانی برنامه'),
                Field::text('app.min_version', 'کمترین نسخه مجاز')->ltr()->placeholder('1.2.0')->tab('به‌روزرسانی برنامه')->help('برنامه‌های قدیمی‌تر از این نسخه، کاربر را به به‌روزرسانی مجبور می‌کنند.'),
                Field::text('app.download_url', 'لینک دانلود برنامه')->ltr()->placeholder('https://example.com/app')->rules('url')->tab('به‌روزرسانی برنامه'),
            ]],
            'payments' => ['label' => 'پرداخت و کیف پول', 'icon' => 'wallet', 'color' => 'emerald', 'fields' => [
                Field::money('wallet.min', 'حداقل شارژ کیف پول')->default(10000),
                Field::money('wallet.max', 'حداکثر شارژ کیف پول')->default(50000000),
                Field::toggle('wallet.transfer', 'انتقال موجودی بین کاربران'),
                Field::toggle('wallet.gift_sale', 'فروش کارت هدیه به کاربران')->default(true),
                Field::number('payments.ttl', 'مهلت پرداخت')->suffix('دقیقه')->default(30),
                Field::toggle('invoice.enabled', 'فاکتور PDF برای مشتری')->default(true)->tab('فاکتور')->help('مشتری فاکتور سفارش پرداخت‌شده را از ربات و برنامه دریافت می‌کند.'),
                Field::textarea('invoice.seller', 'مشخصات فروشنده')->full()->tab('فاکتور')->placeholder('نشانی، تلفن، شناسه ملی یا کد اقتصادی'),
                Field::textarea('invoice.note', 'متن پایین فاکتور')->full()->tab('فاکتور')->placeholder('از خرید شما سپاسگزاریم.'),
                Field::select('rates.mode', 'نرخ ارز', ['auto' => 'خودکار از صرافی‌ها', 'manual' => 'دستی'])->default('auto')->tab('نرخ ارز'),
                Field::decimal('rates.margin', 'حاشیه سود روی نرخ')->suffix('درصد')->default(0)->tab('نرخ ارز'),
                Field::money('rates.usdt', 'نرخ دستی تتر')->default(0)->tab('نرخ ارز')->help('وقتی حالت دستی است یا صرافی‌ها در دسترس نیستند.'),
            ]],
            'referral' => ['label' => 'زیرمجموعه‌گیری', 'icon' => 'users-three', 'color' => 'pink', 'fields' => [
                Field::toggle('referral.enabled', 'زیرمجموعه‌گیری فعال باشد')->default(true),
                Field::number('referral.percent', 'پورسانت از هر خرید')->suffix('درصد')->default(10)->rules('max:100'),
                Field::toggle('referral.first_only', 'فقط از خرید اول')->default(false),
                Field::money('referral.join_bonus', 'هدیه دعوت‌کننده برای هر عضو')->default(0)->help('پس از اولین خرید عضو جدید پرداخت می‌شود تا عضویت جعلی سودی نداشته باشد.'),
            ]],
            'loyalty' => ['label' => 'باشگاه مشتریان', 'icon' => 'star', 'color' => 'yellow', 'fields' => [
                Field::toggle('loyalty.enabled', 'امتیاز وفاداری فعال باشد')->default(false),
                Field::money('loyalty.per', 'به ازای هر چند تومان خرید، یک امتیاز')->default(10000)->rules('min:1'),
                Field::money('loyalty.value', 'ارزش هر امتیاز هنگام تبدیل')->default(200),
                Field::number('loyalty.min', 'حداقل امتیاز برای تبدیل')->default(100),
            ]],
            'reseller' => ['label' => 'نمایندگی', 'icon' => 'handshake', 'color' => 'orange', 'fields' => [
                Field::toggle('reseller.requests', 'کاربر بتواند از ربات درخواست نمایندگی بدهد')->default(true),
                Field::textarea('reseller.intro', 'متن معرفی نمایندگی')->full()->help('در صفحه درخواست نمایندگی ربات دیده می‌شود.'),
                Field::toggle('reseller.auto_tier', 'سطح نماینده با فروش خودکار بالا برود')->default(true),
                Field::toggle('reseller.api', 'نماینده بتواند از ربات کلید API بگیرد')->default(true)->help('با این کلید، سایت یا برنامه نماینده با قیمت نمایندگی سفارش ثبت می‌کند و مبلغ از کیف پول او کم می‌شود.'),
            ]],
            'notify' => ['label' => 'اعلان‌ها', 'icon' => 'bell', 'color' => 'amber', 'fields' => [
                Field::text('notify.chat', 'آیدی عددی گروه یا کانال ادمین')->ltr()->placeholder('-1001234567890'),
                Field::toggle('notify.topics', 'تاپیک جدا برای هر نوع اعلان')->help('گروه باید Topics داشته باشد و ربات ادمین آن باشد. تاپیک‌ها خودکار ساخته می‌شوند.'),
                Field::number('notify.volume_percent', 'یادآوری حجم، وقتی مصرف رسید به')->suffix('درصد')->default(80)->tab('یادآور کاربران')->rules('max:100'),
                Field::number('notify.days_before', 'یادآوری زمان، چند روز مانده')->default(3)->tab('یادآور کاربران'),
                Field::number('notify.abandoned', 'یادآوری سبد رهاشده بعد از')->suffix('دقیقه')->default(30)->tab('یادآور کاربران')->help('صفر یعنی خاموش'),
            ]],
            'security' => ['label' => 'امنیت', 'icon' => 'shield-check', 'color' => 'rose', 'fields' => [
                Field::toggle('security.force_2fa', 'ورود دومرحله‌ای برای همه مدیران اجباری باشد'),
                Field::tags('security.panel_ips', 'فقط این آی‌پی‌ها به پنل دسترسی داشته باشند')->help('خالی یعنی بدون محدودیت. CIDR هم قبول است.')->with('ltr', true),
                Field::toggle('api.docs', 'مستندات API برای همه باز باشد')->default(true)->tab('مستندات API')->help('اگر خاموش باشد، صفحه /docs فقط برای مدیران واردشده باز می‌شود.'),
                Field::secret('sms.secret', 'کلید وب‌هوک پیامک بانک')->tab('پیامک بانک')->help('برنامه انتقال پیامک باید این کلید را در هدر X-Sms-Token بفرستد.'),
            ]],
            'backup' => ['label' => 'بکاپ', 'icon' => 'cloud-arrow-up', 'color' => 'indigo', 'fields' => [
                Field::toggle('backup.enabled', 'بکاپ خودکار')->default(true),
                Field::number('backup.hours', 'هر چند ساعت')->default(24),
                Field::number('backup.keep', 'تعداد نسخه‌های نگهداری‌شده')->default(7),
                Field::text('backup.chat', 'ارسال به کانال خصوصی تلگرام')->ltr()->placeholder('-1001234567890'),
                Field::secret('backup.password', 'رمز فایل بکاپ')->help('بکاپ شامل اطلاعات کاربران و کلیدهاست. اگر به تلگرام می‌فرستید حتماً رمز بگذارید.'),
            ]],
        ];
    }

    /** @param list<Field> $fields */
    public function extend(string $group, string $label, string $icon, string $color, array $fields): void
    {
        if (isset($this->groups[$group])) {
            $this->groups[$group]['fields'] = [...$this->groups[$group]['fields'], ...$fields];
        } else {
            $this->groups[$group] = ['label' => $label, 'icon' => $icon, 'color' => $color, 'fields' => $fields];
        }
    }

    /** @return array<string, array{label:string,icon:string,color:string,fields:list<Field>}> */
    public function groups(): array
    {
        return $this->groups;
    }

    public static function editablePerBot(string $key): bool
    {
        foreach (self::PER_BOT as $pattern) {
            if ($pattern === $key || (str_ends_with($pattern, '.*') && str_starts_with($key, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    public function field(string $key): ?Field
    {
        foreach ($this->groups as $group) {
            foreach ($group['fields'] as $field) {
                if ($field->name === $key) {
                    return $field;
                }
            }
        }

        return null;
    }
}
