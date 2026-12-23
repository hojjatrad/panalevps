#!/usr/bin/env bash
# نصب خودکار پنل فروش روی سرور؛ راهنما: install.sh --help یا docs/install-vps.md
set -Eeuo pipefail
export DEBIAN_FRONTEND=noninteractive LC_ALL=C.UTF-8

REPO="${PANALEVPS_REPO:-hojjatrad/panalevps}"
APP=/var/www/panalevps
CONF=/etc/panalevps
USER_NAME=panalevps
DB_NAME=panalevps
PHP_VERSION=8.3
DOMAIN='' PORT='' CERT='' KEY='' EMAIL='' BRAND='' ADMIN='' PASSWORD='' TELEGRAM='' TOKEN='' VERSION='' PACKAGE='' YES='' PROXIED='' TG_API='' TG_PROXY=''

red() { printf '\033[31m%s\033[0m\n' "$*"; }
green() { printf '\033[32m%s\033[0m\n' "$*"; }
yellow() { printf '\033[33m%s\033[0m\n' "$*"; }
step() { printf '\n\033[1;36m▶ %s\033[0m\n' "$*"; }
die() { red "✘ $*"; exit 1; }
trap 'red "✘ نصب در خط $LINENO متوقف شد. گزارش کامل: /var/log/panalevps-install.log"' ERR

usage() {
    cat <<'TXT'
نصب خودکار پنل فروش روی سرور: Ubuntu 22.04 / 24.04 و Debian 12 / 13

  bash <(curl -fsSL https://raw.githubusercontent.com/hojjatrad/panalevps/main/scripts/install.sh)

نصب بدون پرسش:
  install.sh --domain shop.example.com --admin admin --telegram 123456789 --token 123:ABC --yes

گزینه‌ها:
  --domain D        دامنه یا ساب‌دامنه‌ای که به همین سرور اشاره می‌کند
  --port P          پورت HTTPS: 443 یا 8443 یا 88؛ تلگرام پورت دیگری را قبول نمی‌کند (پیش‌فرض 443، و اگر اشغال باشد 8443)
  --cert F --key F  گواهی SSL آماده؛ بدون آن از Let's Encrypt گرفته می‌شود
  --email E         ایمیل برای هشدار انقضای SSL
  --brand N         نام فروشگاه
  --admin U         نام کاربری مدیر کل      --password P   رمز (خالی = تصادفی)
  --telegram ID     آیدی عددی تلگرام مدیر   --token T      توکن ربات
  --version V       نسخه مشخص؛ مثل 1.2.0    --package F    نصب از فایل ZIP همین سرور
  --telegram-api U  آدرس Local Bot API     --telegram-proxy U  پروکسی اتصال به تلگرام، برای سرور داخل ایران
  --yes             بدون پرسش
TXT
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain) DOMAIN="$2"; shift 2 ;; --port) PORT="$2"; shift 2 ;; --cert) CERT="$2"; shift 2 ;; --key) KEY="$2"; shift 2 ;; --email) EMAIL="$2"; shift 2 ;;
        --brand) BRAND="$2"; shift 2 ;; --admin) ADMIN="$2"; shift 2 ;; --password) PASSWORD="$2"; shift 2 ;; --telegram) TELEGRAM="$2"; shift 2 ;; --token) TOKEN="$2"; shift 2 ;;
        --version) VERSION="${2#v}"; shift 2 ;; --package) PACKAGE="$2"; shift 2 ;; --yes | -y) YES=1; shift ;;
        --telegram-api) TG_API="$2"; shift 2 ;; --telegram-proxy) TG_PROXY="$2"; shift 2 ;;
        -h | --help) usage; exit 0 ;;
        *) die "گزینه ناشناخته: $1" ;;
    esac
done

ask() { # ask متغیر «پرسش» پیش‌فرض
    local current="${!1}" answer
    [[ -n "$current" ]] && return
    if [[ -n "$YES" || ! -r /dev/tty ]]; then printf -v "$1" '%s' "${3:-}"; return; fi
    read -rp "$2${3:+ [$3]}: " answer < /dev/tty
    printf -v "$1" '%s' "${answer:-${3:-}}"
}
secret() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-24}"; }
busy() { ss -Hltn "sport = :$1" 2>/dev/null | grep -q .; }
owner() { ss -Hltnp "sport = :$1" 2>/dev/null | grep -o '"[^"]*"' | head -1 | tr -d '"'; }

[[ $EUID -eq 0 ]] || die 'این اسکریپت باید با کاربر root اجرا شود (sudo -i).'
. /etc/os-release
case "$ID:$VERSION_ID" in
    ubuntu:22.04 | ubuntu:24.04 | debian:12) ;;
    debian:13) PHP_VERSION=8.4 ;;
    *) die "سیستم‌عامل $PRETTY_NAME پشتیبانی نمی‌شود. Ubuntu 22.04 یا 24.04 یا Debian 12 لازم است." ;;
esac
[[ -f "$APP/storage/app/installed.lock" ]] && die 'پنل روی این سرور نصب است. برای مدیریت، دستور panalevps را اجرا کنید.'
touch /var/log/panalevps-install.log; chmod 600 /var/log/panalevps-install.log
exec > >(tee -a /var/log/panalevps-install.log) 2>&1

green 'نصب پنل فروش اشتراک VPN'
ask DOMAIN 'دامنه یا ساب‌دامنه (مثل shop.example.com)'
DOMAIN="${DOMAIN#http*://}"; DOMAIN="${DOMAIN%%/*}"; DOMAIN="${DOMAIN,,}"
[[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]] || die 'دامنه درست نیست. تلگرام و SSL به دامنه نیاز دارند و با آی‌پی کار نمی‌کنند.'
ask BRAND 'نام فروشگاه' 'فروشگاه VPN'
ask ADMIN 'نام کاربری مدیر کل' 'admin'
ask TELEGRAM 'آیدی عددی تلگرام شما (از @userinfobot؛ اختیاری)'
ask TOKEN 'توکن ربات از @BotFather (اختیاری)'

step 'بررسی پورت‌ها و دامنه'
if [[ -z "$PORT" ]]; then
    PORT=443
    if busy 443 && [[ "$(owner 443)" != nginx ]]; then
        # معمولاً پنل VPN یا خود Xray روی 443 است؛ پورت دیگری که تلگرام قبول دارد انتخاب می‌شود
        for candidate in 8443 88; do busy "$candidate" || { PORT=$candidate; break; }; done
        [[ "$PORT" == 443 ]] && die "پورت‌های 443، 8443 و 88 همه اشغال هستند."
        yellow "پورت 443 در اختیار «$(owner 443)» است؛ پنل روی پورت $PORT نصب می‌شود تا تداخلی پیش نیاید."
    fi
fi
[[ "$PORT" =~ ^(443|8443|88)$ ]] || die 'پورت باید 443 یا 8443 یا 88 باشد؛ تلگرام پورت دیگری را قبول نمی‌کند.'
if busy "$PORT" && [[ "$(owner "$PORT")" != nginx ]]; then die "پورت $PORT در اختیار «$(owner "$PORT")» است."; fi
http_free=1
if busy 80 && [[ "$(owner 80)" != nginx ]]; then http_free=''; fi
if [[ -z "$CERT" && -z "$http_free" ]]; then
    die "برای گرفتن SSL رایگان پورت 80 لازم است، ولی در اختیار «$(owner 80)» است. آن سرویس را موقتاً متوقف کنید یا گواهی خودتان را با --cert و --key بدهید."
fi
resolved="$(getent ahostsv4 "$DOMAIN" | awk '{print $1; exit}' || true)"
mine="$(ip -4 route get 1.1.1.1 2>/dev/null | grep -o 'src [0-9.]*' | cut -d' ' -f2 || true)"
if [[ -z "$resolved" ]]; then
    yellow "دامنه $DOMAIN هنوز به هیچ آی‌پی اشاره نمی‌کند. یک رکورد A به آی‌پی سرور ($mine) بسازید."
elif [[ -n "$mine" && "$resolved" != "$mine" ]]; then
    yellow "دامنه به $resolved اشاره می‌کند و آی‌پی این سرور $mine است. اگر Cloudflare روشن است اشکالی ندارد."
    PROXIED=1
fi

step 'نصب بسته‌ها'
apt-get update -qq
apt-get install -y -qq ca-certificates curl unzip gnupg lsb-release openssl > /dev/null
if ! apt-cache show "php$PHP_VERSION-fpm" > /dev/null 2>&1; then
    if [[ "$ID" == ubuntu ]]; then
        apt-get install -y -qq software-properties-common > /dev/null
        add-apt-repository -y ppa:ondrej/php > /dev/null
    else
        curl -fsSLo /usr/share/keyrings/sury-php.gpg https://packages.sury.org/php/apt.gpg
        echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/sury-php.list
    fi
    apt-get update -qq
fi
P="php$PHP_VERSION"
apt-get install -y -qq nginx mariadb-server redis-server supervisor certbot cron "$P-fpm" "$P-cli" "$P-mysql" "$P-curl" "$P-mbstring" "$P-xml" "$P-zip" "$P-gd" "$P-bcmath" "$P-intl" "$P-redis" > /dev/null
systemctl enable --now mariadb redis-server supervisor cron nginx > /dev/null 2>&1 || true
for _ in $(seq 1 20); do [[ "$(redis-cli ping 2> /dev/null || true)" == PONG ]] && break; sleep 0.5; done
green '✔ Nginx، PHP، MariaDB، Redis و Supervisor نصب شد.'

step 'دریافت برنامه'
id "$USER_NAME" > /dev/null 2>&1 || useradd --system --home-dir "$APP" --shell /usr/sbin/nologin "$USER_NAME"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
if [[ -z "$PACKAGE" ]]; then
    PACKAGE="$work/app.zip"
    api="https://api.github.com/repos/$REPO/releases/${VERSION:+tags/v}${VERSION:-latest}"
    release="$(curl -fsSL --retry 3 "$api" 2> /dev/null || true)"
    url="$(grep -o '"browser_download_url": *"[^"]*/panalevps-[0-9][^"/]*\.zip"' <<< "$release" | head -1 | cut -d'"' -f4 || true)"
    [[ -n "$url" ]] || die 'نسخه منتشرشده‌ای پیدا نشد یا GitHub در دسترس نیست. فایل ZIP را روی سرور بگذارید و با --package نصب کنید.'
    curl -fL --retry 3 --progress-bar -o "$PACKAGE" "$url"
    expected="$(curl -fsSL "$url.sha256" | cut -c1-64)"
    [[ "$(sha256sum "$PACKAGE" | cut -d' ' -f1)" == "$expected" ]] || die 'فایل دانلودشده سالم نیست (checksum یکی نیست).'
fi
mkdir -p "$APP" "$CONF"
unzip -q -o "$PACKAGE" -d "$APP"
[[ -f "$APP/artisan" && -d "$APP/vendor" ]] || die 'این فایل بسته نصب نیست (artisan و vendor لازم است).'
chown -R "$USER_NAME:$USER_NAME" "$APP"
find "$APP/storage" "$APP/bootstrap/cache" -type d -exec chmod 750 {} +
green "✔ نسخه $(cat "$APP/VERSION")"

step 'دیتابیس'
DB_PASSWORD="$(secret 28)"
mysql <<SQL
create database if not exists \`$DB_NAME\` character set utf8mb4 collate utf8mb4_unicode_ci;
create user if not exists '$DB_NAME'@'localhost' identified by '$DB_PASSWORD';
alter user '$DB_NAME'@'localhost' identified by '$DB_PASSWORD';
grant all privileges on \`$DB_NAME\`.* to '$DB_NAME'@'localhost';
flush privileges;
SQL
green '✔ دیتابیس و کاربر آن ساخته شد.'

step 'PHP و وب‌سرور'
memory="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
children=$((memory / 90)); ((children < 6)) && children=6; ((children > 80)) && children=80
SOCKET="/run/php/panalevps.sock"
cat > "/etc/php/$PHP_VERSION/fpm/pool.d/panalevps.conf" <<INI
[panalevps]
user = $USER_NAME
group = $USER_NAME
listen = $SOCKET
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = $children
pm.start_servers = $((children / 4 + 1))
pm.min_spare_servers = $((children / 6 + 1))
pm.max_spare_servers = $((children / 2))
pm.max_requests = 1000
request_terminate_timeout = 300
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
php_admin_value[max_execution_time] = 180
php_admin_value[expose_php] = Off
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.memory_consumption] = 160
php_admin_value[opcache.max_accelerated_files] = 20000
php_admin_value[opcache.revalidate_freq] = 2
INI
systemctl restart "php$PHP_VERSION-fpm"

ACME=/var/lib/panalevps/acme
mkdir -p "$ACME"; chmod 755 /var/lib/panalevps "$ACME"
site=/etc/nginx/sites-available/panalevps.conf
# اول فقط پورت 80 باز می‌شود تا گواهی گرفته شود، بعد سایت اصلی با SSL می‌آید
write_site() {
    local template="$APP/scripts/templates/nginx.conf"
    {
        if [[ -n "$http_free" ]]; then
            cat <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    location ^~ /.well-known/acme-challenge/ { root $ACME; default_type text/plain; try_files \$uri =404; }
    location / { return 301 https://\$host$([[ "$PORT" == 443 ]] || echo ":$PORT")\$request_uri; }
}
NGINX
        fi
        if [[ -n "$CERT" ]]; then
            # از Nginx 1.25.1 به بعد http2 دستور جدا دارد
            local listen='ssl http2' http2=''
            if printf '1.25.1\n%s\n' "$(nginx -v 2>&1 | grep -o '[0-9.]*$')" | sort -CV; then listen='ssl'; http2='\n    http2 on;'; fi
            sed -e "s#listen __PORT__;#listen $PORT $listen;#" -e "s#listen \[::\]:__PORT__;#listen [::]:$PORT $listen;#" -e "s#__DOMAIN__#$DOMAIN#" -e "s#__ROOT__#$APP#" -e "s#__SOCKET__#$SOCKET#" -e "s#__ACME__#$ACME#" \
                -e "s#^    server_tokens off;#    server_tokens off;$http2\n    ssl_certificate $CERT;\n    ssl_certificate_key $KEY;\n    ssl_protocols TLSv1.2 TLSv1.3;\n    ssl_session_cache shared:panalevps:10m;\n    ssl_session_timeout 1d;#" "$template"
        fi
    } > "$site"
    # روی سروری که IPv6 خاموش است، گوش دادن به [::] خطا می‌دهد
    [[ -e /proc/net/if_inet6 ]] || sed -i '/listen \[::\]/d' "$site"
    ln -sf "$site" /etc/nginx/sites-enabled/panalevps.conf
    nginx -t -q
    systemctl reload nginx || systemctl restart nginx
}
if [[ -z "$CERT" ]]; then
    write_site
    step 'گرفتن SSL از Let’s Encrypt'
    if certbot certonly --webroot -w "$ACME" -d "$DOMAIN" --non-interactive --agree-tos ${EMAIL:+--email "$EMAIL"} ${EMAIL:---register-unsafely-without-email} --deploy-hook 'systemctl reload nginx'; then
        CERT="/etc/letsencrypt/live/$DOMAIN/fullchain.pem"; KEY="/etc/letsencrypt/live/$DOMAIN/privkey.pem"
        systemctl enable --now certbot.timer > /dev/null 2>&1 || true
        green '✔ گواهی SSL گرفته شد و خودکار تمدید می‌شود.'
    else
        # بدون SSL هم نصب کامل می‌شود؛ بعد از درست شدن DNS با «panalevps ssl» گواهی گرفته می‌شود
        yellow 'گواهی SSL گرفته نشد. DNS دامنه را درست کنید و بعد دستور «panalevps ssl» را بزنید. فعلاً گواهی موقت ساخته می‌شود.'
        CERT="$CONF/temp.crt"; KEY="$CONF/temp.key"
        openssl req -x509 -newkey rsa:2048 -nodes -days 365 -subj "/CN=$DOMAIN" -keyout "$KEY" -out "$CERT" 2> /dev/null
    fi
fi
[[ -f "$CERT" && -f "$KEY" ]] || die 'فایل گواهی یا کلید SSL پیدا نشد.'
write_site
green "✔ سایت روی پورت $PORT آماده است."

step 'راه‌اندازی برنامه'
URL="https://$DOMAIN$([[ "$PORT" == 443 ]] || echo ":$PORT")"
PASSWORD="${PASSWORD:-$(secret 16)}"
as_app() { runuser -u "$USER_NAME" -- env HOME="$APP" "$@"; }
export INSTALL_DB_PASSWORD="$DB_PASSWORD" INSTALL_ADMIN_PASSWORD="$PASSWORD" INSTALL_BOT_TOKEN="$TOKEN"
cd "$APP"
as_app "php$PHP_VERSION" artisan panel:install --no-interaction --url="$URL" --brand="$BRAND" --db-host=localhost --db-name="$DB_NAME" --db-user="$DB_NAME" --admin="$ADMIN" ${TELEGRAM:+--telegram="$TELEGRAM"} ${PROXIED:+--proxied} ${TG_API:+--api-base="$TG_API"} ${TG_PROXY:+--proxy="$TG_PROXY"} --worker=supervisor
unset INSTALL_DB_PASSWORD INSTALL_ADMIN_PASSWORD INSTALL_BOT_TOKEN

step 'صف و کارهای دوره‌ای'
cores="$(nproc)"
worker() { # نام، صف، تعداد
    cat <<INI
[program:panalevps-$1]
command=/usr/bin/php$PHP_VERSION $APP/artisan queue:work --queue=$2 --sleep=1 --tries=3 --timeout=150 --max-time=3600 --max-jobs=2000
directory=$APP
user=$USER_NAME
environment=HOME="$APP"
numprocs=$3
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
startretries=20
stopasgroup=true
killasgroup=true
stopwaitsecs=160
redirect_stderr=true
stdout_logfile=/var/log/panalevps-worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3

INI
}
{ worker telegram telegram,default $((cores * 2 > 12 ? 12 : cores * 2)); worker jobs default,telegram $((cores > 4 ? 4 : cores < 2 ? 2 : cores)); } > /etc/supervisor/conf.d/panalevps.conf
supervisorctl reread > /dev/null; supervisorctl update > /dev/null
cat > /etc/cron.d/panalevps <<CRON
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $USER_NAME cd $APP && /usr/bin/php$PHP_VERSION artisan schedule:run > /dev/null 2>&1
CRON
chmod 644 /etc/cron.d/panalevps

# فایروال را روشن نمی‌کنیم چون ممکن است پورت‌های VPN بسته شوند؛ اگر روشن است فقط پورت‌های پنل باز می‌شود
if command -v ufw > /dev/null && ufw status 2> /dev/null | grep -q 'Status: active'; then
    ufw allow "$PORT/tcp" > /dev/null; [[ -n "$http_free" ]] && ufw allow 80/tcp > /dev/null
fi
cat > "$CONF/panel.conf" <<INI
APP=$APP
USER_NAME=$USER_NAME
PHP_VERSION=$PHP_VERSION
DOMAIN=$DOMAIN
PORT=$PORT
DB_NAME=$DB_NAME
CERT=$CERT
KEY=$KEY
EMAIL=$EMAIL
ACME=$ACME
INI
chmod 600 "$CONF/panel.conf"
install -m 755 "$APP/scripts/panalevps" /usr/local/bin/panalevps

trap - ERR
green "
══════════════════════════════════════════
  نصب کامل شد 🎉

  پنل:          $URL/panel
  نام کاربری:   $ADMIN
  رمز:          $PASSWORD

  مدیریت از ترمینال:  panalevps
══════════════════════════════════════════"
# رمز در فایل گزارش نمی‌ماند
sed -i "s/$PASSWORD/••••••••/g; s/$DB_PASSWORD/••••••••/g" /var/log/panalevps-install.log 2> /dev/null || true
