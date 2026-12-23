<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Enums\PaymentStatus;
use App\Models\Admin;
use App\Models\Payment;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Payments\GatewayRegistry;
use App\Services\Orders\PaymentService;
use Illuminate\Database\Eloquent\Model;

final class PaymentResource extends Resource
{
    public static function key(): string
    {
        return 'payments';
    }

    public static function model(): string
    {
        return Payment::class;
    }

    public static function label(): string
    {
        return 'پرداخت';
    }

    public static function plural(): string
    {
        return 'پرداخت‌ها';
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

    public function fields(?Model $record): array
    {
        return [];
    }

    public function columns(): array
    {
        return [
            Column::number('id', 'شماره'), Column::text('user', 'کاربر')->value(fn (Payment $p): string => $p->user->displayName()), Column::money('amount', 'مبلغ')->sortable(), Column::text('method', 'روش')->value(fn (Payment $p): string => $p->method->title ?? $p->gateway),
            Column::badge('status', 'وضعیت'), Column::code('reference', 'کد پیگیری')->value(fn (Payment $p): ?string => $p->reference ?: $p->txid)->secondary(), Column::text('for', 'بابت')->value(fn (Payment $p): string => $p->order?->title() ?? 'شارژ کیف پول')->secondary(), Column::date('created_at', 'تاریخ')->sortable(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot', 'user', 'method', 'order.product', 'order.service', 'bankCard'];
    }

    public function search(): array
    {
        return ['reference', 'txid', 'authority', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('status', 'وضعیت', array_combine(array_column(PaymentStatus::cases(), 'value'), array_map(fn (PaymentStatus $s): string => $s->label(), PaymentStatus::cases()))), Filter::make('gateway', 'درگاه', fn (): array => app(GatewayRegistry::class)->options()), $this->botFilter()];
    }

    public function actions(): array
    {
        return [
            Action::make('approve', 'تأیید پرداخت', 'check-circle', function (Payment $p, array $in, Admin $by): string {
                app(PaymentService::class)->approve($p, $by, isset($in['amount']) ? (int) $in['amount'] : null);

                return 'پرداخت تأیید و کیف پول شارژ شد.';
            })->fields(Field::money('amount', 'مبلغ واریزی')->help('اگر کاربر مبلغ دیگری واریز کرده، همان را بنویسید. خالی یعنی مبلغ فاکتور.')->suffix('تومان'))->permission('approve')->style('success')->visible(fn (Payment $p): bool => $p->status !== PaymentStatus::Paid),
            Action::make('reject', 'رد پرداخت', 'x-circle', function (Payment $p, array $in, Admin $by): string {
                app(PaymentService::class)->reject($p, $by, (string) ($in['reason'] ?? ''));

                return 'پرداخت رد شد و به کاربر اطلاع داده شد.';
            })->fields(Field::text('reason', 'دلیل')->help('برای کاربر فرستاده می‌شود.'))->permission('approve')->style('danger')->visible(fn (Payment $p): bool => $p->status->isOpen()),
            Action::make('check', 'بررسی دوباره با درگاه', 'arrow-clockwise', function (Payment $p): string {
                $result = app(PaymentService::class)->check($p);

                return $result->status === 'paid' ? 'پرداخت تأیید شد.' : ($result->message ?: 'پرداخت هنوز تأیید نشده است.');
            })->permission('approve')->visible(fn (Payment $p): bool => $p->status !== PaymentStatus::Paid && $p->status !== PaymentStatus::Rejected)->bulk(),
        ];
    }

    public function title(Model $record): string
    {
        return 'پرداخت #'.$record->getKey();
    }
}
