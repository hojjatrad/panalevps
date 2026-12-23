<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\PaymentStatus;
use App\Exceptions\ShopException;
use App\Models\BankCard;
use App\Models\Payment;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class BankCardResource extends Resource
{
    public static function key(): string
    {
        return 'bank-cards';
    }

    public static function model(): string
    {
        return BankCard::class;
    }

    public static function label(): string
    {
        return 'کارت بانکی';
    }

    public static function plural(): string
    {
        return 'کارت‌های بانکی';
    }

    public static function permission(): string
    {
        return 'payments';
    }

    public static function icon(): string
    {
        return 'credit-card';
    }

    public static function color(): string
    {
        return 'emerald';
    }

    public static function help(): string
    {
        return 'برای کارت‌به‌کارت. کارت‌ها نوبتی و با رعایت سقف روزانه به کاربر نشان داده می‌شوند.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('number', 'شماره کارت')->required()->ltr()->placeholder('6037-9911-1234-5678'), Field::text('holder', 'به نام')->required()->rules('max:80'), Field::text('bank', 'بانک')->rules('max:40'), Field::text('sheba', 'شماره شبا')->ltr()->rules('regex:/^(IR)?\\d{24}$/i'),
            Field::money('daily_limit', 'سقف دریافت روزانه')->suffix('تومان')->help('خالی یعنی بدون سقف'), $this->botField(), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (isset($data['number'])) {
            $data['number'] = (string) preg_replace('/\\D/', '', Fa::en((string) $data['number']));
            $sum = 0;
            foreach (str_split(strrev($data['number'])) as $i => $digit) {
                $n = (int) $digit * ($i % 2 === 1 ? 2 : 1);
                $sum += $n > 9 ? $n - 9 : $n;
            }
            if (strlen($data['number']) !== 16 || $sum % 10 !== 0) {
                throw new ShopException('شماره کارت معتبر نیست. ۱۶ رقم را دوباره بررسی کنید.');
            }
        }

        return $data;
    }

    public function columns(): array
    {
        return [
            Column::code('number', 'شماره کارت')->value(fn (BankCard $c): string => trim(chunk_split($c->number, 4, ' '))), Column::text('holder', 'به نام'), Column::text('bank', 'بانک')->secondary(),
            Column::money('today', 'دریافتی امروز')->value(fn (BankCard $c): int => (int) Payment::query()->where('bank_card_id', $c->id)->where('status', PaymentStatus::Paid)->where('paid_at', '>=', now((string) config('platform.display_timezone'))->startOfDay()->utc())->sum('amount')), Column::money('daily_limit', 'سقف روزانه')->secondary(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['number', 'holder', 'bank'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }
}
