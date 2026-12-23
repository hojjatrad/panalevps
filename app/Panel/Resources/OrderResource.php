<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Jobs\FulfilOrder;
use App\Models\Order;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Orders\InvoicePdf;
use App\Services\Orders\OrderService;
use Illuminate\Database\Eloquent\Model;

final class OrderResource extends Resource
{
    public static function key(): string
    {
        return 'orders';
    }

    public static function model(): string
    {
        return Order::class;
    }

    public static function label(): string
    {
        return 'سفارش';
    }

    public static function plural(): string
    {
        return 'سفارش‌ها';
    }

    public static function permission(): string
    {
        return 'orders';
    }

    public static function icon(): string
    {
        return 'shopping-cart';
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
            Column::code('code', 'کد'), Column::text('user', 'کاربر')->value(fn (Order $o): string => $o->user->displayName()), Column::text('title', 'عنوان')->value(fn (Order $o): string => $o->title()), Column::money('total', 'مبلغ')->sortable(), Column::badge('status', 'وضعیت'),
            Column::text('error', 'خطا')->secondary(), Column::date('created_at', 'تاریخ')->sortable(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot', 'user', 'product', 'service'];
    }

    public function search(): array
    {
        return ['code', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('status', 'وضعیت', array_combine(array_column(OrderStatus::cases(), 'value'), array_map(fn (OrderStatus $s): string => $s->label(), OrderStatus::cases()))), Filter::make('type', 'نوع', array_combine(array_column(OrderType::cases(), 'value'), array_map(fn (OrderType $s): string => $s->label(), OrderType::cases()))), $this->botFilter()];
    }

    public function actions(): array
    {
        return [
            Action::make('retry', 'تلاش دوباره برای ساخت', 'arrow-clockwise', function (Order $o): string {
                $o->update(['status' => OrderStatus::Paid, 'attempts' => 0]);
                FulfilOrder::dispatch($o->id);

                return 'سفارش دوباره در صف ساخت قرار گرفت.';
            })->visible(fn (Order $o): bool => $o->paid_at !== null && in_array($o->status, [OrderStatus::Paid, OrderStatus::Failed, OrderStatus::Processing], true))->style('primary')->bulk(),
            Action::make('invoice', 'فاکتور PDF', 'file-pdf', fn (Order $o): array => ['message' => 'فاکتور آماده شد.', 'download' => route('panel.invoice', $o->id), 'invoice' => $o->id])->permission('view')
                ->visible(fn (Order $o): bool => app(InvoicePdf::class)->available($o)),
            Action::make('refund', 'بازگشت وجه', 'arrow-u-up-left', function (Order $o, array $in): string {
                app(OrderService::class)->refund($o->loadMissing('user'), (string) ($in['reason'] ?? '') ?: 'تصمیم مدیر', isset($in['amount']) ? (int) $in['amount'] : null);

                return 'مبلغ به کیف پول کاربر برگشت.';
            })->fields(Field::money('amount', 'مبلغ')->help('خالی یعنی کل مبلغ سفارش')->suffix('تومان'), Field::text('reason', 'دلیل'))->permission('refund')->style('danger')->confirm('مبلغ به کیف پول کاربر برمی‌گردد. سرویس ساخته‌شده حذف نمی‌شود.')
                ->visible(fn (Order $o): bool => $o->paid_at !== null && $o->status !== OrderStatus::Refunded && $o->total > 0),
            Action::make('cancel', 'لغو سفارش', 'x-circle', function (Order $o): string {
                app(OrderService::class)->cancel($o);

                return 'سفارش لغو شد.';
            })->visible(fn (Order $o): bool => $o->status === OrderStatus::Pending)->bulk(),
        ];
    }

    public function title(Model $record): string
    {
        return 'سفارش '.$record->getAttribute('code');
    }
}
