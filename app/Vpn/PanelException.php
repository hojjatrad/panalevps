<?php

declare(strict_types=1);

namespace App\Vpn;

use RuntimeException;
use Throwable;

/** خطای پنل با پیام فارسی و راه‌حل پیشنهادی. */
final class PanelException extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message, public readonly string $hint = '', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function auth(string $detail = ''): self
    {
        return new self('auth', 'ورود به پنل ناموفق بود'.($detail !== '' ? " ({$detail})" : '').'.', 'نام کاربری و رمز یا کلید API را دوباره بررسی کنید. اگر ورود دومرحله‌ای پنل روشن است، از کلید API استفاده کنید.');
    }

    public static function notFound(string $what = 'کاربر'): self
    {
        return new self('not_found', "{$what} روی پنل پیدا نشد.", 'ممکن است از داخل خود پنل حذف شده باشد.');
    }

    public static function unsupported(string $what): self
    {
        return new self('unsupported', "این پنل از «{$what}» پشتیبانی نمی‌کند.");
    }

    public static function response(int $status, string $body): self
    {
        $detail = trim(mb_substr(strip_tags($body), 0, 180));

        return match (true) {
            $status === 401 || $status === 403 => self::auth("کد {$status}"),
            $status === 404 => new self('not_found', 'آدرس یا مورد درخواستی روی پنل پیدا نشد (کد 404).', 'مسیر مخفی پنل (webBasePath یا Proxy Path) را کامل وارد کنید.'),
            $status === 409 => new self('conflict', 'این نام کاربری از قبل روی پنل وجود دارد.', 'پیشوند نام کاربری را در تنظیمات عوض کنید.'),
            $status >= 500 => new self('server', "پنل با خطای داخلی پاسخ داد (کد {$status}).", 'لاگ خود پنل را بررسی کنید و مطمئن شوید Xray در حال اجراست.'),
            default => new self('unknown', "پنل درخواست را رد کرد (کد {$status}): {$detail}"),
        };
    }

    public static function connection(Throwable $e): self
    {
        $m = $e->getMessage();

        return match (true) {
            str_contains($m, 'Could not resolve') => new self('dns', 'دامنه پنل پیدا نشد.', 'املای دامنه و رکورد DNS را بررسی کنید.', $e),
            str_contains($m, 'refused') => new self('refused', 'پورت پنل بسته است.', 'پورت را بررسی کنید و مطمئن شوید پنل روشن است.', $e),
            str_contains($m, 'timed out') || str_contains($m, 'timeout') => new self('timeout', 'پنل در زمان مجاز پاسخ نداد.', 'فایروال سرور یا محدودیت هاست را بررسی کنید؛ پورت خروجی هاست باید باز باشد.', $e),
            str_contains($m, 'SSL') || str_contains($m, 'certificate') => new self('tls', 'گواهی SSL پنل معتبر نیست.', 'گواهی معتبر نصب کنید یا گزینه «پذیرش گواهی Self-Signed» را روشن کنید.', $e),
            default => new self('network', 'اتصال به پنل برقرار نشد.', 'آدرس، پورت و فایروال را بررسی کنید.', $e),
        };
    }
}
