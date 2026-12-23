<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="preload" href="/fonts/Vazirmatn-Variable.woff2" as="font" type="font/woff2" crossorigin>
    <script nonce="{{ app('csp-nonce') }}">window.MINI = @json($boot)</script>
    @vite(['resources/css/app.css', 'resources/js/mini.js'], 'assets')
</head>
<body class="mini">
<div id="mini"><noscript>برای استفاده از مینی‌اپ، جاوااسکریپت را روشن کنید.</noscript></div>
</body>
</html>
