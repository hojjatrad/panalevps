<?php

declare(strict_types=1);

return [
    'name' => env('APP_NAME', 'پنل فروش VPN'),
    'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: '1.0.0',

    // زمان‌ها در دیتابیس UTC ذخیره می‌شوند و فقط هنگام نمایش به این منطقه تبدیل می‌شوند
    'display_timezone' => env('DISPLAY_TIMEZONE', 'Asia/Tehran'),
    'persian_digits' => (bool) env('PERSIAN_DIGITS', true),

    'modules_path' => base_path('modules'),
    'modules_state' => env('MODULES_STATE', storage_path('app/modules.json')),
    'installed_lock' => storage_path('app/installed.lock'),
    // در داکر و محیط توسعه که نصب‌کننده لازم نیست، true بگذارید
    'installed' => (bool) env('APP_INSTALLED', false),

    'panel_path' => trim((string) env('PANEL_PATH', 'panel'), '/'),
    'trusted_proxies' => env('TRUSTED_PROXIES'),
    // سایت‌هایی که اجازه دارند پنل را داخل iframe نشان دهند
    'frame_ancestors' => env('FRAME_ANCESTORS', "'self'"),
    // cron: کارگر صف با کران هر دقیقه (هاست). supervisor: کارگر دائمی (VPS)
    'queue_worker' => env('QUEUE_WORKER', 'cron'),
    'strict_lazy' => (bool) env('STRICT_LAZY', false),
    'allow_private_webhooks' => (bool) env('ALLOW_PRIVATE_WEBHOOKS', false),

    'telegram' => [
        'api_base' => rtrim((string) env('TELEGRAM_API_BASE', 'https://api.telegram.org'), '/'),
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 20),
        // هاستی که به تلگرام دسترسی ندارد: http://user:pass@host:port یا socks5h://host:port
        'proxy' => env('TELEGRAM_PROXY'),
        // sync: پردازش در همان درخواست وب‌هوک، پس از بستن پاسخ. queue: پردازش در صف (مناسب VPS پرترافیک)
        'processing' => env('TELEGRAM_PROCESSING', 'sync'),
    ],

    'update' => [
        'repository' => env('UPDATE_REPOSITORY', 'hojjatrad/panalevps'),
        'channel' => env('UPDATE_CHANNEL', 'stable'),
        // کلید عمومی Ed25519 (base64) برای بررسی امضای بسته‌های آپدیت. داخل کد است تا هر نصب بدون تنظیم دستی امضا را بررسی کند.
        // این کلید عمومی است و محرمانه نیست. کلید خصوصی فقط در GitHub Secrets (RELEASE_KEY) است.
        'public_key' => env('UPDATE_PUBLIC_KEY') ?: '',
    ],
];
