<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title')</title>
    <style nonce="{{ app('csp-nonce') }}">
        @font-face{font-family:Vazirmatn;src:url('{{ asset('fonts/Vazirmatn-Variable.woff2') }}') format('woff2');font-weight:100 900;font-display:swap}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font-family:Vazirmatn,Tahoma,sans-serif;background:#f4f5fb;color:#1e1b33;line-height:1.9}
        .card{width:min(420px,100%);background:#fff;border-radius:24px;padding:36px 28px;text-align:center;box-shadow:0 20px 60px -20px rgba(30,27,75,.25)}
        .icon{width:76px;height:76px;border-radius:50%;margin:0 auto 18px;display:grid;place-items:center}.icon svg{width:38px;height:38px;stroke-width:2.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
        h1{font-size:20px;margin:0 0 6px}p{margin:6px 0;color:#5d5a76;font-size:14.5px}.amount{font-size:24px;font-weight:800;color:#1e1b33;margin:14px 0 4px}
        .ref{direction:ltr;display:inline-block;background:#f4f5fb;border-radius:10px;padding:4px 12px;font-size:13px;color:#1e1b33;word-break:break-all}
        .btn{display:block;margin-top:24px;padding:13px;border-radius:14px;color:#fff;text-decoration:none;font-weight:700;border:0;width:100%;font:inherit;cursor:pointer}
        .spin{width:44px;height:44px;border:4px solid #e5e7f3;border-radius:50%;margin:0 auto 20px;animation:s 1s linear infinite}@keyframes s{to{transform:rotate(360deg)}}
        @media (prefers-color-scheme:dark){body{background:#12111c;color:#eee}.card{background:#1c1b2b;box-shadow:none}.amount,.ref{color:#fff}.ref{background:#12111c}p{color:#a9a6c2}}
    </style>
</head>
<body><main class="card">@yield('body')</main></body>
</html>
