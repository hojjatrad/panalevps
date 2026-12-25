#!/usr/bin/env bash
# دستور را اجرا می‌کند و اگر شکست خورد، پایان خروجی را بالای صفحه نتیجه هم نشان می‌دهد
set -o pipefail
log="$(mktemp)"
"$@" 2>&1 | tee "$log"
code=$?
if [[ $code -ne 0 ]]; then
    sed 's/\x1b\[[0-9;]*m//g; s/\r//g' "$log" | grep -v '^$\|^#[0-9]* .*/vendor/\|^/.*/vendor/' | tail -n "${ANNOTATE:-45}" > "$log.end"
    text="$(python3 -c 'import sys; print(open(sys.argv[1], errors="replace").read()[-3000:].replace("%", "%25").replace("\n", "%0A"))' "$log.end")"
    echo "::error title=$(basename "$1") (exit $code)::$text"
else
    # کارهایی که واقعاً بررسی شد
    done_list="$(sed 's/\x1b\[[0-9;]*m//g' "$log" | grep '^✔\|^OK\|^Tests:' | tail -n 40 | python3 -c 'import sys; print(sys.stdin.read()[:3000].replace("%", "%25").replace("\n", "%0A"))')"
    [[ -n "$done_list" ]] && echo "::notice title=$(basename "$1")::$done_list"
fi
exit $code
