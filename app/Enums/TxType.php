<?php

declare(strict_types=1);

namespace App\Enums;

enum TxType: string
{
    case Deposit = 'deposit';
    case Purchase = 'purchase';
    case Refund = 'refund';
    case Commission = 'commission';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case Adjust = 'adjust';
    case Gift = 'gift';
    case Wholesale = 'wholesale';
    case Settlement = 'settlement';

    public function label(): string
    {
        return match ($this) {
            self::Deposit => 'شارژ کیف پول', self::Purchase => 'خرید', self::Refund => 'بازگشت وجه', self::Commission => 'پورسانت', self::TransferIn => 'دریافت از کاربر',
            self::TransferOut => 'انتقال به کاربر', self::Adjust => 'اصلاح توسط مدیر', self::Gift => 'هدیه', self::Wholesale => 'هزینه عمده نماینده', self::Settlement => 'تسویه نماینده',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Deposit, self::TransferIn => 'emerald', self::Purchase, self::TransferOut, self::Wholesale => 'rose', self::Refund, self::Settlement => 'sky', self::Commission, self::Gift => 'violet', self::Adjust => 'amber',
        };
    }
}
