<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="{{ $page['props']['app']['color'] ?? '#6366f1' }}">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icon-192.png">
    <link rel="preload" href="/fonts/Vazirmatn-Variable.woff2" as="font" type="font/woff2" crossorigin>
    {{-- پیش از رسم صفحه اجرا می‌شود تا در حالت تاریک صفحه سفید پلک نزند --}}
    <script nonce="{{ app('csp-nonce') }}">
        (function () {
            var theme = localStorage.getItem('theme') || 'auto';
            if (theme === 'dark' || (theme === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches)) document.documentElement.classList.add('dark');
            document.documentElement.style.setProperty('--primary', @json($page['props']['app']['color'] ?? '#6366f1'));
        })()
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'], 'assets')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
