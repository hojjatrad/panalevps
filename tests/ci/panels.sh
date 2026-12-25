#!/usr/bin/env bash
# یک پنل یا سرویس واقعی را بالا می‌آورد و درایور آن را کامل می‌آزماید: panels.sh <نام>
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"; docker logs --tail 200 panel 2>&1 | grep -v "ProxyCheck\|INFO: \|routers" | tail -12 | cut -c1-300; tail -12 /tmp/xui.log 2>/dev/null' ERR
cd "$(dirname "$0")/../.."
name="$1"
pull() { docker pull -q "$1" > /dev/null; }
ready() { for _ in $(seq 1 90); do curl -ks -o /dev/null --max-time 3 "$1" && return; sleep 2; done; echo "✘ بالا نیامد: $1"; docker logs --tail 40 panel 2>&1 | cut -c1-300; exit 1; }
api() { curl -fsS "$@"; }
driver() { timeout -k 5 240 php tests/ci/panels.php "$1" "$2"; }

case "$name" in
marzban)
    pull gozargah/marzban:v0.8.4
    docker run -d --name panel --network host -e UVICORN_HOST=127.0.0.1 -e UVICORN_PORT=8000 -e SUDO_USERNAME=admin -e SUDO_PASSWORD=Secret-Pass-1 gozargah/marzban:v0.8.4
    ready http://127.0.0.1:8000/dashboard/
    driver '{"url":"http://127.0.0.1:8000","username":"admin","password":"Secret-Pass-1"}' marzban
    ;;
marzneshin)
    pull dawsh/marzneshin:latest
    docker run -d --name panel --network host -e UVICORN_HOST=127.0.0.1 -e UVICORN_PORT=8000 -e SUDO_USERNAME=admin -e SUDO_PASSWORD=Secret-Pass-1 dawsh/marzneshin:latest
    ready http://127.0.0.1:8000/dashboard/
    docker exec -e MARZBAN_ADMIN_PASSWORD=Secret-Pass-1 panel python3 marzneshin-cli.py admin create --username admin --sudo
    token="$(api -d 'username=admin&password=Secret-Pass-1' http://127.0.0.1:8000/api/admins/token | jq -r .access_token)"
    api -H "Authorization: Bearer $token" -H 'Content-Type: application/json' -d '{"name":"main","inbound_ids":[]}' http://127.0.0.1:8000/api/services > /dev/null
    # سرویس بدون نود، اینباندی ندارد و اشتراکش خالی است
    EMPTY_SUB=1 driver '{"url":"http://127.0.0.1:8000","username":"admin","password":"Secret-Pass-1"}' marzneshin
    ;;
pasarguard)
    pull pasarguard/panel:v5.6.0
    docker run -d --name panel --network host -e UVICORN_HOST=127.0.0.1 -e UVICORN_PORT=8000 -e SQLALCHEMY_DATABASE_URL='sqlite+aiosqlite:////tmp/panel.sqlite3' pasarguard/panel:v5.6.0
    ready http://127.0.0.1:8000/dashboard/
    key="$(docker exec -e NO_COLOR=1 -e COLUMNS=200 panel python /code/pasarguard-cli.py generate-temp-key | grep -o 'key: .*' | awk '{print $2}')"
    api -H 'Content-Type: application/json' -d "{\"key\":\"$key\",\"username\":\"admin\",\"password\":\"Secret-PASS-1234\"}" http://127.0.0.1:8000/api/setup/owner > /dev/null
    token="$(api -d 'username=admin&password=Secret-PASS-1234' http://127.0.0.1:8000/api/admin/token | jq -r .access_token)"
    tags="$(api -H "Authorization: Bearer $token" http://127.0.0.1:8000/api/inbounds | jq -c 'if type == "array" then map(if type == "object" then .tag else . end) else [.. | .tag? // empty] end')"
    echo "اینباندها: $tags"
    api -H "Authorization: Bearer $token" -H 'Content-Type: application/json' -d "{\"name\":\"main\",\"inbound_tags\":$tags}" http://127.0.0.1:8000/api/group > /dev/null
    # بدون نود، گروه هاستی ندارد و اشتراکش خالی است
    EMPTY_SUB=1 driver '{"url":"http://127.0.0.1:8000","username":"admin","password":"Secret-PASS-1234"}' pasarguard
    ;;
wg-easy-15)
    pull ghcr.io/wg-easy/wg-easy:15
    docker run -d --name panel --cap-add NET_ADMIN --cap-add SYS_MODULE --sysctl net.ipv4.ip_forward=1 --sysctl net.ipv4.conf.all.src_valid_mark=1 -p 127.0.0.1:51821:51821 -e INSECURE=true -e DISABLE_IPV6=true -e INIT_ENABLED=true -e INIT_USERNAME=admin -e INIT_PASSWORD=Secret-Pass-1 -e INIT_HOST=127.0.0.1 -e INIT_PORT=51820 -e INIT_DNS=1.1.1.1 ghcr.io/wg-easy/wg-easy:15
    ready http://127.0.0.1:51821/
    driver '{"url":"http://127.0.0.1:51821","username":"admin","password":"Secret-Pass-1"}' wg-easy
    ;;
wg-easy-14)
    hash="$(php -r 'echo password_hash("Secret-Pass-1", PASSWORD_BCRYPT);')"
    pull ghcr.io/wg-easy/wg-easy:14
    docker run -d --name panel --cap-add NET_ADMIN --cap-add SYS_MODULE --sysctl net.ipv4.ip_forward=1 --sysctl net.ipv4.conf.all.src_valid_mark=1 -p 127.0.0.1:51821:51821 -e WG_HOST=127.0.0.1 -e "PASSWORD_HASH=$hash" ghcr.io/wg-easy/wg-easy:14
    ready http://127.0.0.1:51821/
    driver '{"url":"http://127.0.0.1:51821","password":"Secret-Pass-1"}' wg-easy
    ;;
outline)
    mkdir -p /tmp/outline
    openssl req -x509 -nodes -days 30 -newkey rsa:2048 -subj /CN=127.0.0.1 -keyout /tmp/outline/key.pem -out /tmp/outline/cert.pem 2> /dev/null
    pull quay.io/outline/shadowbox:stable
    docker run -d --name panel --network host -v /tmp/outline:/state -e SB_STATE_DIR=/state -e SB_API_PORT=8082 -e SB_API_PREFIX=Secret-Prefix -e SB_PUBLIC_IP=127.0.0.1 -e SB_CERTIFICATE_FILE=/state/cert.pem -e SB_PRIVATE_KEY_FILE=/state/key.pem -e SB_METRICS_URL=http://127.0.0.1:1 quay.io/outline/shadowbox:stable
    ready https://127.0.0.1:8082/Secret-Prefix/server
    driver '{"url":"https://127.0.0.1:8082/Secret-Prefix"}' outline
    ;;
remnawave-2 | remnawave-3)
    docker network create remna > /dev/null
    docker run -d --name remnawave-db --network remna -e POSTGRES_USER=postgres -e POSTGRES_PASSWORD=postgres -e POSTGRES_DB=postgres postgres:17-alpine > /dev/null
    docker run -d --name remnawave-redis --network remna -v valkey:/var/run/valkey valkey/valkey:9-alpine valkey-server --save '' --appendonly no --unixsocket /var/run/valkey/valkey.sock --unixsocketperm 777 --port 6379 --protected-mode no > /dev/null
    sleep 8
    curl -fsSL "https://raw.githubusercontent.com/remnawave/backend/$([[ "$name" == *-2 ]] && echo 2.7.4 || echo 3.4.11)/.env.sample" -o /tmp/remna.env || curl -fsSL https://raw.githubusercontent.com/remnawave/backend/main/.env.sample -o /tmp/remna.env
    sed -i "s/=change_me$/=$(openssl rand -hex 32)/; s/^SUB_PUBLIC_DOMAIN=.*/SUB_PUBLIC_DOMAIN=localhost:8443\/api\/sub/; s/^IS_TELEGRAM_NOTIFICATIONS_ENABLED=.*/IS_TELEGRAM_NOTIFICATIONS_ENABLED=false/; s/\"//g" /tmp/remna.env
    printf 'JWT_AUTH_SECRET=%s\nJWT_API_TOKENS_SECRET=%s\n' "$(openssl rand -hex 32)" "$(openssl rand -hex 32)" >> /tmp/remna.env
    grep -q '^REDIS_SOCKET=' /tmp/remna.env || printf 'REDIS_HOST=remnawave-redis\nREDIS_PORT=6379\n' >> /tmp/remna.env
    pull "remnawave/backend:${name#remnawave-}"
    docker run -d --name panel --network remna -p 127.0.0.1:3000:3000 --env-file /tmp/remna.env -v valkey:/var/run/valkey "remnawave/backend:${name#remnawave-}"
    head=(-H 'X-Forwarded-For: 127.0.0.1' -H 'X-Forwarded-Proto: https' -H 'Content-Type: application/json')
    for _ in $(seq 1 60); do curl -fs "${head[@]}" http://127.0.0.1:3000/api/auth/status > /dev/null && break; sleep 3; done
    token="$(api "${head[@]}" -d '{"username":"admin","password":"Secret-Password-0123456789"}' http://127.0.0.1:3000/api/auth/register | jq -r .response.accessToken)"
    [[ ${#token} -gt 20 ]] && echo 'مدیر ساخته شد'
    pull caddy:2-alpine
    docker run -d --name proxy --network host caddy:2-alpine caddy reverse-proxy --from localhost:8443 --to 127.0.0.1:3000 --internal-certs > /dev/null
    ready https://localhost:8443/api/auth/status
    driver '{"url":"https://localhost:8443","username":"admin","password":"Secret-Password-0123456789"}' remnawave
    driver '{"url":"http://127.0.0.1:3000","username":"admin","password":"Secret-Password-0123456789"}' remnawave
    ;;
3x-ui)
    pull ghcr.io/mhsanaei/3x-ui:latest
    docker run -d --name panel --network host -e XUI_ENABLE_FAIL2BAN=false ghcr.io/mhsanaei/3x-ui:latest
    sleep 8
    docker exec panel /app/x-ui setting -username admin -password Secret-Pass-1 -port 2053 -webBasePath /secret/ || docker exec panel ./x-ui setting -username admin -password Secret-Pass-1 -port 2053 -webBasePath /secret/
    docker restart panel > /dev/null
    ready http://127.0.0.1:2053/secret/
    php tests/ci/inbound.php http://127.0.0.1:2053/secret admin Secret-Pass-1
    driver '{"url":"http://127.0.0.1:2053/secret","username":"admin","password":"Secret-Pass-1"}' 3x-ui
    ;;
x-ui)
    # نسخه اصلی X-UI که خیلی از سرورهای قدیمی هنوز دارند
    mkdir -p /tmp/xui && curl -fsSL https://github.com/vaxilu/x-ui/releases/download/0.3.2/x-ui-linux-amd64.tar.gz | tar xz -C /tmp/xui
    chmod +x /tmp/xui/x-ui/x-ui /tmp/xui/x-ui/bin/*
    pull ubuntu:22.04
    docker run -d --name panel --network host -v /tmp/xui/x-ui:/x-ui -v /usr/share/zoneinfo:/usr/share/zoneinfo:ro -w /x-ui ubuntu:22.04 ./x-ui
    ready http://127.0.0.1:54321/
    timeout -k 5 100 php tests/ci/inbound.php http://127.0.0.1:54321 admin admin
    driver '{"url":"http://127.0.0.1:54321","username":"admin","password":"admin"}' x-ui
    ;;
x-ui-new)
    # انشعابی از 3x-ui که با نام X-UI منتشر می‌شود
    pull enwaiax/x-ui:latest
    docker run -d --name panel --network host enwaiax/x-ui:latest
    ready http://127.0.0.1:2053/
    docker logs panel 2>&1 | grep -i 'user\|pass' | head -5 || true
    docker exec panel sh -c 'x=$(command -v x-ui || ls /app/x-ui /usr/local/x-ui/x-ui 2> /dev/null | head -1); $x setting -username admin -password Secret-Pass-1 -webBasePath /secret/' || true
    docker restart panel > /dev/null; ready http://127.0.0.1:2053/secret/
    php tests/ci/inbound.php http://127.0.0.1:2053/secret admin Secret-Pass-1
    driver '{"url":"http://127.0.0.1:2053/secret","username":"admin","password":"Secret-Pass-1"}' 3x-ui
    ;;
hiddify)
    # خود برنامه پنل بدون HAProxy و هسته؛ برای آزمودن API همین کافی است
    sudo apt-get install -y -qq default-libmysqlclient-dev pkg-config build-essential > /dev/null
    pull mariadb:11.4; pull redis:7-alpine
    docker run -d --name hdb -p 3309:3306 -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=hiddify mariadb:11.4 > /dev/null
    docker run -d --name hredis -p 6399:6379 redis:7-alpine > /dev/null
    git clone -q --depth 1 https://github.com/hiddify/HiddifyPanel /tmp/hp
    python3.13 -m venv /tmp/hv && /tmp/hv/bin/pip install -q /tmp/hp 2>&1 | tail -3
    sudo mkdir -p /opt/hiddify-manager/data/hiddify-panel /opt/hiddify-manager/data/log /opt/hiddify-manager/data/cert /opt/hiddify-manager/data/backup /opt/hiddify-manager/generated && sudo chown -R "$USER" /opt/hiddify-manager
    export HIDDIFY_CFG_PATH=/opt/hiddify-manager/data/hiddify-panel/app.cfg HIDDIFY_CONFIG_PATH=/opt/hiddify-manager
    curl -fsSL https://raw.githubusercontent.com/hiddify/Hiddify-Manager/main/services/panel/app.cfg -o "$HIDDIFY_CFG_PATH"
    sed -i '/^SQLALCHEMY_DATABASE_URI\|^REDIS_URI/d' "$HIDDIFY_CFG_PATH"
    printf "SQLALCHEMY_DATABASE_URI='mysql+mysqldb://root:root@127.0.0.1:3309/hiddify?charset=utf8mb4'\nREDIS_URI_MAIN='redis://127.0.0.1:6399/0'\nREDIS_URI_SSH='redis://127.0.0.1:6399/1'\n" >> "$HIDDIFY_CFG_PATH"
    grep -q '^STDOUT_LOG_LEVEL' "$HIDDIFY_CFG_PATH" || echo "STDOUT_LOG_LEVEL='WARNING'" >> "$HIDDIFY_CFG_PATH"
    for _ in $(seq 1 60); do docker exec hdb healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1 && break; sleep 2; done
    cd /tmp/hp; timeout 200 /tmp/hv/bin/hiddifypanel init-db 2>&1 | tail -15 | cut -c1-300; cd - > /dev/null
    sql() { docker exec hdb mariadb -uroot -proot hiddify -Nse "$1"; }
    admin="$(sql "select value from str_config where \`key\`='proxy_path_admin' limit 1")"; client="$(sql "select value from str_config where \`key\`='proxy_path_client' limit 1")"; uuid="$(sql 'select uuid from admin_user order by id limit 1')"
    echo "مسیر مدیر ${#admin} نویسه، مسیر کاربر ${#client} نویسه، کلید ${#uuid} نویسه"
    (cd /tmp/hp; exec /tmp/hv/bin/hiddifypanel run --host 127.0.0.1 --port 9000) > /tmp/xui.log 2>&1 < /dev/null &
    ready "http://127.0.0.1:9000/$admin/api/v2/panel/ping/"
    curl -s -H "Hiddify-API-Key: $uuid" "http://127.0.0.1:9000/$admin/api/v2/admin/me/" | cut -c1-300; echo
    EMPTY_SUB=1 driver "{\"url\":\"http://127.0.0.1:9000/$admin/\",\"api_key\":\"$uuid\",\"options\":{\"user_base\":\"http://127.0.0.1:9000/$client\"}}" hiddify
    ;;
ssh)
    bash tests/ci/ssh.sh
    ;;
*) echo "ناشناخته: $name"; exit 1 ;;
esac
