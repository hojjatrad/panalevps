<?php

declare(strict_types=1);

namespace App\Enums;

enum ServiceStatus: string
{
    case Pending = 'pending';
    case OnHold = 'on_hold';
    case Active = 'active';
    case Limited = 'limited';
    case Expired = 'expired';
    case Disabled = 'disabled';
    case Deleted = 'deleted';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در حال ساخت', self::OnHold => 'در انتظار اولین اتصال', self::Active => 'فعال', self::Limited => 'اتمام حجم',
            self::Expired => 'منقضی', self::Disabled => 'غیرفعال', self::Deleted => 'حذف‌شده',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Active => 'emerald', self::OnHold => 'sky', self::Limited => 'orange', self::Expired, self::Deleted => 'rose', self::Pending => 'amber', self::Disabled => 'slate',
        };
    }

    public function emoji(): string
    {
        return match ($this) {
            self::Active => '🟢', self::OnHold => '🔵', self::Limited => '🟠', self::Expired, self::Deleted => '🔴', self::Pending => '🟡', self::Disabled => '⚪️',
        };
    }
}
