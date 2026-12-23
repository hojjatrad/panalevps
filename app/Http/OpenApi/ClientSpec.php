<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

/** مستندات Client API. تست‌ها همه پاسخ‌های واقعی را با همین تعریف می‌سنجند، پس مستندات از کد عقب نمی‌ماند. */
final class ClientSpec
{
    private const INTRO = <<<'MD'
این API برای نرم‌افزار اختصاصی (اندروید، iOS، ویندوز و …) و مینی‌اپ تلگرام است.

**ورود:** نرم‌افزار با نام کاربری و رمزی که ربات هنگام تحویل سرویس می‌دهد وارد می‌شود و مینی‌اپ با `initData` تلگرام. توکن دسترسی را در سربرگ `Authorization: Bearer …` بفرستید.

- توکن دسترسی یک ساعت اعتبار دارد. با پاسخ `401` یک بار `auth/refresh` را صدا بزنید و درخواست را تکرار کنید.
- توکن تازه‌سازی ۶۰ روز اعتبار دارد و با هر استفاده عوض می‌شود؛ همیشه آخرین مقدار را ذخیره کنید.
- حساب یک سرویس (`scope: service`) فقط همان سرویس را می‌بیند و به کیف پول، فروشگاه و پشتیبانی دسترسی ندارد (`owner_only`).

**واحدها:** مبلغ‌ها تومان، حجم‌ها بایت و زمان‌ها ISO-8601 به وقت UTC هستند. `usage.total = 0` یعنی حجم نامحدود و `expires_at = null` یعنی زمان نامحدود یا هنوز شروع‌نشده (`on_hold`).

**خطاها:** متن `message` فارسی و قابل نمایش به کاربر است؛ برنامه باید بر اساس `error` تصمیم بگیرد.
MD;

    /** @return array<string,mixed> */
    public static function document(): array
    {
        $s = new Spec('Client API', '1.0', self::INTRO, url('api/client/v1'), ['type' => 'http', 'scheme' => 'bearer', 'description' => 'توکن دسترسی از auth/login یا auth/telegram']);
        self::schemas($s);
        $page = fn (string $key, string $ref): array => [$key => "#{$ref}[]"];

        $s->tag('ورود', 'ورود، تازه‌سازی توکن و دستگاه‌ها')->tag('حساب')->tag('سرویس‌ها', 'مصرف، انقضا، کانفیگ و مدیریت سرویس')->tag('فروشگاه', 'محصولات و سفارش')->tag('پرداخت', 'کیف پول و پرداخت')->tag('پشتیبانی')->tag('جایزه‌ها');

        $s->on('post', '/auth/login', ['tag' => 'ورود', 'summary' => 'ورود با نام کاربری و رمز', 'public' => true, 'returns' => '#Tokens',
            'body' => ['username' => 'string', 'password' => 'string', 'device_id' => 'string|شناسه ثابت دستگاه؛ ورود دوباره همان دستگاه جای تازه نمی‌گیرد', 'device_name?' => 'string?', 'platform?' => 'enum:android,ios,windows,macos,linux,tv,web?', 'app_version?' => 'string?', 'replace_device?' => 'integer?|شناسه دستگاهی که باید خارج شود (وقتی جای تازه نیست)'],
            'errors' => [401 => 'رمز اشتباه (bad_credentials)', 403 => 'ورود بسته است (disabled)', 409 => 'سقف دستگاه پر است (device_limit)؛ فهرست دستگاه‌ها در devices است', 429 => 'حساب پس از ۵ رمز اشتباه ۱۵ دقیقه قفل می‌شود (locked)'],
        ]);
        $s->on('post', '/auth/telegram', ['tag' => 'ورود', 'summary' => 'ورود مینی‌اپ', 'public' => true, 'body' => ['bot' => 'integer|شماره ربات در آدرس مینی‌اپ', 'init_data' => 'string|مقدار خام Telegram.WebApp.initData', 'recheck?' => 'boolean?|بررسی دوباره عضویت کانال‌ها'], 'returns' => ['access_token' => 'string', 'expires_in' => 'integer'],
            'errors' => [401 => 'امضا نامعتبر یا قدیمی (bad_init_data)', 403 => 'blocked، join_required (همراه channels)، captcha_required یا phone_required (همراه url)', 404 => 'ربات پیدا نشد', 503 => 'maintenance'],
        ]);
        $s->on('post', '/auth/refresh', ['tag' => 'ورود', 'summary' => 'تازه‌سازی توکن', 'public' => true, 'body' => ['refresh_token' => 'string'], 'returns' => '#Tokens', 'errors' => [401 => 'باید دوباره وارد شد']]);
        $s->on('post', '/auth/logout', ['tag' => 'ورود', 'summary' => 'خروج از این دستگاه']);
        $s->on('get', '/devices', ['tag' => 'ورود', 'summary' => 'دستگاه‌های واردشده', 'returns' => ['max' => 'integer?', 'devices' => '#Device[]']]);
        $s->on('delete', '/devices/{id}', ['tag' => 'ورود', 'summary' => 'خارج کردن یک دستگاه']);
        $s->on('get', '/logins', ['tag' => 'ورود', 'summary' => 'آخرین ورودهای موفق و ناموفق', 'returns' => ['logins' => [['success' => 'boolean', 'ip' => 'string?', 'user_agent' => 'string?', 'at' => 'datetime']]]]);

        $s->on('get', '/config', ['tag' => 'حساب', 'summary' => 'تنظیمات عمومی فروشگاه', 'description' => 'پیش از ورود هم در دسترس است.', 'public' => true, 'query' => ['bot?' => 'integer|خالی یعنی ربات اصلی'], 'errors' => [404 => 'ربات پیدا نشد'], 'returns' => [
            'bot' => 'integer', 'brand' => 'string', 'color' => 'string', 'logo' => 'uri?', 'support' => 'string?|آیدی تلگرام پشتیبانی', 'channel' => 'string?', 'bot_url' => 'uri', 'terms' => 'string?', 'maintenance' => 'boolean',
            'app' => ['min_version' => 'string?|پایین‌تر از این باید به‌روزرسانی شود', 'latest_version' => 'string?', 'download_url' => 'uri?'], 'wallet' => ['min' => 'integer', 'max' => 'integer', 'transfer' => 'boolean', 'gift_sale' => 'boolean'], 'renew_mode' => 'enum:reset,add|تمدید از نو یا اضافه شدن به باقی‌مانده', 'location_price' => 'integer',
        ]]);
        $s->on('get', '/me', ['tag' => 'حساب', 'summary' => 'مشخصات حساب', 'returns' => ['scope' => 'enum:owner,service', 'account' => '#Account?', 'user' => '#User?|فقط برای مالک']]);
        $s->on('put', '/password', ['tag' => 'حساب', 'summary' => 'تغییر رمز', 'description' => 'همه دستگاه‌های دیگر خارج می‌شوند و همین دستگاه توکن تازه می‌گیرد.', 'body' => ['current' => 'string', 'password' => 'string|حداقل ۸ نویسه با حرف انگلیسی و عدد'], 'returns' => '#Tokens']);
        $s->on('get', '/notices', ['tag' => 'حساب', 'summary' => 'اطلاعیه‌ها', 'returns' => $page('notices', 'Notice')]);
        $s->on('get', '/notifications', ['tag' => 'حساب', 'summary' => 'روشن و خاموش اعلان‌ها', 'returns' => ['notifications' => [['key' => 'string', 'label' => 'string', 'on' => 'boolean']]], 'errors' => [403 => 'owner_only']]);
        $s->on('put', '/notifications', ['tag' => 'حساب', 'summary' => 'تغییر یک اعلان', 'body' => ['key' => 'string', 'on' => 'boolean'], 'returns' => ['notifications' => [['key' => 'string', 'label' => 'string', 'on' => 'boolean']]], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/referral', ['tag' => 'حساب', 'summary' => 'لینک دعوت و درآمد آن', 'returns' => ['link' => 'uri', 'percent' => 'integer', 'first_only' => 'boolean', 'join_bonus' => 'integer', 'share_text' => 'string', 'invited' => 'integer', 'buyers' => 'integer', 'earned' => 'integer|تومان'], 'errors' => [403 => 'owner_only', 422 => 'دعوت از دوستان خاموش است (disabled)']]);

        $s->on('get', '/services', ['tag' => 'سرویس‌ها', 'summary' => 'فهرست سرویس‌ها', 'returns' => $page('services', 'Service')]);
        $s->on('get', '/servers', ['tag' => 'سرویس‌ها', 'summary' => 'سرورهای سرویس‌های فعال', 'description' => 'پینگ واقعی را خود برنامه از endpoints بگیرد؛ `ping_ms` پینگ از دید سرور فروشگاه است.', 'returns' => ['servers' => [['id' => 'integer', 'name' => 'string', 'location' => '#Location?', 'status' => 'string', 'ping_ms' => 'integer?', 'checked_at' => 'datetime?', 'service_ids' => 'integer[]', 'endpoints' => [['host' => 'string', 'port' => 'integer?', 'type' => 'string']]]]]]);
        $s->on('get', '/services/{id}', ['tag' => 'سرویس‌ها', 'summary' => 'جزئیات و مصرف لحظه‌ای', 'returns' => ['service' => '#ServiceDetail', 'stale' => 'boolean|پنل جواب نداد و عددها آخرین مقدار ثبت‌شده‌اند']]);
        $s->on('get', '/services/{id}/configs', ['tag' => 'سرویس‌ها', 'summary' => 'لینک اشتراک و کانفیگ‌ها', 'query' => ['qr?' => 'boolean|کیوآر لینک اشتراک هم برگردد'], 'returns' => ['subscription_url' => 'uri?', 'qr' => 'string?|تصویر PNG به شکل data URI', 'configs' => '#Config[]']]);
        $s->on('get', '/services/{id}/plans', ['tag' => 'سرویس‌ها', 'summary' => 'پلن‌های تمدید', 'returns' => ['current' => 'integer?', 'plans' => '#Product[]']]);
        foreach (['toggle' => ['روشن یا خاموش کردن', ['active' => 'boolean']], 'auto-renew' => ['تمدید خودکار از کیف پول', ['on' => 'boolean']], 'rename' => ['تغییر نام نمایشی', ['name' => 'string']], 'revoke' => ['تعویض لینک؛ لینک قبلی از کار می‌افتد', null]] as $action => [$summary, $body]) {
            $s->on('post', "/services/{id}/{$action}", array_filter(['tag' => 'سرویس‌ها', 'summary' => $summary, 'body' => $body, 'returns' => ['service' => '#ServiceDetail'], 'errors' => $action === 'auto-renew' ? [403 => 'owner_only'] : null]));
        }
        $s->on('get', '/services/{id}/protocols', ['tag' => 'سرویس‌ها', 'summary' => 'پروتکل‌های دیگری که سرویس می‌تواند به آن‌ها برود', 'returns' => ['protocols' => [['id' => 'integer', 'name' => 'string', 'protocol' => 'string?']]], 'errors' => [422 => 'اگر can.protocol در سرویس false باشد']]);
        $s->on('post', '/services/{id}/protocol', ['tag' => 'سرویس‌ها', 'summary' => 'تغییر پروتکل', 'description' => 'حجم، زمان و لینک اشتراک همان می‌ماند؛ کانفیگ‌های تکی قبلی از کار می‌افتند.', 'body' => ['protocol_id' => 'integer'], 'returns' => ['service' => '#ServiceDetail']]);
        $s->on('get', '/services/{id}/locations', ['tag' => 'سرویس‌ها', 'summary' => 'لوکیشن‌هایی که سرویس می‌تواند به آن‌ها برود', 'returns' => ['price' => 'integer', 'current' => '#Location?', 'locations' => [['server_id' => 'integer', 'name' => 'string', 'country' => 'string?']]], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/services/{id}/transfer', ['tag' => 'سرویس‌ها', 'summary' => 'انتقال سرویس به کاربر دیگر', 'body' => ['to' => 'string|آیدی عددی یا نام کاربری گیرنده'], 'errors' => [403 => 'owner_only']]);
        $s->on('delete', '/services/{id}', ['tag' => 'سرویس‌ها', 'summary' => 'حذف سرویس تمام‌شده', 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/services/{id}/account', ['tag' => 'سرویس‌ها', 'summary' => 'نام کاربری و رمز نرم‌افزار برای این سرویس', 'returns' => '#Credentials', 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/services/{id}/account', ['tag' => 'سرویس‌ها', 'summary' => 'ساخت رمز تازه، خروج دستگاه‌ها یا بستن ورود', 'body' => ['action' => 'enum:regenerate,logout,enable,disable'], 'returns' => '#Credentials', 'errors' => [403 => 'owner_only']]);

        $s->on('get', '/shop', ['tag' => 'فروشگاه', 'summary' => 'برندها، دسته‌ها و محصولات با قیمت همین کاربر', 'returns' => ['brands' => [['id' => 'integer', 'name' => 'string', 'description' => 'string?', 'color' => 'string?']], 'categories' => [['id' => 'integer', 'parent_id' => 'integer?', 'brand_id' => 'integer?', 'name' => 'string', 'emoji' => 'string?', 'description' => 'string?']], 'products' => '#Product[]'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/products/{id}', ['tag' => 'فروشگاه', 'summary' => 'یک محصول همراه لوکیشن‌ها', 'returns' => ['product' => '#Product'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/products/{id}/quote', ['tag' => 'فروشگاه', 'summary' => 'قیمت نهایی پیش از ثبت سفارش', 'description' => 'برای پلن دلخواه `gb` و `days` لازم است.', 'query' => ['quantity?' => 'integer', 'gb?' => 'integer', 'days?' => 'integer', 'coupon?' => 'string'], 'returns' => ['subtotal' => 'integer', 'discount' => 'integer', 'total' => 'integer', 'lines' => [['label' => 'string', 'amount' => 'integer']]], 'errors' => [403 => 'owner_only', 422 => 'مقدار خارج از محدوده یا کد تخفیف نامعتبر']]);
        $s->on('get', '/orders', ['tag' => 'فروشگاه', 'summary' => 'سفارش‌های اخیر', 'returns' => $page('orders', 'Order'), 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/orders', ['tag' => 'فروشگاه', 'summary' => 'ثبت سفارش', 'description' => 'سفارش پس از پرداخت انجام می‌شود. حساب یک سرویس فقط renew، volume و days همان سرویس را می‌تواند بفرستد.', 'status' => 201, 'returns' => ['order' => '#Checkout'], 'errors' => [403 => 'owner_only'], 'body' => [
            'type' => 'enum:new,renew,volume,days,location,gift_card', 'product_id?' => 'integer?|برای new لازم است؛ در renew خالی یعنی همان پلن', 'service_id?' => 'integer?|برای همه به‌جز new و gift_card', 'quantity?' => 'integer?', 'gb?' => 'integer?|پلن دلخواه', 'days?' => 'integer?|پلن دلخواه',
            'units?' => 'integer?|تعداد گیگ یا روز اضافه', 'location_id?' => 'integer?', 'server_id?' => 'integer?|مقصد تغییر لوکیشن', 'amount?' => 'integer?|مبلغ کارت هدیه', 'name?' => 'string?|نام دلخواه سرویس تازه', 'coupon?' => 'string?',
        ]]);
        $s->on('get', '/orders/{id}', ['tag' => 'فروشگاه', 'summary' => 'سفارش، مبلغ قابل پرداخت و روش‌های پرداخت', 'returns' => ['order' => '#Checkout']]);
        $s->on('get', '/orders/{id}/invoice', ['tag' => 'فروشگاه', 'summary' => 'فاکتور PDF', 'description' => 'فقط وقتی `has_invoice` در سفارش `true` است.', 'binary' => 'application/pdf']);
        $s->on('get', '/orders/{id}/invoice/link', ['tag' => 'فروشگاه', 'summary' => 'لینک موقت فاکتور', 'description' => 'لینک بدون توکن در مرورگر باز می‌شود و پس از یک ساعت از کار می‌افتد.', 'returns' => ['url' => 'uri', 'expires_in' => 'integer|ثانیه']]);
        $s->on('post', '/orders/{id}/coupon', ['tag' => 'فروشگاه', 'summary' => 'ثبت کد تخفیف؛ مقدار خالی آن را برمی‌دارد', 'body' => ['coupon?' => 'string?'], 'returns' => ['order' => '#Checkout'], 'errors' => [409 => 'سفارش دیگر باز نیست (order_closed)']]);
        $s->on('post', '/orders/{id}/pay', ['tag' => 'فروشگاه', 'summary' => 'پرداخت سفارش', 'description' => 'بدون `method_id` از کیف پول پرداخت می‌شود (پاسخ ۲۰۰ همراه order) و با `method_id` پرداخت تازه ساخته می‌شود (پاسخ ۲۰۱ همراه payment). بخشی از مبلغ که در کیف پول هست خودکار استفاده می‌شود.', 'body' => ['method_id?' => 'integer?'], 'returns' => ['order?' => '#Order', 'balance?' => 'integer?', 'payment?' => '#Payment'], 'errors' => [403 => 'owner_only', 409 => 'order_closed']]);
        $s->on('delete', '/orders/{id}', ['tag' => 'فروشگاه', 'summary' => 'لغو سفارش پرداخت‌نشده', 'errors' => [409 => 'order_closed']]);

        $s->on('get', '/wallet', ['tag' => 'پرداخت', 'summary' => 'موجودی، امتیاز و پرداخت‌های ناتمام', 'returns' => ['balance' => 'integer', 'credit' => 'integer|سقف خرید اعتباری', 'points' => '#Points?|اگر باشگاه مشتریان خاموش باشد خالی است', 'open_payments' => '#Payment[]'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/wallet/transactions', ['tag' => 'پرداخت', 'summary' => 'گردش کیف پول', 'query' => ['page?' => 'integer'], 'returns' => ['transactions' => '#Transaction[]', 'page' => 'integer', 'more' => 'boolean'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/wallet/methods', ['tag' => 'پرداخت', 'summary' => 'روش‌های پرداخت برای یک مبلغ', 'query' => ['amount' => 'integer|تومان'], 'returns' => ['methods' => '#Method[]'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/wallet/top-up', ['tag' => 'پرداخت', 'summary' => 'شارژ کیف پول', 'status' => 201, 'body' => ['amount' => 'integer', 'method_id' => 'integer'], 'returns' => ['payment' => '#Payment'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/wallet/gift', ['tag' => 'پرداخت', 'summary' => 'ثبت کد هدیه', 'body' => ['code' => 'string'], 'returns' => ['amount' => 'integer', 'balance' => 'integer'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/wallet/points', ['tag' => 'پرداخت', 'summary' => 'تبدیل امتیاز به موجودی', 'returns' => ['amount' => 'integer', 'balance' => 'integer'], 'errors' => [403 => 'owner_only', 422 => 'امتیاز کافی نیست']]);
        $s->on('post', '/wallet/transfer', ['tag' => 'پرداخت', 'summary' => 'انتقال موجودی به کاربر دیگر', 'body' => ['to' => 'string', 'amount' => 'integer', 'key' => 'string|کلید یکتای درخواست؛ تکرار همان کلید دو بار پول کم نمی‌کند'], 'returns' => ['balance' => 'integer', 'to' => 'string'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/payments/{id}', ['tag' => 'پرداخت', 'summary' => 'وضعیت پرداخت', 'returns' => ['payment' => '#Payment']]);
        foreach (['check' => ['بررسی دوباره از درگاه', null, null], 'receipt' => ['فرستادن عکس یا PDF رسید کارت‌به‌کارت', ['file' => 'any'], 'file'], 'txid' => ['ثبت شناسه تراکنش رمزارز', ['txid' => 'string'], null]] as $action => [$summary, $body, $file]) {
            $s->on('post', "/payments/{id}/{$action}", array_filter(['tag' => 'پرداخت', 'summary' => $summary, 'body' => $body, 'file' => $file, 'returns' => ['payment' => '#Payment', 'balance' => 'integer?']]));
        }
        $s->on('delete', '/payments/{id}', ['tag' => 'پرداخت', 'summary' => 'انصراف از پرداخت', 'description' => 'رسیدی که در حال بررسی است لغو نمی‌شود.', 'returns' => ['payment' => '#Payment', 'balance' => 'integer?']]);

        $s->on('get', '/tickets', ['tag' => 'پشتیبانی', 'summary' => 'تیکت‌ها و دپارتمان‌ها', 'returns' => ['tickets' => '#Ticket[]', 'departments' => [['id' => 'integer', 'name' => 'string']]], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/tickets', ['tag' => 'پشتیبانی', 'summary' => 'تیکت تازه', 'status' => 201, 'file' => 'file', 'body' => ['body?' => 'string?|متن یا فایل لازم است', 'department_id?' => 'integer?', 'service_id?' => 'integer?'], 'returns' => ['ticket' => '#TicketDetail'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/tickets/{id}', ['tag' => 'پشتیبانی', 'summary' => 'گفتگوی تیکت', 'returns' => ['ticket' => '#TicketDetail'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/tickets/{id}/messages', ['tag' => 'پشتیبانی', 'summary' => 'پاسخ به تیکت', 'file' => 'file', 'body' => ['body?' => 'string?'], 'returns' => ['ticket' => '#TicketDetail'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/tickets/{id}/close', ['tag' => 'پشتیبانی', 'summary' => 'بستن تیکت', 'returns' => ['ticket' => '#TicketDetail'], 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/tickets/{id}/rate', ['tag' => 'پشتیبانی', 'summary' => 'امتیاز به پشتیبانی', 'body' => ['stars' => 'integer|۱ تا ۵'], 'returns' => ['ticket' => '#TicketDetail'], 'errors' => [403 => 'owner_only']]);
        $s->on('get', '/help', ['tag' => 'پشتیبانی', 'summary' => 'آموزش‌ها و سؤالات متداول', 'returns' => ['systems' => [['key' => 'string', 'emoji' => 'string', 'name' => 'string']], 'tutorials' => [['id' => 'integer', 'os' => 'string', 'title' => 'string', 'html' => 'string?', 'links' => [['text?' => 'string?', 'url' => 'string']], 'media' => '#Media?']], 'faqs' => [['id' => 'integer', 'question' => 'string', 'html' => 'string']]]]);

        $s->on('get', '/rewards', ['tag' => 'جایزه‌ها', 'summary' => 'گردونه، قرعه‌کشی و جایزه عضویت', 'returns' => $page('rewards', 'Reward'), 'errors' => [403 => 'owner_only']]);
        $s->on('post', '/rewards/{id}/claim', ['tag' => 'جایزه‌ها', 'summary' => 'چرخاندن گردونه یا گرفتن جایزه عضویت', 'returns' => ['won' => 'boolean', 'prize' => 'string?', 'index' => 'integer?|جای جایزه روی گردونه (از صفر)', 'balance' => 'integer', 'reward' => '#Reward'], 'errors' => [403 => 'owner_only']]);

        return $s->toArray();
    }

    private static function schemas(Spec $s): void
    {
        $usage = ['used' => 'integer', 'total' => 'integer|صفر یعنی نامحدود', 'remaining' => 'integer?', 'percent' => 'number'];
        $service = [
            'id' => 'integer', 'name' => 'string', 'status' => 'enum:pending,active,on_hold,limited,expired,disabled,deleted', 'status_label' => 'string', 'is_active' => 'boolean', 'is_test' => 'boolean', 'auto_renew' => 'boolean', 'username' => 'string?|نام کاربر روی پنل VPN', 'disabled_by_support' => 'boolean',
            'product' => '#Named?', 'location' => '#Location?', 'usage' => $usage, 'time' => ['days' => 'integer', 'starts_at' => 'datetime?', 'expires_at' => 'datetime?', 'days_left' => 'integer?', 'percent' => 'number'], 'device_limit' => 'integer|صفر یعنی نامحدود', 'online' => 'boolean', 'online_at' => 'datetime?', 'synced_at' => 'datetime?',
        ];
        $order = [
            'id' => 'integer', 'code' => 'string', 'type' => 'enum:new,renew,volume,days,location,gift_card', 'title' => 'string', 'status' => 'enum:pending,paid,processing,completed,failed,cancelled,expired,refunded', 'status_label' => 'string', 'quantity' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer', 'total' => 'integer',
            'lines' => [['label' => 'string', 'amount' => 'integer']], 'coupon' => 'string?', 'accepts_coupon' => 'boolean', 'service_id' => 'integer?', 'has_invoice' => 'boolean|فاکتور PDF آماده است', 'created_at' => 'datetime', 'expires_at' => 'datetime?', 'paid_at' => 'datetime?',
        ];
        $ticket = ['id' => 'integer', 'subject' => 'string', 'status' => 'string', 'status_label' => 'string', 'department' => 'string?', 'rating' => 'integer?', 'updated_at' => 'datetime?', 'created_at' => 'datetime'];
        $s->schema('Tokens', ['access_token' => 'string', 'refresh_token' => 'string', 'expires_in' => 'integer|ثانیه'])
            ->schema('Named', ['id' => 'integer', 'name' => 'string'])->schema('Location', ['name' => 'string', 'country' => 'string?|کد دوحرفی کشور'])->schema('Media', ['type' => 'string?', 'url' => 'uri'])
            ->schema('Device', ['id' => 'integer', 'name' => 'string', 'platform' => 'string?', 'app_version' => 'string?', 'last_seen_at' => 'datetime?', 'last_seen' => 'string', 'current' => 'boolean'])
            ->schema('Account', ['username' => 'string', 'max_devices' => 'integer', 'service_id' => 'integer?'])
            ->schema('User', ['id' => 'uuid', 'name' => 'string', 'username' => 'string?', 'telegram_id' => 'string?', 'phone' => 'string?', 'balance' => 'integer', 'credit' => 'integer', 'points' => 'integer', 'reseller' => 'boolean', 'joined_at' => 'datetime', 'totals' => ['services' => 'integer', 'orders' => 'integer', 'spent' => 'integer']])
            ->schema('Credentials', ['username' => 'string', 'password' => 'string?|اگر نمایش دوباره رمز خاموش باشد خالی است', 'active' => 'boolean', 'max_devices' => 'integer', 'devices' => 'integer'])
            ->schema('Service', $service)
            ->schema('ServiceDetail', [...$service, 'subscription_url' => 'uri?', 'can' => ['renew' => 'boolean', 'auto_renew' => 'boolean', 'volume' => 'boolean', 'days' => 'boolean', 'toggle' => 'boolean', 'revoke' => 'boolean', 'location' => 'boolean', 'protocol' => 'boolean', 'transfer' => 'boolean', 'delete' => 'boolean', 'gb_price' => 'integer', 'day_price' => 'integer']])
            ->schema('Config', ['type' => 'string|vless، vmess، trojan، shadowsocks، hysteria2، wireguard، openvpn یا text', 'name' => 'string', 'config' => 'string', 'host' => 'string?', 'port' => 'integer?', 'is_file' => 'boolean|متن چندخطی که باید فایل شود'])
            ->schema('Product', [
                'id' => 'integer', 'category_id' => 'integer?', 'type' => 'enum:volume,time,unlimited,custom,test,static,manual', 'name' => 'string', 'description' => 'string?', 'volume' => 'integer', 'days' => 'integer', 'device_limit' => 'integer', 'price' => 'integer|قیمت نهایی برای همین کاربر', 'old_price' => 'integer?', 'sale_ends_at' => 'datetime?', 'stock' => 'integer?',
                'custom' => '#CustomPlan?', 'quantity_discounts' => [['min' => 'integer', 'percent' => 'integer']], 'locations?' => [['id' => 'integer', 'name' => 'string', 'country' => 'string?']],
            ])
            ->schema('CustomPlan', ['gb_price' => 'integer', 'day_price' => 'integer', 'min_gb' => 'integer', 'max_gb' => 'integer', 'min_days' => 'integer', 'max_days' => 'integer'])
            ->schema('Order', $order)
            ->schema('Checkout', [...$order, 'due' => 'integer|مبلغی که باید از درگاه پرداخت شود', 'pay_from_wallet' => 'boolean', 'methods' => '#Method[]'])
            ->schema('Method', ['id' => 'integer', 'gateway' => 'string', 'title' => 'string', 'emoji' => 'string?', 'fee' => 'integer', 'min' => 'integer?', 'max' => 'integer?'])
            ->schema('Payment', [
                'id' => 'integer', 'order_id' => 'integer?', 'gateway' => 'string', 'title' => 'string', 'status' => 'enum:pending,review,paid,failed,rejected,expired', 'status_label' => 'string', 'amount' => 'integer', 'fee' => 'integer', 'payable_rial' => 'integer|مبلغ دقیق واریز به ریال', 'reference' => 'string?', 'message' => 'string?', 'instructions' => 'string?',
                'expires_at' => 'datetime?', 'paid_at' => 'datetime?', 'created_at' => 'datetime', 'action' => '#PaymentAction?|کاری که کاربر باید انجام دهد',
            ])
            ->schema('PaymentAction', ['type' => 'enum:redirect,card,crypto,telegram_invoice', 'url?' => 'string?', 'number?' => 'string', 'holder?' => 'string', 'bank?' => 'string?', 'receipt_sent?' => 'boolean', 'address?' => 'string', 'amount?' => 'string|مقدار دقیق رمزارز', 'currency?' => 'string', 'network?' => 'string', 'memo?' => 'string?', 'needs_txid?' => 'boolean'])
            ->schema('Points', ['count' => 'integer', 'value' => 'integer|ارزش همه امتیازها به تومان', 'min' => 'integer|حداقل امتیاز برای تبدیل'])
            ->schema('Transaction', ['id' => 'integer', 'type' => 'string', 'type_label' => 'string', 'amount' => 'integer|منفی یعنی برداشت', 'balance_after' => 'integer', 'description' => 'string?', 'created_at' => 'datetime'])
            ->schema('Ticket', $ticket)
            ->schema('TicketDetail', [...$ticket, 'messages' => [['id' => 'integer', 'from' => 'enum:user,support', 'body' => 'string?', 'file' => '#File?', 'created_at' => 'datetime']]])->schema('File', ['type' => 'string?|photo، document، video، voice یا audio', 'url' => 'uri|لینک موقت (یک ساعت) که بدون توکن در مرورگر باز می‌شود'])
            ->schema('Notice', ['id' => 'integer', 'title' => 'string', 'body' => 'string?', 'level' => 'string', 'created_at' => 'datetime'])
            ->schema('Reward', ['id' => 'integer', 'type' => 'enum:wheel,join_reward,lottery', 'name' => 'string', 'description' => 'string?', 'ends_at' => 'datetime?', 'can_claim' => 'boolean', 'prizes?' => 'string[]', 'amount?' => 'integer', 'channel_url?' => 'uri', 'tickets?' => 'integer', 'min_order?' => 'integer', 'winners?' => 'integer']);
    }
}
