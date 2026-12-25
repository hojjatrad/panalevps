<div dir="rtl">

# نصب روی سرور مجازی

روی **Ubuntu 22.04**، **Ubuntu 24.04** یا **Debian 12** و با حداقل ۱ گیگابایت رم. سرور می‌تواند همانی باشد که پنل VPN روی آن است؛ پورت‌ها تداخل پیدا نمی‌کنند.

## نصب

1. یک رکورد **A** برای ساب‌دامنه (مثل `shop.example.com`) به آی‌پی سرور بسازید.
2. با کاربر root وارد شوید و بزنید:

<div dir="ltr">

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/hojjatrad/panalevps/main/scripts/install.sh)
```

</div>

دامنه، نام فروشگاه، نام کاربری مدیر، آیدی تلگرام و توکن ربات پرسیده می‌شود. Nginx، PHP، MariaDB، Redis، Supervisor و گواهی SSL خودکار نصب می‌شوند و در پایان آدرس و رمز پنل نشان داده می‌شود.

بدون پرسش:

<div dir="ltr">

```bash
bash install.sh --domain shop.example.com --admin admin --telegram 123456789 --token 123:ABC --yes
```

</div>

همه گزینه‌ها با `install.sh --help` دیده می‌شوند. چند مورد پرکاربرد:

| گزینه | کاربرد |
|---|---|
| `--port 8443` | وقتی 443 دست پنل VPN است. تلگرام فقط 443، 8443 و 88 را قبول می‌کند؛ اگر چیزی ننویسید، خود نصب‌کننده پورت خالی را پیدا می‌کند |
| `--cert` و `--key` | گواهی خودتان، مثلاً گواهی Origin کلادفلر |
| `--package file.zip` | نصب از فایلی که روی سرور گذاشته‌اید، بدون GitHub |
| `--telegram-proxy socks5h://host:port` | سرور داخل ایران |

برای گرفتن SSL رایگان، پورت 80 باید از بیرون باز باشد. اگر گواهی گرفته نشود، نصب با گواهی موقت کامل می‌شود و بعد از درست شدن DNS با `panalevps ssl` گواهی اصلی می‌گیرید.

فایروال را نصب‌کننده روشن نمی‌کند، چون ممکن است پورت‌های VPN بسته شوند. اگر `ufw` از قبل روشن باشد، فقط پورت‌های پنل در آن باز می‌شوند.

## مدیریت

دستور `panalevps` بدون چیزی، منو را باز می‌کند.

| دستور | کار |
|---|---|
| `panalevps status` | وضعیت سرویس‌ها و سلامت برنامه |
| `panalevps restart` | راه‌اندازی دوباره |
| `panalevps logs [app، worker، nginx، php]` | لاگ زنده |
| `panalevps update` | نصب نسخه تازه با بکاپ خودکار |
| `panalevps backup /root` | بکاپ کامل |
| `panalevps restore file.zip` | برگرداندن بکاپ؛ بکاپ هاست هم قبول است |
| `panalevps domain new.example.com` | عوض کردن دامنه. اول گواهی دامنه تازه گرفته می‌شود و اگر نشد، سایت روی دامنه قبلی می‌ماند |
| `panalevps admin NAME` | رمز تازه برای یک مدیر یا ساخت مدیر کل |
| `panalevps ssl` | گرفتن یا تمدید گواهی |
| `panalevps uninstall` | حذف کامل، با یک بکاپ آخر در `/root` |

## جابه‌جایی از هاست به سرور

در پنل قدیمی **بکاپ** ← ساخت و دانلود. روی سرور برنامه را نصب کنید، فایل را بفرستید و `panalevps restore backup.zip` بزنید. وب‌هوک ربات‌ها خودکار به آدرس تازه می‌رود.

## چه چیزی کجاست

| مسیر | چیست |
|---|---|
| `/var/www/panalevps` | برنامه |
| `/var/www/panalevps/.env` | تنظیمات و کلید رمزنگاری. از `APP_KEY` نسخه جدا نگه دارید |
| `/etc/panalevps/panel.conf` | تنظیمات دستور `panalevps` |
| `/var/log/panalevps-install.log` | گزارش نصب |
| `/var/log/panalevps-worker.log` | گزارش کارگرهای صف |

</div>
