// فقط فایل‌های ثابت کش می‌شوند؛ داده و صفحه‌های پنل هرگز روی دستگاه ذخیره نمی‌شود.
const CACHE = 'static-v1'
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())))
self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url)
    if (event.request.method !== 'GET' || url.origin !== location.origin) return
    if (/^\/(assets\/assets|fonts)\//.test(url.pathname)) {
        event.respondWith(caches.open(CACHE).then(async (cache) => (await cache.match(event.request)) ?? fetch(event.request).then((response) => { response.ok && cache.put(event.request, response.clone()); return response })))
    } else if (event.request.mode === 'navigate') {
        event.respondWith(fetch(event.request).catch(() => new Response('<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>آفلاین</title><body style="font-family:Tahoma;display:grid;place-items:center;min-height:90vh;text-align:center"><div><h1>اینترنت قطع است</h1><p>بعد از وصل شدن، صفحه را تازه کنید.</p></div>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } })))
    }
})
