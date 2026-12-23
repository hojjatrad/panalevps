<?php

declare(strict_types=1);

/*
 * سند دیتابیس (نمودار ER و ستون‌ها) از روی دیتابیس واقعی ساخته می‌شود تا با migration ها یکی بماند:
 *
 *   php scripts/erd.php > docs/database.md        (با تنظیمات DB_* همان دیتابیس)
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$groups = [
    'ربات، مدیران و تنظیمات' => ['bots', 'admins', 'roles', 'settings', 'bot_texts', 'bot_buttons', 'required_channels', 'activity_log', 'activity_logs'],
    'مشتری، کیف پول و حساب نرم‌افزار' => ['users', 'wallet_transactions', 'app_accounts', 'app_devices', 'app_login_logs', 'notices'],
    'محصول و سرور' => ['brands', 'categories', 'products', 'product_prices', 'product_server', 'servers', 'inbounds', 'locations', 'stock_items'],
    'سفارش، پرداخت و سرویس' => ['orders', 'payments', 'payment_methods', 'bank_cards', 'crypto_wallets', 'bank_sms', 'exchange_rates', 'services', 'service_events', 'coupons', 'coupon_usages', 'gift_cards', 'gift_card_redemptions'],
    'نمایندگی' => ['resellers', 'reseller_tiers', 'reseller_requests', 'reseller_invoices', 'reseller_invoice_items'],
    'بازاریابی' => ['broadcasts', 'broadcast_recipients', 'campaigns', 'campaign_entries', 'tracking_links', 'referrals'],
    'پشتیبانی و محتوا' => ['tickets', 'ticket_messages', 'ticket_departments', 'canned_replies', 'tutorials', 'faqs'],
    'اتصال به بیرون و سیستم' => ['api_keys', 'webhook_endpoints', 'webhook_deliveries', 'backups', 'system_updates'],
];
$skip = ['migrations', 'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks', 'sessions', 'password_reset_tokens', 'sqlite_sequence'];
$tables = array_values(array_diff(array_column(Schema::getTables(DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName()), 'name'), $skip));
$rest = array_values(array_diff($tables, array_merge(...array_values($groups))));
if ($rest !== []) {
    $groups['بقیه'] = $rest;
}
$type = fn (string $t): string => (string) preg_replace(['/\(.*?\)/', '/ unsigned/', '/[^a-z_]/i'], ['', '', ''], strtolower($t));
$columns = $links = [];
foreach ($tables as $table) {
    $columns[$table] = Schema::getColumns($table);
    foreach (Schema::getForeignKeys($table) as $key) {
        $links[$table][$key['columns'][0]] = $key['foreign_table'];
    }
}

echo "# دیتابیس\n\n";
echo "این سند با `php scripts/erd.php` از روی دیتابیس ساخته شده است؛ دستی ویرایش نکنید.\n\n";
echo '- '.strtr((string) count($tables), array_combine(range(0, 9), ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹']))." جدول اصلی، به‌جز جدول‌های صف، کش و نشست خود لاراول\n";
echo "- مبلغ‌ها تومان و عدد صحیح‌اند (`payments.payable_rial` ریال است)، حجم‌ها بایت و زمان‌ها UTC\n";
echo "- `bot_id` خالی یعنی مشترک بین همه ربات‌ها\n";
echo "- موجودی کاربر فقط از راه `wallet_transactions` و `WalletService` عوض می‌شود و هر تراکنش کلید یکتا دارد\n";
echo "- بیشتر جدول‌ها `deleted_at` (سطل زباله) و `active_from` / `active_until` (زمان‌بندی خودکار) دارند\n\n";
foreach ($groups as $title => $names) {
    $names = array_values(array_intersect($names, $tables));
    if ($names === []) {
        continue;
    }
    echo "## {$title}\n\n```mermaid\nerDiagram\n";
    foreach ($names as $table) {
        foreach ($links[$table] ?? [] as $column => $parent) {
            $nullable = collect($columns[$table])->firstWhere('name', $column)['nullable'] ?? false;
            echo "    {$parent} ".($nullable ? '|o' : '||')."--o{ {$table} : {$column}\n";
        }
    }
    foreach ($names as $table) {
        echo "    {$table} {\n";
        $shown = 0;
        foreach ($columns[$table] as $c) {
            $key = $c['name'] === 'id' ? ' PK' : (isset($links[$table][$c['name']]) ? ' FK' : '');
            if ($key === '' && (in_array($c['name'], ['created_at', 'updated_at', 'deleted_at', 'sort', 'active_from', 'active_until'], true) || $shown >= 8)) {
                continue;
            }
            $key === '' && $shown++;
            echo '        '.($type($c['type']) ?: 'text')." {$c['name']}{$key}\n";
        }
        echo "    }\n";
    }
    echo "```\n\n";
    foreach ($names as $table) {
        echo "<details><summary><code>{$table}</code></summary>\n\n| ستون | نوع | توضیح |\n|---|---|---|\n";
        foreach ($columns[$table] as $c) {
            $note = trim((string) ($c['comment'] ?? ''));
            isset($links[$table][$c['name']]) && $note = trim('→ `'.$links[$table][$c['name']].'` '.$note);
            echo "| `{$c['name']}` | {$c['type']}".($c['nullable'] ? '، اختیاری' : '')." | {$note} |\n";
        }
        echo "\n</details>\n\n";
    }
}
