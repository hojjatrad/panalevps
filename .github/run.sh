#!/usr/bin/env bash
# دستور را اجرا می‌کند و اگر شکست خورد، پایان خروجی را بالای صفحه نتیجه هم نشان می‌دهد
set -o pipefail
log="$(mktemp)"
"$@" 2>&1 | tee "$log"
code=$?
if [[ $code -ne 0 ]]; then
    text="$(grep -v '^#[0-9]\|^$\|/vendor/' "$log" | tail -c "${ANNOTATE:-9000}" | sed 's/\x1b\[[0-9;]*m//g')"
    text="${text//'%'/'%25'}"; text="${text//$'\r'/}"; text="${text//$'\n'/'%0A'}"
    echo "::error title=$(basename "$1") (exit $code)::$text"
fi
exit $code
