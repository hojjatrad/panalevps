#!/usr/bin/env bash
# هاست اشتراکی: Apache، کل ZIP داخل public_html، بدون proc_open و exec، و نصب با همان درخواست‌هایی که مرورگر می‌فرستد
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"; docker exec host sh -c "tail -5 /var/log/apache2/error.log; cat storage/logs/*.log 2>/dev/null | cut -c1-300 | head -20" 2>/dev/null || true' ERR
cd "$(dirname "$0")/../.."
nohup python3 tests/ci/telegram.py 9901 /tmp/telegram.log > /dev/null 2>&1 &
docker network create hosting > /dev/null
gateway="$(docker network inspect hosting -f '{{(index .IPAM.Config 0).Gateway}}')"
docker run -d --name hostdb --network hosting -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=site_shop -e MYSQL_USER=site_user -e MYSQL_PASSWORD='P@ss "w0rd" #1' mysql:8.0 > /dev/null
docker build -q -t cphost - > /dev/null <<'DOCKER'
FROM php:8.3-apache
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y --no-install-recommends ssl-cert unzip && install-php-extensions bcmath gd intl pdo_mysql zip && a2enmod rewrite ssl headers && a2ensite default-ssl \
 && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && printf 'memory_limit=128M\nupload_max_filesize=32M\npost_max_size=32M\n' > /usr/local/etc/php/conf.d/host.ini \
 && printf 'php_admin_value disable_functions "proc_open,exec,shell_exec,system,passthru,popen"\n' > /etc/apache2/conf-enabled/limits.conf
DOCKER
docker run -d --name host --network hosting -p 8443:443 -v "$PWD/dist:/dist:ro" cphost > /dev/null
docker exec host sh -c 'cd /var/www/html && unzip -q /dist/panalevps-[0-9]*.zip && chown -R www-data:www-data .'
for i in $(seq 1 60); do docker exec hostdb mysql -usite_user -p'P@ss "w0rd" #1' site_shop -e 'select 1' > /dev/null 2>&1 && break; sleep 2; done
python3 tests/ci/hosting.py "http://$gateway:9901"
echo '=== کران هاست'
docker exec -u www-data host php /var/www/html/artisan schedule:run | tail -4
docker exec -u www-data host php /var/www/html/artisan panel:doctor | grep 'کران\|صف\|وب‌هوک'
docker exec -u www-data host php /var/www/html/artisan panel:doctor | grep -q '✔ کران' && echo '✔ کران کار می‌کند'
