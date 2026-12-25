<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Enums\TxType;
use App\Models\Reseller;
use App\Models\ResellerInvoice;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Model;

final class ResellerInvoiceResource extends Resource
{
    public static function key(): string
    {
        return 'reseller-invoices';
    }

    public static function model(): string
    {
        return ResellerInvoice::class;
    }

    public static function label(): string
    {
        return 'قسط';
    }

    public static function plural(): string
    {
        return 'اقساط نمایندگان';
    }

    public static function permission(): string
    {
        return 'resellers';
    }

    public static function icon(): string
    {
        return 'calendar-dots';
    }

    public static function color(): string
    {
        return 'amber';
    }

    public static function scoped(): bool
    {
        return false;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::relation('reseller_id', 'نماینده', Reseller::class, 'title')->required(), Field::text('title', 'عنوان')->required()->rules('max:120'), Field::money('amount', 'مبلغ')->required()->rules('min:1000')->suffix('تومان'), Field::date('due_at', 'سررسید')->required()];
    }

    public function columns(): array
    {
        return [Column::text('reseller', 'نماینده')->value(fn (ResellerInvoice $i): string => $i->reseller->title), Column::text('title', 'عنوان'), Column::money('amount', 'مبلغ')->sortable(), Column::date('due_at', 'سررسید')->sortable(), Column::badge('state', 'وضعیت', ['paid' => ['پرداخت‌شده', 'emerald'], 'late' => ['عقب‌افتاده', 'rose'], 'open' => ['در انتظار', 'amber']])->value(fn (ResellerInvoice $i): string => $i->paid_at !== null ? 'paid' : ($i->due_at?->isPast() ? 'late' : 'open'))];
    }

    public function with(): array
    {
        return ['reseller.user'];
    }

    public function search(): array
    {
        return ['title', 'reseller.title'];
    }

    public function filters(): array
    {
        return [Filter::make('state', 'وضعیت', ['open' => 'در انتظار', 'late' => 'عقب‌افتاده', 'paid' => 'پرداخت‌شده'], fn ($q, string $v) => match ($v) {
            'paid' => $q->whereNotNull('paid_at'), 'late' => $q->whereNull('paid_at')->where('due_at', '<', now()), default => $q->whereNull('paid_at'),
        })];
    }

    public function actions(): array
    {
        return [Action::make('pay', 'دریافت شد', 'check-circle', function (ResellerInvoice $i): string {
            app(WalletService::class)->apply($i->reseller->user, TxType::Settlement, $i->amount - $i->paid_amount, $i->title, 'invoice:'.$i->id, $i);
            $i->update(['paid_amount' => $i->amount, 'paid_at' => now()]);

            return 'قسط دریافت و به حساب نماینده منظور شد.';
        })->permission('payments.edit')->style('success')->visible(fn (ResellerInvoice $i): bool => $i->paid_at === null)->confirm('مبلغ این قسط به حساب نماینده اضافه می‌شود.')];
    }
}
