<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>نصب پنل فروش</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="preload" href="/fonts/Vazirmatn-Variable.woff2" as="font" type="font/woff2" crossorigin>
    @if ($boot['subfolder'])
        <style>body { margin: 0; background: #f5f6fa; color: #1a1c28; font: 15px/2 Tahoma, sans-serif } main { max-width: 620px; margin: 10vh auto; padding: 24px; background: #fff; border-radius: 18px } h1 { font-size: 20px }</style>
</head>
<body><main><h1>برنامه باید روی ریشه دامنه نصب شود</h1><p>نصب داخل پوشه یک سایت دیگر پشتیبانی نمی‌شود. در هاست یک ساب‌دامنه (مثل shop.example.com) بسازید و Document Root آن را روی پوشه <b dir="ltr">public</b> همین برنامه بگذارید.</p></main></body>
</html>
        @php return; @endphp
    @endif
    <script nonce="{{ app('csp-nonce') }}">if (matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark'); window.INSTALL = @json($boot)</script>
    @vite(['resources/css/app.css', 'resources/js/install.js'], 'assets')
</head>
<body>
<div id="install"><noscript>برای نصب، جاوااسکریپت مرورگر را روشن کنید.</noscript></div>
</body>
</html>
