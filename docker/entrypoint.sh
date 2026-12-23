#!/usr/bin/env bash
# بار اول برنامه را نصب می‌کند و دفعه‌های بعد فقط دیتابیس را به نسخه تازه می‌رساند
set -Eeuo pipefail
cd /app
say() { printf '▶ %s\n' "$*"; }
as() { runuser -u www-data -- env HOME=/app/storage "$@"; }

# دستور دلخواه: docker compose run --rm app php artisan …
if [[ $# -gt 0 ]]; then exec runuser -u www-data -- "$@"; fi

for folder in app/public app/private app/backups app/tmp framework/cache/data framework/cache/locks framework/sessions framework/views logs; do mkdir -p "storage/$folder"; done
for module in modules.dist/*/; do rm -rf "modules/$(basename "$module")"; cp -a "$module" "modules/$(basename "$module")"; done
find /data storage modules bootstrap/cache ! -user www-data -exec chown www-data:www-data {} +
rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php storage/framework/down storage/framework/cache/redis-state.json

say 'انتظار برای دیتابیس'
for try in $(seq 1 60); do
    php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: 3306).";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]); } catch (Throwable $e) { fwrite(STDERR, getenv("LAST") ? $e->getMessage()."\n" : ""); exit(1); }' && break
    [[ $try -lt 60 ]] || { echo '✘ دیتابیس بعد از ۲ دقیقه هم آماده نشد.' >&2; exit 1; }
    sleep 2
done

if [[ ! -f storage/app/installed.lock ]]; then
    [[ -n "${DOMAIN:-}" ]] || { echo '✘ در فایل .env مقدار DOMAIN را بنویسید (مثل shop.example.com).' >&2; exit 1; }
    say 'نصب اولیه'
    INSTALL_DB_PASSWORD="$DB_PASSWORD" INSTALL_ADMIN_PASSWORD="${ADMIN_PASSWORD:-}" INSTALL_BOT_TOKEN="${BOT_TOKEN:-}" \
        runuser -u www-data --preserve-environment -- env HOME=/app/storage php artisan panel:install --no-interaction --proxied --worker=supervisor \
        --url="https://$DOMAIN$([[ "${HTTPS_PORT:-443}" == 443 ]] || echo ":$HTTPS_PORT")" --brand="${BRAND:-فروشگاه VPN}" \
        --db-host="$DB_HOST" --db-port="${DB_PORT:-3306}" --db-name="$DB_DATABASE" --db-user="$DB_USERNAME" --admin="${ADMIN_USER:-admin}" \
        ${TELEGRAM_ID:+--telegram="$TELEGRAM_ID"} ${TELEGRAM_API_BASE:+--api-base="$TELEGRAM_API_BASE"} ${TELEGRAM_PROXY:+--proxy="$TELEGRAM_PROXY"}
else
    say "به‌روزرسانی دیتابیس برای نسخه $(cat VERSION)"
    as php artisan migrate --force --no-interaction
fi
unset ADMIN_PASSWORD BOT_TOKEN
export TELEGRAM_WORKERS="${TELEGRAM_WORKERS:-3}" JOB_WORKERS="${JOB_WORKERS:-2}"
exec supervisord -c /app/docker/supervisord.conf
