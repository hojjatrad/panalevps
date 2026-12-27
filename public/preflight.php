<?php

declare(strict_types=1);
/*
 * بررسی پیش از اجرا. این فایل عمداً با نحو قدیمی PHP نوشته شده تا روی هاستی که هنوز PHP قدیمی دارد
 * هم به‌جای صفحه سفید، راه‌حل فارسی نشان بدهد.
 */
if (PHP_VERSION_ID < 80300 || ! is_file(__DIR__.'/../vendor/autoload.php') || ! is_file(__DIR__.'/../storage/app/installed.lock')) {
    $problems = [];
    if (PHP_VERSION_ID < 80300) {
        $problems[] = ['نسخه PHP این هاست '.PHP_VERSION.' است', 'این برنامه به PHP نسخه 8.3 یا بالاتر نیاز دارد. در cPanel از بخش MultiPHP Manager یا Select PHP Version، در DirectAdmin از بخش PHP Selector و در Plesk از بخش PHP Settings نسخه را عوض کنید و صفحه را دوباره باز کنید.'];
    } else {
        foreach (['mbstring', 'openssl', 'tokenizer', 'ctype', 'json', 'fileinfo'] as $extension) {
            if (! extension_loaded($extension)) {
                $problems[] = ['افزونه '.$extension.' فعال نیست', 'از بخش Select PHP Version (تب Extensions) هاست، این افزونه را فعال کنید.'];
            }
        }
    }
    if (! is_file(__DIR__.'/../vendor/autoload.php')) {
        $problems[] = ['پوشه vendor نیست', 'یعنی کتابخانه‌های برنامه روی هاست نیست. فایل «Source code» صفحهٔ GitHub را برای نصب نگذارید؛ آن فایل کتابخانه ندارد. باید فایل panalevps-<نسخه>.zip را از صفحهٔ Releases دانلود کنید. اگر همان فایل را دارید، بسته را کامل Extract کنید و پوشهٔ vendor را هم کنار public داشته باشید. اگر کد را از گیت گرفته‌اید، دستور composer install را اجرا کنید.'];
    }
    foreach (['storage/app', 'storage/logs', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'bootstrap/cache'] as $folder) {
        $path = __DIR__.'/../'.$folder;
        if (! is_dir($path)) {
            @mkdir($path, 0755, true);
        }
        if (! is_writable($path)) {
            $problems[] = ['پوشه '.$folder.' قابل نوشتن نیست', 'در File Manager هاست، دسترسی (Permissions) این پوشه را 755 بگذارید. روی سرور، مالک پوشه باید کاربر PHP باشد: chown -R www-data storage bootstrap/cache'];
        }
    }
    if ($problems) {
        header('Content-Type: text/html; charset=utf-8', true, 503);
        header('Cache-Control: no-store');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>پیش‌نیاز نصب</title><style>@font-face{font-family:Vazirmatn;src:url(/fonts/Vazirmatn-Variable.woff2) format("woff2");font-weight:100 900}body{margin:0;background:#f5f6fa;color:#1a1c28;font:15px/2 Vazirmatn,Tahoma,sans-serif}main{max-width:640px;margin:8vh auto;padding:0 20px}h1{font-size:22px}article{background:#fff;border:1px solid #e6e8f0;border-radius:16px;padding:16px 20px;margin:14px 0}b{display:block;color:#be123c}p{margin:4px 0 0;color:#5c6178}a{display:inline-block;margin-top:8px;padding:6px 20px;border-radius:12px;background:#6366f1;color:#fff;text-decoration:none}</style><main><h1>قبل از شروع، این موارد را درست کنید</h1>';
        foreach ($problems as $problem) {
            echo '<article><b>'.htmlspecialchars($problem[0], ENT_QUOTES, 'UTF-8').'</b><p>'.htmlspecialchars($problem[1], ENT_QUOTES, 'UTF-8').'</p></article>';
        }
        echo '<a href="">بررسی دوباره</a><a style="margin-right:10px;background:#1a1c28" href="https://github.com/hojjatrad/panalevps/releases">دانلود فایل نصب از Releases</a></main></html>';
        exit;
    }
}
