<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Enums\TxType;
use App\Models\WalletTransaction;
use App\Panel\Column;
use App\Panel\Filter;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class TransactionResource extends Resource
{
    public static function key(): string
    {
        return 'transactions';
    }

    public static function model(): string
    {
        return WalletTransaction::class;
    }

    public static function label(): string
    {
        return 'تراکنش';
    }

    public static function plural(): string
    {
        return 'تراکنش‌های کیف پول';
    }

    public static function permission(): string
    {
        return 'payments';
    }

    public static function icon(): string
    {
        return 'arrows-left-right';
    }

    public static function color(): string
    {
        return 'emerald';
    }

    public static function creatable(): bool
    {
        return false;
    }

    public static function editable(): bool
    {
        return false;
    }

    public static function deletable(): bool
    {
        return false;
    }

    public static function scoped(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [];
    }

    public function columns(): array
    {
        return [Column::number('id', 'شماره'), Column::text('user', 'کاربر')->value(fn (WalletTransaction $t): string => $t->user->displayName()), Column::text('type', 'نوع')->value(fn (WalletTransaction $t): string => $t->type->label()), Column::money('amount', 'مبلغ')->sortable(), Column::money('balance_after', 'موجودی بعد')->secondary(), Column::text('description', 'شرح')->secondary(), Column::date('created_at', 'تاریخ')->sortable()];
    }

    public function with(): array
    {
        return ['user'];
    }

    public function search(): array
    {
        return ['description', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('type', 'نوع', array_combine(array_column(TxType::cases(), 'value'), array_map(fn (TxType $t): string => $t->label(), TxType::cases()))), $this->botFilter()];
    }
}
