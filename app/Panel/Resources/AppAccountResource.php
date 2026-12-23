<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\AppAccount;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Services\Vpn\CredentialService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AppAccountResource extends Resource
{
    public static function key(): string
    {
        return 'app-accounts';
    }

    public static function model(): string
    {
        return AppAccount::class;
    }

    public static function label(): string
    {
        return 'حساب نرم‌افزار';
    }

    public static function plural(): string
    {
        return 'حساب‌های نرم‌افزار';
    }

    public static function permission(): string
    {
        return 'services';
    }

    public static function icon(): string
    {
        return 'device-mobile';
    }

    public static function color(): string
    {
        return 'violet';
    }

    public static function help(): string
    {
        return 'نام کاربری و رمزی که مشتری با آن وارد نرم‌افزار اختصاصی شما می‌شود.';
    }

    public static function creatable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::number('max_devices', 'حداکثر دستگاه همزمان')->required()->default(2)->rules('min:1', 'max:50')];
    }

    public function columns(): array
    {
        return [Column::code('username', 'نام کاربری'), Column::text('user', 'کاربر')->value(fn (AppAccount $a): string => $a->user->displayName()), Column::text('service', 'سرویس')->value(fn (AppAccount $a): string => $a->service->name ?? 'همه سرویس‌ها')->secondary(), Column::text('devices', 'دستگاه‌ها')->value(fn (AppAccount $a): string => Fa::digits((int) $a->live_devices).' از '.Fa::digits($a->max_devices)), Column::date('last_login_at', 'آخرین ورود')->sortable(), $this->botColumn()];
    }

    public function query(Builder $query): void
    {
        $query->withCount(['devices as live_devices' => fn ($q) => $q->whereNull('revoked_at')]);
    }

    public function with(): array
    {
        return ['bot', 'user', 'service'];
    }

    public function search(): array
    {
        return ['username', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [$this->botFilter()];
    }

    public function toggle(Model $record, bool $active): void
    {
        /** @var AppAccount $record */
        app(CredentialService::class)->setActive($record, $active);
    }

    public function actions(): array
    {
        return [
            Action::make('show', 'نمایش رمز', 'eye', function (AppAccount $a): array {
                return ['message' => 'اطلاعات ورود', 'copy' => ['نام کاربری' => $a->username, 'رمز' => app(CredentialService::class)->reveal($a) ?? 'ذخیره نشده؛ رمز تازه بسازید']];
            }),
            Action::make('password', 'رمز تازه', 'key', function (AppAccount $a, array $in): array {
                return ['message' => 'رمز عوض شد و همه دستگاه‌ها خارج شدند.', 'copy' => ['نام کاربری' => $a->username, 'رمز' => app(CredentialService::class)->regenerate($a, ! empty($in['password']) ? (string) $in['password'] : null)]];
            })->fields(Field::text('password', 'رمز دلخواه')->ltr()->rules('min:8', 'max:64')->help('خالی یعنی رمز تصادفی قوی')),
            Action::make('logout', 'خروج همه دستگاه‌ها', 'sign-out', function (AppAccount $a): string {
                app(CredentialService::class)->logoutAll($a);

                return 'همه دستگاه‌ها خارج شدند.';
            })->bulk(),
        ];
    }

    public static function duplicable(): bool
    {
        return false;
    }
}
