<div dir="rtl">

# نصب با داکر

<div dir="ltr">

```bash
git clone https://github.com/hojjatrad/panalevps.git
cd panalevps
cp docker/example.env .env
nano .env                 # دامنه، رمز دیتابیس، توکن ربات و …
docker compose up -d
docker compose logs -f app
```

</div>

بار اول ایمیج ساخته می‌شود و چند دقیقه طول می‌کشد. اگر `ADMIN_PASSWORD` را خالی گذاشته باشید، رمز تصادفی در همین لاگ نوشته می‌شود.

چهار سرویس بالا می‌آید: برنامه (Nginx، PHP، کارگرهای صف و زمان‌بند)، MariaDB، Redis و Caddy که گواهی SSL را خودکار می‌گیرد و تمدید می‌کند.

**اگر 443 دست پنل VPN است:** در `.env` مقدار `HTTPS_PORT=8443` بگذارید. برای گرفتن گواهی، پورت 80 همچنان باید باز باشد.

## کارهای روزمره

<div dir="ltr">

```bash
docker compose exec -u www-data app php artisan panel:doctor          # بررسی سلامت
docker compose exec -u www-data app php artisan panel:backup --path   # بکاپ
docker compose exec -u www-data app php artisan panel:admin NAME      # رمز تازه مدیر
git pull && docker compose up -d --build                              # نسخه تازه
```

</div>

به‌روزرسانی از داخل پنل در داکر خاموش است، چون کد داخل ایمیج قرار دارد.

داده‌ها در Volume می‌مانند: `config` (فایل `.env` برنامه و کلید رمزنگاری)، `storage` (بکاپ و فایل‌ها)، `modules`، `db` و `redis`. دستور `docker compose down -v` همه آن‌ها را **پاک می‌کند**.

</div>
