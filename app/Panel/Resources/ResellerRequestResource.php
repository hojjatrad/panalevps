<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\Admin;
use App\Models\ResellerRequest;
use App\Models\ResellerTier;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Resellers\ResellerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class ResellerRequestResource extends Resource
{
    public static function key(): string
    {
        return 'reseller-requests';
    }

    public static function model(): string
    {
        return ResellerRequest::class;
    }

    public static function label(): string
    {
        return 'درخواست نمایندگی';
    }

    public static function plural(): string
    {
        return 'درخواست‌های نمایندگی';
    }

    public static function permission(): string
    {
        return 'resellers';
    }

    public static function icon(): string
    {
        return 'user-plus';
    }

    public static function color(): string
    {
        return 'amber';
    }

    public static function help(): string
    {
        return 'درخواست‌هایی که کاربران از داخل ربات فرستاده‌اند.';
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
        return [Column::text('user', 'کاربر')->value(fn (ResellerRequest $r): string => $r->user->displayName()), Column::text('text', 'متن درخواست')->value(fn (ResellerRequest $r): string => Str::limit((string) ($r->answers['text'] ?? ''), 160)), Column::badge('status', 'وضعیت', ['pending' => ['در انتظار', 'amber'], 'approved' => ['تأییدشده', 'emerald'], 'rejected' => ['ردشده', 'rose']]), Column::date('created_at', 'تاریخ')->sortable(), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot', 'user'];
    }

    public function search(): array
    {
        return ['user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('status', 'وضعیت', ['pending' => 'در انتظار', 'approved' => 'تأییدشده', 'rejected' => 'ردشده'])];
    }

    public function actions(): array
    {
        $pending = fn (ResellerRequest $r): bool => $r->status === 'pending';

        return [
            Action::make('approve', 'تأیید', 'check-circle', function (ResellerRequest $r, array $in, Admin $by): string {
                app(ResellerService::class)->approve($r, $by, isset($in['tier_id']) ? (int) $in['tier_id'] : null);

                return 'کاربر نماینده شد و به او اطلاع داده شد.';
            })->fields(Field::relation('tier_id', 'سطح', ResellerTier::class)->help('خالی یعنی پایین‌ترین سطح'))->style('success')->visible($pending),
            Action::make('reject', 'رد', 'x-circle', function (ResellerRequest $r, array $in, Admin $by): string {
                app(ResellerService::class)->reject($r, $by, (string) ($in['reason'] ?? ''));

                return 'درخواست رد شد.';
            })->fields(Field::text('reason', 'دلیل'))->style('danger')->visible($pending),
        ];
    }

    public function title(Model $record): string
    {
        return 'درخواست #'.$record->getKey();
    }
}
