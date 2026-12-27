#!/usr/bin/env bash
# ساخت بسته نصب و به‌روزرسانی: یک ZIP کامل با vendor و فایل‌های ساخته‌شده، که روی هاست بدون SSH هم کار می‌کند.
#
#   scripts/release.sh            ساخت dist/panalevps-<VERSION>.zip و فایل sha256
#   RELEASE_KEY=<کلید خصوصی>      اگر داده شود، فایل امضا (.zip.sig) هم ساخته می‌شود؛ ساخت کلید: php scripts/sign.php keygen
#   SKIP_BUILD=1                  فایل‌های public/assets موجود استفاده می‌شوند
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
version="$(tr -d '[:space:]' < VERSION)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "نسخه داخل فایل VERSION درست نیست: $version" >&2; exit 1; }
out="${OUT:-$root/dist}"
name="panalevps-$version"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
stage="$work/app"
mkdir -p "$out" "$stage"

if [[ -z "${SKIP_BUILD:-}" ]]; then
    npm ci --no-audit --no-fund
    npm run build
fi
[[ -f public/assets/manifest.json ]] || { echo "فایل‌های پنل ساخته نشده‌اند (npm run build)." >&2; exit 1; }

# فقط چیزهایی که برای اجرا لازم است
cp -a app artisan bootstrap config database docs lang modules routes composer.json composer.lock VERSION .env.example .htaccess README.md CHANGELOG.md "$stage/"
rm -rf "$stage/docs/images" # عکس‌های راهنما فقط برای GitHub است
mkdir -p "$stage/resources" "$stage/scripts"
cp -a resources/views resources/fonts "$stage/resources/"
cp -a scripts/install.sh scripts/panalevps scripts/templates "$stage/scripts/"
cp -a public "$stage/public"
rm -rf "$stage/public/hot" "$stage/public/storage"
find "$stage/bootstrap/cache" -type f ! -name .gitignore -delete
# پوشه storage خالی ولی با همه زیرپوشه‌ها
(cd "$root" && find storage -type d ! -path '*/inertia-devtools*' ! -path 'storage/framework/testing*' -print0; cd "$root" && find storage \( -name .gitignore -o -name .htaccess \) ! -path '*/inertia-devtools/*' ! -path 'storage/framework/testing*' -print0) | while IFS= read -r -d '' item; do
    if [[ -d "$root/$item" ]]; then
        # فقط زیرپوشه‌های ثابت؛ پوشه‌های ساخته‌شده هنگام کار کپی نمی‌شوند
        [[ -f "$root/$item/.gitignore" || "$item" == storage ]] && mkdir -p "$stage/$item"
    elif [[ -d "$stage/$(dirname "$item")" ]]; then
        cp "$root/$item" "$stage/$item"
    fi
done

# codeload.github.com گاهی با 429 پاسخ می‌دهد؛ چند بار تلاش کن
ok=0
for i in 1 2 3 4 5; do
    if composer install --working-dir="$stage" --no-dev --classmap-authoritative --no-interaction --no-progress --no-scripts ${COMPOSER_FLAGS:-}; then ok=1; break; fi
    echo "codeload مشغول است؛ $((i*15)) ثانیه صبر و تلاش دوباره…"
    sleep $((i*15))
done
[[ "$ok" == 1 ]] || { echo "composer install بعد از ۵ تلاش ممکن نشد" >&2; exit 1; }
(cd "$stage" && php artisan package:discover --ansi >/dev/null)
(cd "$stage" && php artisan panel:doctor --package)
rm -f "$stage/bootstrap/cache/config.php" "$stage"/bootstrap/cache/routes-*.php
# دستورهای بالا در storage فایل موقت می‌سازند؛ مثلاً وضعیت Redis همین سیستم نباید به سرور مشتری برود
find "$stage/storage" -type f ! -name .gitignore ! -name .htaccess -delete

# mPDF حدود ۹۰ مگابایت فونت دارد که هیچ‌کدام استفاده نمی‌شود؛ فاکتور فارسی با وزیرمتن ساخته می‌شود
rm -rf "$stage/vendor/mpdf/mpdf/ttfonts"
mkdir -p "$stage/vendor/mpdf/mpdf/ttfonts"
find "$stage/vendor" -type d \( -name tests -o -name Tests -o -name test -o -name docs -o -name doc -o -name examples -o -name .github \) -prune -exec rm -rf {} +
find "$stage" -name '*.map' -delete

zip="$out/$name.zip"
rm -f "$zip" "$zip.sha256" "$zip.sig"
(cd "$stage" && find . -type f -o -type d -empty | sed 's#^\./##' | sort | zip -q -9 -X "$zip" -@)
# بسته باید vendor داشته باشد؛ وگرنه روی هاست خطای «پوشه vendor نیست» می‌دهد
unzip -l "$zip" | grep -q 'vendor/autoload.php' || { echo "بسته vendor ندارد؛ zip ناقص است" >&2; exit 1; }
(cd "$out" && sha256sum "$name.zip" > "$name.zip.sha256")
if [[ -n "${RELEASE_KEY:-}" ]]; then
    php scripts/sign.php "$zip" > "$zip.sig"
fi
# افزونه وردپرس جدا منتشر می‌شود؛ وردپرس همان ZIP را مستقیم نصب می‌کند
plugin="$out/panalevps-woocommerce-$version.zip"
rm -f "$plugin"
(cd integrations/woocommerce && sed -i.bak "s/^ \* Version: .*/ * Version:           $version/; s/'PANALEVPS_WC_VERSION', '[^']*'/'PANALEVPS_WC_VERSION', '$version'/" panalevps-woocommerce/panalevps-woocommerce.php && rm -f panalevps-woocommerce/*.bak && zip -q -9 -X -r "$plugin" panalevps-woocommerce)
echo "$zip ($(du -h "$zip" | cut -f1))"
echo "$plugin ($(du -h "$plugin" | cut -f1))"
