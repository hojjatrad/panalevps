# syntax=docker/dockerfile:1
# ایمیج کامل پنل: Nginx، PHP-FPM، کارگرهای صف و زمان‌بند زیر نظر Supervisor. راهنما: docs/install-docker.md

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# codeload.github.com گاهی با 429 پاسخ می‌دهد؛ چند بار تلاش کن و در آخر از source استفاده کن
RUN set -e; \
    ok=0; \
    for i in 1 2 3 4 5; do \
        if composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist --ignore-platform-reqs; then ok=1; break; fi; \
        echo "codeload مشغول است؛ $((i*15)) ثانیه صبر و تلاش دوباره…"; \
        sleep $((i*15)); \
    done; \
    if [[ "$ok" != 1 ]]; then \
        echo "دانلود dist پایدار ممکن نشد؛ نصب از source"; \
        composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-source --ignore-platform-reqs; \
    fi
COPY . .
# فاکتور فارسی با وزیرمتن ساخته می‌شود؛ حدود ۹۰ مگابایت فونت همراه mPDF لازم نیست
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts --ignore-platform-reqs \
    && rm -rf vendor/mpdf/mpdf/ttfonts tests node_modules .github && mkdir -p vendor/mpdf/mpdf/ttfonts

FROM php:8.3-fpm-bookworm
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx-light supervisor \
    && install-php-extensions bcmath gd intl opcache pcntl pdo_mysql zip \
    && apt-get install -y --no-install-recommends $PHPIZE_DEPS && yes '' | pecl install redis && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default /usr/local/etc/php-fpm.d/*

WORKDIR /app
COPY --from=vendor /app /app
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-panalevps.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/panalevps.conf
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/panalevps-entrypoint

# همان پیکربندی Nginx نصب روی سرور، بدون SSL (کار SSL با Caddy است)
RUN sed -e 's#listen __PORT__;#listen 8080 default_server;#' -e '/listen \[::\]/d' -e 's#__DOMAIN__#_#' -e 's#__ROOT__#/app#' -e 's#__SOCKET__#/run/panalevps.sock#' -e 's#__ACME__#/var/empty#' \
        -e 's#/var/log/nginx/panalevps.access.log#off#' -e 's#/var/log/nginx/panalevps.error.log#/dev/stderr#' scripts/templates/nginx.conf > /etc/nginx/sites-enabled/panalevps.conf \
    && nginx -t \
    && php artisan package:discover --ansi && php artisan panel:doctor --package \
    # ماژول‌های همراه برنامه جدا نگه داشته می‌شوند تا با هر نسخه تازه در Volume ماژول‌ها هم تازه شوند
    && mv modules modules.dist && mkdir modules \
    && rm -rf storage/logs/*.log && mkdir -p /data && chown -R www-data:www-data storage bootstrap/cache modules /data

ENV PANALEVPS_ENV_DIR=/data QUEUE_WORKER=supervisor TELEGRAM_PROCESSING=queue TRUSTED_PROXIES=auto LOG_CHANNEL=daily
VOLUME ["/data", "/app/storage", "/app/modules"]
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s CMD curl -fsS -o /dev/null http://127.0.0.1:8080/up || exit 1
ENTRYPOINT ["panalevps-entrypoint"]
