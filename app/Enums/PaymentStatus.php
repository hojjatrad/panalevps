<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Review = 'review';
    case Paid = 'paid';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار پرداخت', self::Review => 'در انتظار تأیید', self::Paid => 'موفق', self::Failed => 'ناموفق', self::Rejected => 'ردشده', self::Expired => 'منقضی',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'slate', self::Review => 'amber', self::Paid => 'emerald', self::Failed, self::Rejected => 'rose', self::Expired => 'slate',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Review;
    }
}
