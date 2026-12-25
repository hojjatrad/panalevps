#!/usr/bin/env python3
"""نصب گرافیکی از راه HTTP، بررسی فایل‌های خصوصی روی Apache و جواب دادن ربات به اولین پیام."""
import http.cookiejar
import json
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

API = sys.argv[1]
SITE = 'https://localhost:8443'
context = ssl.create_default_context()
context.check_hostname = False
context.verify_mode = ssl.CERT_NONE


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


jar = http.cookiejar.CookieJar()
web = urllib.request.build_opener(urllib.request.HTTPSHandler(context=context), urllib.request.HTTPCookieProcessor(jar), NoRedirect)


def call(method, path, body=None, headers=None):
    data = None if body is None else (body if isinstance(body, bytes) else json.dumps(body).encode())
    request = urllib.request.Request(SITE + path, method=method, data=data, headers={'Accept': 'application/json', 'Content-Type': 'application/json', 'User-Agent': 'Mozilla/5.0', **(headers or {})})
    try:
        with web.open(request, timeout=120) as r:
            return r.status, dict(r.headers), r.read().decode(errors='replace')
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read().decode(errors='replace')


def check(what, ok, detail=''):
    if not ok:
        print(f'✘ {what}: {str(detail)[:600]}')
        sys.exit(1)
    print(f'✔ {what}')


status, headers, _ = call('GET', '/', headers={'Accept': 'text/html'})
check('سایت نصب‌نشده به نصب‌کننده می‌رود', status == 302 and headers['Location'].endswith('/install'), (status, headers))
status, headers, page = call('GET', '/install', headers={'Accept': 'text/html'})
check('صفحه نصب باز شد', status == 200 and 'window.INSTALL' in page, page)
boot = json.loads(re.search(r'window\.INSTALL = JSON\.parse\((\'.*?\')\)', page).group(1)[1:-1].encode().decode('unicode_escape')) if 'JSON.parse' in page else json.loads(re.search(r'window\.INSTALL = (\{.*?\})</script>', page, re.S).group(1))
token = {'X-Install-Token': boot['token']}


def post(path, body):
    status, _, text = call('POST', '/install/' + path, body, token)
    try:
        return status, json.loads(text)
    except ValueError:
        return status, {'message': text[:400]}


status, _, text = call('GET', '/install/check', headers=token)
rows = {r['key']: r for r in json.loads(text)['rows']}
check('پیش‌نیازهای هاست کامل است', json.loads(text)['ok'], [r for r in rows.values() if r['status'] == 'error'])
check('بسته بودن proc_open هشدار است، نه خطا', any('proc_open' in k and r['status'] == 'warning' for k, r in rows.items()), rows.keys())
db = {'driver': 'mysql', 'host': 'hostdb', 'port': 3306, 'database': 'site_shop', 'username': 'site_user', 'password': 'P@ss "w0rd" #1'}
status, answer = post('database', {'db': {**db, 'password': 'wrong'}})
check('رمز اشتباه دیتابیس پیام فارسی دارد', status == 422 and re.search('[آ-ی]', answer['message']), answer)
status, answer = post('database', {'db': db})
check('دیتابیس با رمز دارای فاصله و نقل‌قول وصل شد', status == 200 and answer['tables'] == 0, answer)
bot = '1234567890:' + 'A' * 35
status, answer = post('bot', {'token': bot, 'api_base': API, 'proxy': ''})
check('توکن ربات پذیرفته شد', status == 200, answer)
payload = {
    'env': {'db': db, 'url': 'https://localhost:8443', 'brand': 'فروشگاه "آزمایشی" #1', 'panel_path': 'panel', 'proxied': False, 'api_base': API, 'proxy': '', 'app_key': ''},
    'tables': {'fresh': False}, 'data': {'brand': 'فروشگاه "آزمایشی" #1'}, 'admin': {'name': 'مدیر', 'email': 'boss', 'password': 'Str0ng-Pass-2026', 'telegram_id': '55501'}, 'bot': {'token': bot, 'brand': 'فروشگاه'}, 'finish': {},
}
for step in boot['steps']:
    while True:
        status, answer = post('run/' + step, payload[step])
        check(f'مرحله {step}: {answer.get("message", "")}', status == 200, (status, answer))
        if not answer.get('again'):
            break

# کل برنامه داخل public_html است؛ هیچ فایلی بیرون از public نباید باز شود
for path in ['/.env', '/composer.json', '/composer.lock', '/artisan', '/VERSION', '/vendor/autoload.php', '/vendor/composer/installed.json', '/storage/logs/laravel.log', '/storage/app/installed.lock', '/config/app.php', '/app/helpers.php', '/database/seeders/DatabaseSeeder.php', '/modules/PanelXui/module.json', '/docs/README.md', '/scripts/install.sh', '/public/../.env', '/public/.htaccess', '/bootstrap/app.php']:
    status, _, text = call('GET', path, headers={'Accept': 'text/html'})
    leaked = any(word in text for word in ['APP_KEY', '"require"', 'ClassLoader', 'strict_types', '#!/usr/bin', 'panel-xui', 'RewriteEngine'])
    check(f'{path} → {status}', status in (302, 403, 404) and not leaked, text)
status, _, _ = call('GET', '/install', headers={'Accept': 'text/html'})
check('نصب‌کننده بسته شد', status == 302)
check('صفحه ورود باز می‌شود', call('GET', '/panel/login', headers={'Accept': 'text/html'})[0] == 200)
asset = re.search(r'/assets/assets/app-[\w-]+\.js', call('GET', '/panel/login', headers={'Accept': 'text/html'})[2]).group(0)
check('فایل‌های پنل باز می‌شوند', call('GET', asset)[0] == 200, asset)

calls = [json.loads(line) for line in open('/tmp/telegram.log')]
hook = [c['params'] for c in calls if c['method'] == 'setWebhook'][-1]
path = urllib.parse.urlparse(hook['url']).path
update = {'update_id': 1, 'message': {'message_id': 1, 'date': int(time.time()), 'text': '/start', 'chat': {'id': 777, 'type': 'private'}, 'from': {'id': 777, 'is_bot': False, 'first_name': 'مینا', 'language_code': 'fa'}}}
check('پیام بدون رمز وب‌هوک رد می‌شود', call('POST', path, update)[0] in (401, 403, 404))
status, _, text = call('POST', path, update, {'X-Telegram-Bot-Api-Secret-Token': hook['secret_token']})
check('وب‌هوک پیام را گرفت', status == 200, (status, text))
for _ in range(20):
    sent = [json.loads(line) for line in open('/tmp/telegram.log')]
    sent = [c for c in sent if c['method'] == 'sendMessage' and str(c['params'].get('chat_id')) == '777']
    if sent:
        break
    time.sleep(0.5)
check('ربات به /start جواب داد', sent and 'خرید' in json.dumps(sent, ensure_ascii=False), sent)
