#!/usr/bin/env python3
"""جایگزین api.telegram.org برای تست نصب: به متدهایی که نصب‌کننده صدا می‌زند جواب می‌دهد و همه را در یک فایل می‌نویسد."""
import json
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT, LOG = int(sys.argv[1]), sys.argv[2]
HOOKS = {}


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        raw = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        try:
            data = json.loads(raw or b'{}')
        except ValueError:
            data = {}
        method = self.path.rsplit('/', 1)[-1]
        with open(LOG, 'a') as out:
            out.write(json.dumps({'method': method, 'params': data}, ensure_ascii=False) + '\n')
        result = {'getMe': {'id': 1234567890, 'is_bot': True, 'first_name': 'Shop', 'username': 'ci_shop_bot'}, 'getWebhookInfo': {'url': HOOKS.get('url', ''), 'pending_update_count': 0}}.get(method, True)
        if method == 'setWebhook':
            HOOKS['url'] = data.get('url', '')
        if method.startswith('send'):
            result = {'message_id': 1, 'date': 0, 'chat': {'id': data.get('chat_id', 0)}}
        body = json.dumps({'ok': True, 'result': result}).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    do_GET = do_POST

    def log_message(self, *args):
        pass


ThreadingHTTPServer(('0.0.0.0', PORT), Handler).serve_forever()
