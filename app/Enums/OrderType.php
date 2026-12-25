<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderType: string
{
    case New = 'new';
    case Renew = 'renew';
    case Volume = 'volume';
    case Days = 'days';
    case Location = 'location';
    case GiftCard = 'gift_card';

    public function label(): string
    {
        return match ($this) {
            self::New => 'خرید سرویس', self::Renew => 'تمدید', self::Volume => 'افزایش حجم', self::Days => 'افزایش زمان', self::Location => 'تغییر لوکیشن', self::GiftCard => 'کارت هدیه',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New => 'indigo', self::Renew => 'emerald', self::Volume => 'sky', self::Days => 'amber', self::Location => 'teal', self::GiftCard => 'pink',
        };
    }

    /** کارت هدیه و تغییر لوکیشن قیمت ثابت دارند و کد تخفیف محصول رویشان معنی ندارد. */
    public function acceptsCoupon(): bool
    {
        return ! in_array($this, [self::GiftCard, self::Location], true);
    }
}
