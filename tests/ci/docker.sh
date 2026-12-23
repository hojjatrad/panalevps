#!/usr/bin/env bash
# ساخت ایمیج، نصب خودکار، راه‌اندازی دوباره و ماندگاری داده‌ها با docker compose
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"; docker compose ps; docker compose logs --tail 60 app' ERR
cd "$(dirname "$0")/../.."
fail() { echo "✘ $*"; docker compose logs --tail 60 app; exit 1; }
nohup python3 tests/ci/telegram.py 9901 /tmp/telegram.log > /dev/null 2>&1 &
cp docker/example.env .env
gateway="$(docker network inspect bridge -f '{{(index .IPAM.Config 0).Gateway}}')"
sed -i 's/^DB_PASSWORD=$/DB_PASSWORD=ci-secret-42/; s/^ADMIN_PASSWORD=$/ADMIN_PASSWORD=Str0ng-Pass-2026/; s/^TELEGRAM_ID=$/TELEGRAM_ID=55501/; s/^BOT_TOKEN=$/BOT_TOKEN=1234567890:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/' .env
# حالت رایج: پورت 443 دست پنل VPN است
sed -i 's/^HTTPS_PORT=443$/HTTPS_PORT=8443/; s/^HTTP_PORT=80$/HTTP_PORT=8081/' .env
printf 'TELEGRAM_API_BASE=http://%s:9901\nCADDY_TLS=tls internal\n' "$gateway" >> .env
docker compose build --progress plain app 2>&1 | tail -40
docker compose up -d
site() { curl -ks -o /dev/null -w '%{http_code}' --resolve shop.example.com:8443:127.0.0.1 "https://shop.example.com:8443$1" || true; }
up() { for i in $(seq 1 90); do [[ "$(site /up)" == 200 ]] && return; sleep 2; done; fail 'سایت بالا نیامد'; }
up
docker compose logs app | head -40
[[ "$(site /panel/login)" == 200 ]] || fail 'صفحه ورود باز نشد'
[[ "$(site /app/1)" == 200 ]] || fail 'مینی‌اپ باز نشد'
for private in /.env /composer.json /vendor/autoload.php; do got="$(site $private)"; [[ "$got" == 403 || "$got" == 404 ]] || fail "$private → $got"; done
grep -q 'https://shop.example.com:8443/bot/' /tmp/telegram.log || fail 'وب‌هوک ثبت نشد'
art() { docker compose exec -T -u www-data app php artisan "$@"; }
docker compose exec -T app supervisorctl -c /app/docker/supervisord.conf status
sleep 65 # زمان‌بند باید حداقل یک بار اجرا شده باشد
art panel:doctor | tee /tmp/doctor.txt || true
grep -q 'redis' /tmp/doctor.txt || fail 'Redis استفاده نمی‌شود'
echo '=== راه‌اندازی دوباره؛ داده‌ها باید بمانند'
docker compose down
docker compose up -d
up
docker compose logs app | tail -15
docker compose exec -T app sh -c 'grep -c "^APP_KEY=base64" /data/.env'
art panel:backup
echo '✔ داکر کامل کار می‌کند'
