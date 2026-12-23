#!/usr/bin/env bash
# نصب کامل روی یک سیستم‌عامل تمیز با systemd: بسته‌های واقعی، نصب‌کننده واقعی و همه دستورهای panalevps
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"' ERR
cd "$(dirname "$0")/../.."
export LC_ALL=C.UTF-8
fail() { echo "✘ $*"; exit 1; }
code() { curl -ks -o /dev/null -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1$2"; }
expect() { local got; got="$(code "$1" "$2")"; [[ " $3 " == *" $got "* ]] || fail "$1$2 → $got به‌جای $3"; echo "✔ $2 → $got"; }

apt-get update -qq && apt-get install -y -qq python3 iproute2 curl > /dev/null
nohup python3 tests/ci/telegram.py 9901 /tmp/telegram.log > /dev/null 2>&1 &
bash scripts/install.sh --package "$(ls "$PWD"/dist/panalevps-[0-9]*.zip)" --domain shop.example.com --brand 'فروشگاه آزمایشی' --admin boss --password 'Str0ng-Pass-2026' --telegram 55501 --token 1234567890:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA --telegram-api http://127.0.0.1:9901 --yes

echo '=== وضعیت بعد از نصب'
grep -q '"method": "setWebhook"' /tmp/telegram.log && echo '✔ وب‌هوک ثبت شد'
grep -q 'Str0ng-Pass-2026' /var/log/panalevps-install.log && fail 'رمز مدیر در لاگ نصب نوشته شده است'
expect shop.example.com /panel/login 200
expect shop.example.com /app/1 200
expect shop.example.com /up 200
for private in /.env /composer.json /artisan /storage/logs/laravel.log /vendor/autoload.php; do expect shop.example.com "$private" '403 404'; done
# نصب‌کننده بعد از نصب بسته می‌شود و کاربر را به سایت برمی‌گرداند
expect shop.example.com /install 302
[[ "$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: shop.example.com' http://127.0.0.1/)" == 301 ]] || fail 'http به https نمی‌رود'
sleep 3; supervisorctl status; [[ "$(supervisorctl status | grep -c RUNNING)" -ge 3 ]] || fail 'کارگرهای صف روشن نیستند'
systemctl is-active nginx mariadb supervisor "$(systemctl list-unit-files 'php8*-fpm.service' --no-legend | awk '{print $1; exit}')"
panalevps status
cd /var/www/panalevps
as() { runuser -u panalevps -- env HOME=/var/www/panalevps "$@"; }
PHP="$(ls /usr/bin/php8.? | tail -1)"
as "$PHP" artisan schedule:run | tail -5
as "$PHP" artisan panel:doctor | tail -25 || true
redis-cli ping
[[ "$(as "$PHP" -r 'require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("queue.default"), " ", config("cache.default");')" == 'redis redis' ]] || fail 'Redis استفاده نمی‌شود'
echo '=== ورود به پنل'
jar="$(mktemp)"; c() { curl -ks --resolve shop.example.com:443:127.0.0.1 -b "$jar" -c "$jar" "$@"; }
c -o /dev/null https://shop.example.com/panel/login
token="$(awk '$6 == "XSRF-TOKEN" {print $7}' "$jar" | python3 -c 'import sys,urllib.parse; print(urllib.parse.unquote(sys.stdin.read().strip()))')"
[[ "$(c -o /dev/null -w '%{http_code}' -H "X-XSRF-TOKEN: $token" -d 'email=boss&password=Str0ng-Pass-2026' https://shop.example.com/panel/login)" == 302 ]] || fail 'ورود مدیر کار نکرد'
[[ "$(c -o /dev/null -w '%{http_code}' https://shop.example.com/panel)" == 200 ]] || fail 'داشبورد باز نشد'
echo '✔ مدیر وارد شد و داشبورد باز شد'

echo '=== دستورهای مدیریت'
panalevps backup /root; backup="$(ls /root/backup-*.zip | tail -1)"
ASSUME_YES=1 panalevps restore "$backup"
panalevps restart
# گواهی Let's Encrypt برای example.com داده نمی‌شود؛ پس دامنه نباید عوض شود و سایت باید سالم بماند
if panalevps domain new.example.com; then fail 'دامنه بدون گواهی عوض شد'; fi
expect shop.example.com /panel/login 200
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=new.example.com -keyout /root/new.key -out /root/new.crt 2> /dev/null
panalevps domain new.example.com /root/new.crt /root/new.key
if panalevps ssl; then fail 'گرفتن گواهی باید رد می‌شد'; fi
expect new.example.com /panel/login 200
openssl s_client -connect 127.0.0.1:443 -servername new.example.com < /dev/null 2> /dev/null | openssl x509 -noout -subject | grep -q new.example.com || fail 'گواهی تازه روی سایت نیست'
grep -q 'https://new.example.com/bot/' /tmp/telegram.log || fail 'وب‌هوک به دامنه تازه نرفت'
panalevps admin boss | tail -3
sleep 3; [[ "$(supervisorctl status | grep -c RUNNING)" -ge 3 ]] || fail 'کارگرها بعد از راه‌اندازی دوباره روشن نشدند'
grep -h 'ERROR' storage/logs/*.log 2> /dev/null | cut -c1-300 | sort | uniq -c | head -10 || true
echo '=== حذف'
ASSUME_YES=1 panalevps uninstall
[[ ! -e /var/www/panalevps && ! -e /etc/panalevps && ! -e /usr/local/bin/panalevps ]] || fail 'چیزی از برنامه باقی ماند'
nginx -t
echo '✔ همه مرحله‌ها گذشت'
