<div dir="rtl">

# راهنمای توسعه

PHP 8.3، Laravel 13، Inertia 3 با Vue 3، Tailwind 4 و PHPUnit 12.

## اجرا روی سیستم خودتان

<div dir="ltr">

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
# در .env:  APP_INSTALLED=true  APP_ENV=local  DB_CONNECTION=sqlite  DB_DATABASE=/path/database/database.sqlite  QUEUE_CONNECTION=sync
php artisan migrate --seed
php artisan db:seed --class=DemoSeeder        # داده نمایشی؛ ورود: admin / demo123456
npm run build && php artisan serve            # یا npm run dev
```

</div>

پوشه `public/assets` عمداً داخل مخزن است تا روی هاست بدون Node هم کار کند. بعد از هر تغییر در `resources/js` یا `resources/css` دستور `npm run build` را بزنید.

## نقشه کد

| مسیر | چیست |
|---|---|
| `app/Core` | تنظیمات، ماژول‌ها، رویدادها، مجوزها، تشخیص محیط |
| `app/Services` | منطق کسب‌وکار. ربات، پنل، مینی‌اپ و API همه از همین‌جا می‌گذرند |
| `app/Services/Orders` | قیمت، سفارش، پرداخت. `Storefront` و `Checkout` قانون‌های مشترک خرید هستند |
| `app/Services/Vpn` | ساخت و مدیریت سرویس؛ `SelfCare` کارهایی که خود مشتری اجازه دارد |
| `app/Vpn` و `modules/Panel*` | قرارداد `Driver`، تشخیص خودکار و درایور هر پنل |
| `app/Payments` و `modules/Gateway*` | قرارداد `Gateway` و درگاه‌ها |
| `app/Panel` | تعریف موجودیت‌ها. فرم، فهرست، سطل زباله، تاریخچه، خروجی، REST API و پنل داخل ربات همگی از همین تعریف ساخته می‌شوند |
| `app/Telegram` | مسیریاب دکمه‌ها، پردازش آپدیت و هندلرها |
| `resources/js/pages`، `resources/js/mini` | پنل وب و مینی‌اپ |

### چند قانون که نباید شکسته شوند

- موجودی کاربر **فقط** با `WalletService` و با کلید یکتا (idempotency) عوض می‌شود.
- پول فقط وقتی حساب می‌شود که API درگاه یا وب‌هوک امضاشده آن را تأیید کند؛ پاسخ مرورگر کافی نیست.
- هر کاری که مشتری روی سرویس می‌کند، اجازه‌اش در `SelfCare` بررسی می‌شود، نه در ربات یا API.
- مدیری که `bot_ids` دارد فقط ربات‌های خودش را می‌بیند.
- مبلغ‌ها عدد صحیح تومان، حجم‌ها بایت و زمان‌ها UTC هستند.
- دکمه تلگرام: `فعل:پارامتر:پارامتر` و حداکثر ۶۴ بایت.

خواندن بیشتر داده‌ها در سرویس‌ها مستقیم با Eloquent است و Repository فقط برای پرس‌وجوهای مشترک ربات و API (`app/Repositories`) استفاده شده است.

## ساخت ماژول

هر درگاه، پنل یا امکان یک پوشه در `modules/` با `module.json` است. با ZIP هم از پنل نصب می‌شود و به Composer نیاز ندارد.

<div dir="ltr">

```json
{
  "id": "gateway-example",
  "name": "درگاه نمونه",
  "version": "1.0.0",
  "type": "gateway",
  "core": ">=1.0.0",
  "namespace": "Modules\\GatewayExample\\",
  "gateways": ["Modules\\GatewayExample\\Example"],
  "panels": [],
  "provider": null,
  "license": null
}
```

</div>

- **درگاه:** کلاسی از `App\Payments\Gateway` با `start` (شروع پرداخت) و `verify` (پرسیدن نتیجه از خود درگاه).
- **پنل VPN:** کلاسی از `App\Vpn\Driver` با `authenticate`، `createUser`، `getUser`، `updateUser`، `setEnabled` و `deleteUser`، و برای تشخیص خودکار `probes` و `fingerprint`.
- **امکان تازه:** یک ServiceProvider در `provider`. از آنجا مسیر، دستور، بخش پنل (`ResourceRegistry`)، دکمه ربات (`BotRouter`)، تنظیمات (`SettingsSchema::extend`) و رویداد ثبت می‌شود.
- **دیتابیس:** فایل‌های `database/migrations` ماژول هنگام روشن شدن اجرا می‌شوند.
- **ماژول پولی:** در `license` یک آدرس HTTPS بگذارید. پنل `{module, version, key, domain}` را POST می‌کند و `{"valid": true, "expires_at": "…", "message": "…"}` می‌خواهد.

### رویدادها

`app(App\Core\Hooks\Hooks::class)->on('order.completed', fn ($order, $services) => …)`

`order.paid`، `order.completed`، `order.failed`، `order.refunded`، `payment.paid`، `payment.receipt`، `payment.rejected`، `service.status_changed`، `server.status`، `server.migrated`، `ticket.opened`، `ticket.user_replied`، `ticket.answered`، `ticket.closed`، `user.registered`، `wallet.changed`، `reseller.requested`، `reseller.approved`، `reseller.upgraded`، `settings.changed`، و فیلتر `price.unit` برای تغییر قیمت.

### ماژول رسمی

یک Release با برچسب `modules` بسازید و کنار ZIP ماژول‌ها فایل `index.json` بگذارید. پنل‌ها آن را در صفحه «ماژول‌ها» نشان می‌دهند و فقط با `sha256` درست نصب می‌کنند:

<div dir="ltr">

```json
{"modules": [{"id": "gateway-example", "name": "…", "version": "1.0.0", "core": ">=1.0.0", "zip": "https://…/gateway-example.zip", "sha256": "…"}]}
```

</div>

## تست

<div dir="ltr">

```bash
php vendor/bin/phpunit          # SQLite؛ برای MySQL متغیرهای DB_* را بدهید
php vendor/bin/phpstan analyse  # سطح 8
php vendor/bin/pint --test
```

</div>

تست‌ها هیچ تماس واقعی با شبکه ندارند. `tests/Support/TelegramSimulator.php` قانون‌های تلگرام (طول متن، تگ HTML، طول دکمه) را بررسی می‌کند و `ApiTestCase` هر پاسخ API را با مستندات OpenAPI می‌سنجد.

در GitHub Actions علاوه بر این‌ها، روی ماشین واقعی اجرا می‌شود:

| فایل | چه چیزی را می‌آزماید |
|---|---|
| `tests/ci/hosting.sh` | هاست اشتراکی: Apache، فایل‌ها داخل `public_html`، بدون `proc_open` |
| `tests/ci/vps.sh` | نصب‌کننده سرور روی Ubuntu 22.04، 24.04 و Debian 12 و همه دستورهای `panalevps` |
| `tests/ci/docker.sh` | Docker Compose |
| `tests/ci/woocommerce.sh` | وردپرس، ووکامرس و مرزبان واقعی |
| `tests/ci/panels.sh` | هر درایور روی نسخه واقعی همان پنل؛ سرویس‌های SSH با اتصال واقعی کلاینت |

## انتشار نسخه

1. شماره تازه را در `VERSION` و تغییرها را زیر `## <نسخه>` در `CHANGELOG.md` بنویسید.
2. به شاخه `main` برسانید.

کار `Release` بسته نصب، افزونه وردپرس و checksum را می‌سازد و در Releases منتشر می‌کند. اگر آن نسخه از قبل منتشر شده باشد، کاری نمی‌کند. نسخه‌ای مثل `1.2.0-beta.1` آزمایشی منتشر می‌شود و فقط پنل‌های کانال beta آن را می‌بینند.

**امضا (پیشنهادی):** `php scripts/sign.php keygen` یک جفت کلید می‌سازد. `RELEASE_KEY` را در Secrets مخزن و `UPDATE_PUBLIC_KEY` را در `.env` نصب‌ها بگذارید؛ از آن به بعد پنل‌ها بسته بدون امضا را نصب نمی‌کنند.

سند دیتابیس با `php scripts/erd.php > docs/database.md` تازه می‌شود.

</div>
