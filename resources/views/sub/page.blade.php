<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $service->name }} | {{ $brand }}</title>
    <style nonce="{{ app('csp-nonce') }}">
        @font-face{font-family:Vazirmatn;src:url('{{ asset('fonts/Vazirmatn-Variable.woff2') }}') format('woff2');font-weight:100 900;font-display:swap}
        *{box-sizing:border-box}body{margin:0;font-family:Vazirmatn,Tahoma,sans-serif;background:#f4f5fb;color:#1e1b33;line-height:1.9;padding:20px 16px 48px}
        .wrap{max-width:520px;margin:0 auto}.hero{border-radius:28px;padding:26px 24px;color:#fff;background:{{ $color }}}.hero small{opacity:.85}.hero h1{margin:2px 0 14px;font-size:22px}
        .pill{display:inline-block;background:rgba(255,255,255,.2);border-radius:99px;padding:2px 14px;font-size:13px}
        .card{background:#fff;border-radius:22px;padding:20px;margin-top:14px;box-shadow:0 10px 40px -24px rgba(30,27,75,.4)}.row{display:flex;justify-content:space-between;gap:12px;font-size:14.5px;padding:7px 0}.row span{color:#6b6883}.row b{font-weight:700}
        .bar{height:10px;border-radius:99px;background:#ebecf7;overflow:hidden;margin:6px 0 12px}.bar i{display:block;height:100%;border-radius:99px;background:{{ $color }}}
        .qr{display:block;margin:4px auto 14px;width:210px;border-radius:16px;background:#fff;padding:8px}h2{font-size:15px;margin:0 0 10px}
        button,.btn{font:inherit;font-weight:700;border:0;border-radius:14px;padding:12px;width:100%;cursor:pointer;background:{{ $color }};color:#fff;text-align:center;text-decoration:none;display:block}.ghost{background:#eef0fb;color:#2a2648;margin-top:8px}
        .grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}.grid .btn{background:#eef0fb;color:#2a2648;font-size:13.5px;padding:10px}
        details{margin-top:10px}summary{cursor:pointer;font-weight:700;font-size:14.5px}.cfg{direction:ltr;text-align:left;font:12px/1.7 ui-monospace,Menlo,monospace;background:#f4f5fb;border-radius:12px;padding:10px;margin-top:8px;word-break:break-all;max-height:96px;overflow:auto}
        @media (prefers-color-scheme:dark){body{background:#12111c;color:#eee}.card{background:#1c1b2b;box-shadow:none}.row span{color:#a9a6c2}.bar{background:#2c2a40}.ghost,.grid .btn{background:#2c2a40;color:#fff}.cfg{background:#12111c}}
    </style>
</head>
<body><main class="wrap">
    <section class="hero"><small>{{ $brand }}</small><h1>{{ $service->name }}</h1><span class="pill">{{ $status }}</span></section>
    <section class="card">
        <div class="row"><span>مصرف</span><b>{{ $used }} از {{ $total }}</b></div>
        @if ($percent !== null)<div class="bar"><i style="width:{{ $percent }}%"></i></div>@endif
        <div class="row"><span>باقی‌مانده</span><b>{{ $left }}</b></div>
        <div class="row"><span>زمان مانده</span><b>{{ $days }}</b></div>
        @if ($expire)<div class="row"><span>انقضا</span><b>{{ $expire }}</b></div>@endif
    </section>
    @if ($live)
        <section class="card">
            <h2>اتصال</h2>
            <img class="qr" src="data:image/png;base64,{{ $qr }}" alt="کیوآر لینک اشتراک" width="210" height="210">
            <button type="button" data-copy="{{ $link }}">کپی لینک اشتراک</button>
            <div class="grid">
                <a class="btn" href="v2rayng://install-config?url={{ rawurlencode($link) }}">v2rayNG</a><a class="btn" href="hiddify://import/{{ $link }}">Hiddify</a>
                <a class="btn" href="streisand://import/{{ $link }}">Streisand</a><a class="btn" href="sing-box://import-remote-profile?url={{ rawurlencode($link) }}">sing-box</a>
            </div>
            @if ($configs)
                <details><summary>کانفیگ‌های تکی</summary>
                    @foreach ($configs as $config)<div class="cfg">{{ $config }}</div><button type="button" class="ghost" data-copy="{{ $config }}">کپی</button>@endforeach
                </details>
            @endif
        </section>
    @endif
    @if ($bot)<a class="btn" style="margin-top:14px" href="{{ $bot }}">{{ $live ? 'مدیریت سرویس در ربات' : 'تمدید در ربات' }}</a>@endif
</main>
<script nonce="{{ app('csp-nonce') }}">
    document.querySelectorAll('[data-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            var text = button.dataset.copy, label = button.textContent;
            var done = function () { button.textContent = 'کپی شد ✓'; setTimeout(function () { button.textContent = label }, 1600) };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return }
            var area = document.createElement('textarea'); area.value = text; document.body.appendChild(area); area.select(); document.execCommand('copy'); area.remove(); done()
        })
    })
</script></body>
</html>
