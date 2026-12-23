<?php

declare(strict_types=1);

namespace App\Core\Security;

/** فهرست همه مجوزها. نقش‌ها، منوی پنل و دکمه‌های مدیریت داخل ربات از همین‌جا کنترل می‌شوند. */
final class Permissions
{
    /** @var array<string, array{label:string, actions:array<string,string>}> */
    public const ALL = [
        'reports' => ['label' => 'داشبورد و گزارش مالی', 'actions' => ['view' => 'مشاهده', 'export' => 'خروجی گرفتن']],
        'users' => ['label' => 'کاربران', 'actions' => ['view' => 'مشاهده', 'edit' => 'ویرایش و مسدود کردن', 'balance' => 'تغییر موجودی', 'message' => 'ارسال پیام', 'delete' => 'حذف']],
        'orders' => ['label' => 'سفارش‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'تلاش دوباره و لغو', 'refund' => 'بازگشت وجه']],
        'payments' => ['label' => 'پرداخت‌ها و رسیدها', 'actions' => ['view' => 'مشاهده', 'approve' => 'تأیید و رد رسید', 'edit' => 'درگاه‌ها و کارت‌های بانکی']],
        'services' => ['label' => 'سرویس‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'ویرایش و خاموش و روشن', 'quota' => 'تغییر رایگان حجم، زمان و سرور', 'delete' => 'حذف']],
        'catalog' => ['label' => 'محصولات و دسته‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'ساخت و ویرایش', 'delete' => 'حذف']],
        'discounts' => ['label' => 'قیمت ویژه، کد تخفیف و کارت هدیه', 'actions' => ['view' => 'مشاهده', 'edit' => 'ساخت و ویرایش', 'delete' => 'حذف']],
        'servers' => ['label' => 'سرورها', 'actions' => ['view' => 'مشاهده', 'edit' => 'اتصال و ویرایش', 'delete' => 'حذف']],
        'resellers' => ['label' => 'نمایندگان', 'actions' => ['view' => 'مشاهده', 'edit' => 'تأیید و ویرایش', 'delete' => 'حذف']],
        'tickets' => ['label' => 'پشتیبانی', 'actions' => ['view' => 'مشاهده', 'reply' => 'پاسخ دادن', 'edit' => 'دپارتمان و پاسخ آماده']],
        'marketing' => ['label' => 'پیام همگانی و کمپین', 'actions' => ['view' => 'مشاهده', 'edit' => 'ساخت و ارسال', 'delete' => 'حذف']],
        'content' => ['label' => 'منو، متن‌ها و آموزش‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'ویرایش', 'delete' => 'حذف']],
        'bots' => ['label' => 'ربات‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'ساخت و ویرایش', 'delete' => 'حذف']],
        'admins' => ['label' => 'مدیران و نقش‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'ساخت و ویرایش', 'delete' => 'حذف']],
        'settings' => ['label' => 'تنظیمات', 'actions' => ['view' => 'مشاهده', 'edit' => 'تغییر']],
        'system' => ['label' => 'بکاپ، آپدیت و ماژول‌ها', 'actions' => ['view' => 'مشاهده', 'edit' => 'اجرا']],
    ];

    /**
     * نقش‌های پیش‌فرض نصب.
     *
     * @return array<string, array{name:string, permissions:list<string>}>
     */
    public static function defaultRoles(): array
    {
        return [
            'super' => ['name' => 'مدیر کل', 'permissions' => ['*']],
            'sales' => ['name' => 'فروش', 'permissions' => ['reports.view', 'users.view', 'users.message', 'orders.*', 'payments.view', 'payments.approve', 'services.view', 'services.edit', 'services.quota', 'catalog.*', 'discounts.*', 'marketing.*', 'resellers.view']],
            'support' => ['name' => 'پشتیبان', 'permissions' => ['users.view', 'users.message', 'orders.view', 'payments.view', 'services.view', 'services.edit', 'servers.view', 'tickets.*', 'content.view']],
            'accountant' => ['name' => 'حسابدار', 'permissions' => ['reports.*', 'users.view', 'orders.view', 'orders.refund', 'payments.*', 'resellers.view']],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::ALL as $section => $info) {
            foreach (array_keys($info['actions']) as $action) {
                $keys[] = $section.'.'.$action;
            }
        }

        return $keys;
    }

    /**
     * «*» و «بخش.*» به تک‌تک مجوزها باز می‌شوند تا مقایسه با دسترسی یک مدیر محدود دقیق باشد.
     *
     * @param  iterable<string>  $granted
     * @return list<string>
     */
    public static function expand(iterable $granted): array
    {
        $out = [];
        foreach ($granted as $permission) {
            [$section, $action] = array_pad(explode('.', $permission, 2), 2, '*');
            array_push($out, ...match (true) {
                $permission === '*' => [...self::keys(), 'shop.sell'],
                $action !== '*' => [$permission],
                $section === 'shop' => ['shop.sell'],
                default => array_map(fn (string $a): string => $section.'.'.$a, array_keys(self::ALL[$section]['actions'] ?? [])),
            });
        }

        return array_values(array_unique($out));
    }
}
