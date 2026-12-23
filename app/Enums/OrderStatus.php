<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار پرداخت', self::Paid => 'پرداخت‌شده', self::Processing => 'در حال آماده‌سازی', self::Completed => 'تکمیل‌شده',
            self::Failed => 'ناموفق', self::Cancelled => 'لغوشده', self::Expired => 'منقضی', self::Refunded => 'بازگشت وجه',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'amber', self::Paid, self::Processing => 'sky', self::Completed => 'emerald', self::Failed => 'rose', self::Refunded => 'violet', default => 'slate',
        };
    }
}
