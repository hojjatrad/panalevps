#!/usr/bin/env bash
# وردپرس و ووکامرس واقعی، مرزبان واقعی و خود برنامه کنار هم
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"; tail -20 "$root"/storage/logs/*.log 2>/dev/null | cut -c1-400; docker logs --tail 15 marzban 2>&1 | cut -c1-300' ERR
root="$(cd "$(dirname "$0")/../.." && pwd)"; cd "$root"
export PANEL_URL=http://127.0.0.1:8100
nohup python3 tests/ci/telegram.py 9901 /tmp/telegram.log > /dev/null 2>&1 &
docker run -d --name marzban --network host -e UVICORN_HOST=127.0.0.1 -e UVICORN_PORT=18000 -e SUDO_USERNAME=admin -e SUDO_PASSWORD=Marz-Pass-1 gozargah/marzban:v0.8.4 > /dev/null
docker run -d --name wpdb -p 3308:3306 -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wp mariadb:11.4 > /dev/null

echo '=== برنامه'
cat > .env <<ENV
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_ENV=production
APP_URL=$PANEL_URL
APP_INSTALLED=true
DB_CONNECTION=sqlite
DB_DATABASE=/tmp/shop.sqlite
CACHE_STORE=file
SESSION_DRIVER=file
QUEUE_CONNECTION=sync
SESSION_SECURE_COOKIE=false
TELEGRAM_API_BASE=http://127.0.0.1:9901
ALLOW_PRIVATE_WEBHOOKS=true
ENV
touch /tmp/shop.sqlite
php artisan migrate --force --seed | tail -2
for i in $(seq 1 60); do curl -s -o /dev/null http://127.0.0.1:18000/dashboard/ && break; sleep 2; done
SHOP="$(php tests/ci/shop.php http://127.0.0.1:18000 admin Marz-Pass-1 'http://127.0.0.1:8200/?rest_route=/panalevps/v1/webhook')"; export SHOP
PHP_CLI_SERVER_WORKERS=6 nohup php artisan serve --host 127.0.0.1 --port 8100 --no-reload > /tmp/serve.log 2>&1 &

echo '=== وردپرس'
for i in $(seq 1 60); do docker exec wpdb healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1 && break; sleep 2; done
WP=(wp --path=/tmp/wp --allow-root)
mkdir -p /tmp/wp
"${WP[@]}" core download --quiet
"${WP[@]}" config create --dbname=wp --dbuser=root --dbpass=root --dbhost=127.0.0.1:3308 --quiet
"${WP[@]}" core install --url=http://127.0.0.1:8200 --title=Shop --admin_user=admin --admin_password=admin --admin_email=a@example.com --skip-email --quiet
"${WP[@]}" plugin install woocommerce --activate --quiet
ln -s "$root/integrations/woocommerce/panalevps-woocommerce" /tmp/wp/wp-content/plugins/panalevps-woocommerce
"${WP[@]}" plugin activate panalevps-woocommerce
"${WP[@]}" option update woocommerce_custom_orders_table_enabled yes > /dev/null
nohup "${WP[@]}" server --host=127.0.0.1 --port=8200 > /tmp/wp.log 2>&1 &
sleep 2
"${WP[@]}" core version; "${WP[@]}" plugin get woocommerce --field=version
set +e; "${WP[@]}" plugin activate panalevps-woocommerce --debug 2>&1 | grep -v bootstrap | tail -12 | cut -c1-300; echo "کد خروج: ${PIPESTATUS[0]}"; "${WP[@]}" eval 'echo wp_json_encode( array( WP_PLUGIN_DIR, file_exists( WP_PLUGIN_DIR . "/panalevps-woocommerce/panalevps-woocommerce.php" ), array_keys( get_plugins() ) ) ), "\n"; $r = activate_plugin( "panalevps-woocommerce/panalevps-woocommerce.php" ); echo "نتیجه: ", wp_json_encode( $r ), " ", is_wp_error( $r ) ? $r->get_error_message() : "", "\n", wp_json_encode( get_option( "active_plugins" ) ), "\n";' 2>&1 | tail -12 | cut -c1-600; echo "کد خروج: ${PIPESTATUS[0]}"; exit 1
"${WP[@]}" eval-file tests/ci/woocommerce.php
[[ "$(curl -s -o /dev/null -w '%{http_code}' -X POST 'http://127.0.0.1:8200/?rest_route=/panalevps/v1/webhook')" == 403 ]] && echo '✔ وب‌هوک بدون امضا از بیرون هم رد شد'
# وب‌هوک واقعی خود برنامه باید به وردپرس رسیده باشد
php -r '$d = new PDO("sqlite:/tmp/shop.sqlite"); foreach ($d->query("select event, status_code, error from webhook_deliveries") as $r) { echo $r["event"], " → ", $r["status_code"] ?? $r["error"], "\n"; if ((int) $r["status_code"] !== 200) exit(1); }'
