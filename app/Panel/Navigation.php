<?php

declare(strict_types=1);

namespace App\Panel;

use App\Models\Admin;
use App\Models\Reseller;
use App\Models\ResellerRequest;
use App\Services\Reports\ReportService;
use Illuminate\Support\Facades\Cache;

/** منوی کناری پنل با توجه به مجوزهای مدیر. هر بخش آیکون و رنگ خودش را دارد. */
final class Navigation
{
    /** @var list<array{group:string, items:list<string|array{0:string,1:string,2:string,3:string,4:string,5?:bool}>}> رشته یعنی Resource؛ آرایه یعنی [مسیر، عنوان، آیکون، رنگ، مجوز، فقط مدیر کل مجموعه] */
    private const TREE = [
        ['group' => '', 'items' => [['', 'داشبورد', 'house', 'blue', ''], ['help', 'آموزش پنل', 'graduation-cap', 'indigo', ''], ['reports', 'گزارش مالی', 'chart-line-up', 'emerald', 'reports.view']]],
        ['group' => 'مشتریان', 'items' => ['users', 'services', 'app-accounts', ['tickets', 'تیکت‌ها', 'chats-circle', 'rose', 'tickets.view']]],
        ['group' => 'فروش', 'items' => ['orders', 'payments', 'transactions']],
        ['group' => 'محصولات', 'items' => ['products', 'categories', 'product-classes', 'brands', ['prices', 'قیمت هر ربات', 'percent', 'orange', 'discounts.view'], 'product-prices', 'stock', 'coupons', 'gift-cards']],
        ['group' => 'سرور و پرداخت', 'items' => ['servers', 'inbounds', 'locations', 'payment-methods', 'bank-cards', 'crypto-wallets']],
        ['group' => 'نمایندگی', 'items' => ['resellers', 'reseller-tiers', 'reseller-requests', 'reseller-offers', 'reseller-invoices', ['reseller-wallets', 'کیف پول نمایندگان', 'wallet', 'emerald', 'wallets.view']]],
        ['group' => 'بازاریابی', 'items' => ['broadcasts', 'campaigns', 'tracking-links']],
        ['group' => 'محتوای ربات', 'items' => [['menu', 'منوساز', 'squares-four', 'sky', 'content.view'], 'buttons', ['texts', 'متن‌های ربات', 'text-aa', 'sky', 'content.view'], 'channels', 'tutorials', 'faqs', 'notices', 'departments', 'canned-replies']],
        ['group' => 'سیستم', 'items' => ['bots', 'admins', 'roles', ['settings', 'تنظیمات', 'gear-six', 'slate', 'settings.view'], ['modules', 'ماژول‌ها', 'puzzle-piece', 'slate', 'system.view', true], 'api-keys', 'webhooks', ['backups', 'بکاپ', 'cloud-arrow-up', 'slate', 'system.view', true], ['updates', 'به‌روزرسانی', 'arrows-clockwise', 'slate', 'system.view', true], ['health', 'وضعیت سیستم', 'heartbeat', 'slate', 'system.view', true], 'activity']],
    ];

    private const BADGES = ['payments' => 'receipts', 'tickets' => 'tickets', 'orders' => 'failed_orders', 'servers' => 'servers_down', 'reseller-requests' => 'requests'];

    public function __construct(private readonly ResourceRegistry $registry, private readonly ReportService $reports) {}

    /** @return list<array{label:string, items:list<array<string,mixed>>}> */
    public function for(Admin $admin): array
    {
        $base = '/'.config('platform.panel_path');
        $visible = $this->registry->visibleTo($admin);
        $out = [];
        $listed = [];
        foreach (self::TREE as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if (is_string($item)) {
                    $listed[] = $item;
                    if (isset($visible[$item])) {
                        $class = $visible[$item];
                        $items[] = ['key' => $item, 'label' => $class::plural(), 'icon' => $class::icon(), 'color' => $class::color(), 'url' => $base.'/r/'.$item, 'badge' => self::BADGES[$item] ?? null];
                    }

                    continue;
                }
                [$path, $label, $icon, $color, $permission] = $item;
                if (($permission === '' || $this->permitted($admin, $permission)) && (empty($item[5]) || empty($admin->bot_ids)) && ! ($path === 'prices' && $admin->isReseller())) {
                    $items[] = ['key' => $path ?: 'home', 'label' => $label, 'icon' => $icon, 'color' => $color, 'url' => rtrim($base.'/'.$path, '/'), 'badge' => self::BADGES[$path] ?? null];
                }
            }
            $items !== [] && $out[] = ['label' => $group['group'], 'items' => $items];
        }
        // بخش‌هایی که ماژول‌ها اضافه کرده‌اند
        $extra = array_diff_key($visible, array_flip($listed));
        if ($extra !== []) {
            $out[] = ['label' => 'ماژول‌ها', 'items' => array_values(array_map(fn (string $key, string $class): array => ['key' => $key, 'label' => $class::plural(), 'icon' => $class::icon(), 'color' => $class::color(), 'url' => $base.'/r/'.$key, 'badge' => null], array_keys($extra), $extra))];
        }

        return $out;
    }

    /** @return array<string,int> */
    /** مجوز یک آیتم منو. «wallets.view» برای مدیر دارای دسترسی نمایندگان و برای خود نماینده (فقط صورت‌حساب خودش) باز است. */
    public function permitted(Admin $admin, string $permission): bool
    {
        if ($permission === 'wallets.view') {
            return $admin->allowed('resellers.view') || Reseller::query()->where('admin_id', $admin->id)->exists();
        }

        return $admin->allowed($permission);
    }

    public function badges(Admin $admin): array
    {
        return Cache::remember('nav-badges:'.$admin->id, 20, function () use ($admin): array {
            $now = $this->reports->forAdmin($admin)->now();
            $requests = $admin->allowed('resellers.view') && empty($admin->bot_ids) ? ResellerRequest::query()->where('status', 'pending')->count() : 0;

            return array_filter(['receipts' => $now['receipts'], 'tickets' => $now['tickets'], 'failed_orders' => $now['failed_orders'], 'servers_down' => $now['servers_down'], 'requests' => $requests]);
        });
    }
}
