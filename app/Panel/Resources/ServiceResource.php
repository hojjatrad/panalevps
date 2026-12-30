<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Notify\ServiceDelivery;
use App\Services\Orders\ReservationService;
use App\Services\Vpn\ServiceManager;
use Illuminate\Database\Eloquent\Model;

final class ServiceResource extends Resource
{
    public static function iconActions(): bool
    {
        return true;
    }

    public static function key(): string
    {
        return 'services';
    }

    public static function model(): string
    {
        return Service::class;
    }

    public static function label(): string
    {
        return 'سرویس';
    }

    public static function plural(): string
    {
        return 'سرویس‌ها';
    }

    public static function permission(): string
    {
        return 'services';
    }

    public static function icon(): string
    {
        return 'broadcast';
    }

    public static function color(): string
    {
        return 'teal';
    }

    public static function help(): string
    {
        return 'اشتراک‌های کاربران. هر تغییر، حذف یا خاموش کردن هم‌زمان روی پنل VPN هم انجام می‌شود.';
    }

    public static function creatable(): bool
    {
        return false;
    }

    public static function toggleable(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        // نماینده نباید حجم و زمان را رایگان زیاد کند؛ این فیلدها فقط با مجوز جدا دیده و پذیرفته می‌شوند
        $quota = $this->admin?->allowed('services.quota') ?? false;

        return [
            Field::text('name', 'نام')->required()->rules('max:80'), ...($quota ? [Field::gb('volume_bytes', 'حجم کل')->suffix('گیگابایت')->help('صفر یعنی نامحدود'), Field::date('expires_at', 'تاریخ انقضا')->help('خالی یعنی نامحدود'), Field::number('device_limit', 'محدودیت دستگاه')->default(0)] : []),
            Field::user('user_id', 'مالک')->required(), Field::relation('product_id', 'محصول تمدید', Product::class)->placeholder('بدون محصول'), Field::toggle('auto_renew', 'تمدید خودکار'),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        /** @var Service $record */
        $panel = [];
        foreach (['volume_bytes', 'device_limit'] as $key) {
            if (array_key_exists($key, $data) && (int) $data[$key] !== (int) $record->{$key}) {
                $panel[$key] = (int) $data[$key];
            }
        }
        if (array_key_exists('expires_at', $data) && ($data['expires_at']?->getTimestamp()) !== $record->expires_at?->getTimestamp()) {
            $panel['expires_at'] = $data['expires_at'];
        }
        if ($panel !== []) {
            app(ServiceManager::class)->edit($record->loadMissing('server', 'user', 'product'), $panel);
        }
        unset($data['volume_bytes'], $data['device_limit'], $data['expires_at']);

        return $data;
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام')->value(fn (Service $s): string => $s->name), Column::code('panel_username', 'نام در پنل')->secondary(), Column::text('user', 'کاربر')->value(fn (Service $s): string => $s->user->displayName()), Column::text('server', 'سرور')->value(fn (Service $s): ?string => $s->server?->name)->secondary(),
            Column::badge('status', 'وضعیت'), Column::progress('usage', 'مصرف')->value(fn (Service $s): ?float => $s->volume_bytes > 0 ? $s->usagePercent() : null), Column::date('expires_at', 'انقضا')->sortable(), Column::text('days', 'مانده')->value(fn (Service $s): string => $s->daysLeft() === null ? '∞' : Fa::days((int) $s->daysLeft()))->secondary(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot', 'user', 'server', 'product'];
    }

    public function search(): array
    {
        return ['name', 'panel_username', 'sub_token', 'user.first_name', 'user.username', 'user.telegram_id'];
    }

    public function filters(): array
    {
        return [Filter::make('status', 'وضعیت', array_combine(array_column(ServiceStatus::cases(), 'value'), array_map(fn (ServiceStatus $s): string => $s->label(), ServiceStatus::cases()))), Filter::make('server_id', 'سرور', fn (): array => Server::query()->limit(300)->pluck('name', 'id')->all()), Filter::make('product_id', 'محصول', fn (): array => Product::query()->limit(300)->pluck('name', 'id')->all()), Filter::make('expiring', 'انقضا', ['1' => 'تا فردا', '3' => 'تا ۳ روز', '7' => 'تا ۷ روز'], fn ($q, string $v) => $q->whereBetween('expires_at', [now(), now()->addDays((int) $v)])), $this->botFilter()];
    }

    public function toggle(Model $record, bool $active): void
    {
        /** @var Service $record */
        app(ServiceManager::class)->setActive($record->loadMissing('server', 'user', 'product'), $active, 'admin');
    }

    public function trash(Model $record): void
    {
        /** @var Service $record */
        app(ServiceManager::class)->delete($record->loadMissing('server', 'user', 'product'));
    }

    public function restore(Model $record): void
    {
        throw new ShopException('کاربر این سرویس از پنل VPN حذف شده است و برنمی‌گردد. برای کاربر سرویس تازه بسازید.');
    }

    public function actions(): array
    {
        $manager = fn (): ServiceManager => app(ServiceManager::class);
        $live = fn (Service $s): bool => $s->server !== null && $s->status !== ServiceStatus::Pending;

        return [
            Action::make('add_volume', 'افزودن حجم', 'plus-circle', function (Service $s, array $in) use ($manager): string {
                $manager()->addVolume($s, (int) round((float) $in['gb'] * 1024 ** 3));

                return 'حجم اضافه شد.';
            })->permission('quota')->fields(Field::decimal('gb', 'چند گیگ')->required()->rules('min:0.1'))->visible(fn (Service $s): bool => $live($s) && $s->volume_bytes > 0)->bulk(),
            Action::make('reserve', 'رزرو بعد از این سرویس', 'calendar-plus', function (Service $s, array $in): string {
                app(ReservationService::class)->reserveForAdmin($s, Product::query()->findOrFail((int) $in['product_id']));

                return 'رزرو ثبت شد و بدون هزینه است؛ بعد از پایان این سرویس، سرویس رزروی ساخته و فعال می‌شود.';
            })->fields(Field::select('product_id', 'محصول', fn (): array => Product::query()->orderBy('name')->pluck('name', 'id')->all())->required()),
            Action::make('add_days', 'افزودن زمان', 'calendar-plus', function (Service $s, array $in) use ($manager): string {
                $manager()->addDays($s, (int) $in['days']);

                return 'زمان اضافه شد.';
            })->permission('quota')->fields(Field::number('days', 'چند روز')->required()->rules('min:1', 'max:3650'))->visible(fn (Service $s): bool => $live($s) && ($s->expires_at !== null || $s->status === ServiceStatus::OnHold))->bulk(),
            Action::make('sync', 'به‌روزرسانی از پنل', 'arrows-clockwise', function (Service $s) use ($manager): string {
                $manager()->sync($s);

                return 'مصرف و وضعیت به‌روز شد.';
            })->visible($live)->bulk(),
            Action::make('reset', 'صفر کردن مصرف', 'eraser', function (Service $s) use ($manager): string {
                $manager()->resetUsage($s);

                return 'مصرف صفر شد.';
            })->permission('quota')->visible($live)->confirm('مصرف این سرویس صفر می‌شود و حجم کامل دوباره در دسترس کاربر قرار می‌گیرد.')->bulk(),
            Action::make('revoke', 'تعویض لینک', 'link-break', function (Service $s) use ($manager): string {
                $manager()->revoke($s);

                return 'لینک و کانفیگ‌ها عوض شدند.';
            })->visible(fn (Service $s): bool => $live($s) && ($s->server?->can('revoke') ?? false))->confirm('لینک و کانفیگ فعلی از کار می‌افتد و کاربر باید لینک تازه را وارد کند.'),
            Action::make('migrate', 'انتقال به سرور دیگر', 'swap', function (Service $s, array $in) use ($manager): string {
                $manager()->migrate($s, Server::query()->active()->findOrFail((int) $in['server_id']));

                return 'سرویس منتقل شد.';
            })->permission('quota')->fields(Field::relation('server_id', 'سرور مقصد', Server::class, 'name', fn ($q) => $q->active()->where('driver', '!=', 'manual'))->required())->visible($live)->bulk(),
            Action::make('resend', 'فرستادن دوباره برای کاربر', 'paper-plane-tilt', function (Service $s): string {
                app(ServiceDelivery::class)->one($s->user->loadMissing('bot'), $s);

                return 'مشخصات سرویس برای کاربر فرستاده شد.';
            })->visible($live),
        ];
    }
}
