<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Jobs\MigrateServer;
use App\Models\Location;
use App\Models\Server;
use App\Models\Service;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Vpn\ServerMonitor;
use App\Services\Vpn\ServiceManager;
use App\Vpn\Detect\SmartConnector;
use App\Vpn\PanelRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ServerResource extends Resource
{
    public const STATUS = ['up' => ['سالم', 'emerald'], 'down' => ['قطع', 'rose'], 'unknown' => ['بررسی‌نشده', 'slate']];

    public static function key(): string
    {
        return 'servers';
    }

    public static function model(): string
    {
        return Server::class;
    }

    public static function label(): string
    {
        return 'سرور';
    }

    public static function plural(): string
    {
        return 'سرورها';
    }

    public static function permission(): string
    {
        return 'servers';
    }

    public static function icon(): string
    {
        return 'hard-drives';
    }

    public static function color(): string
    {
        return 'teal';
    }

    public static function help(): string
    {
        return 'پنل‌های VPN شما. برای افزودن فقط آدرس و اطلاعات ورود را بدهید؛ نوع پنل خودکار تشخیص داده می‌شود.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    /** ساخت سرور از صفحه «اتصال هوشمند» انجام می‌شود، نه فرم معمولی. */
    public static function creatable(): bool
    {
        return false;
    }

    public function url(Model $record): string
    {
        return '/'.config('platform.panel_path').'/servers/'.$record->getKey();
    }

    public function fields(?Model $record): array
    {
        /** @var Server|null $record */
        $class = $record !== null ? (app(PanelRegistry::class)->all()[$record->driver] ?? null) : null;
        $auth = $class !== null ? $class::authMethods() : [];

        return [
            Field::text('name', 'نام')->required()->rules('max:80'), Field::relation('location_id', 'لوکیشن', Location::class)->placeholder('بدون لوکیشن'), Field::text('base_url', 'آدرس صفحه اصلی پنل (ورود)')->ltr()->rules('max:300')->help('آدرس صفحه ورود پنل، مثلاً https://panel.example.com')->tab('اتصال'),
            ...(in_array('api_key', $auth, true) ? [Field::secret('credentials.api_key', 'توکن / کلید API (آدرس API نیست)')->help('فقط توکن را کپی کنید، بدون کلمه Bearer')->tab('اتصال')] : []), ...(in_array('password', $auth, true) ? [Field::text('credentials.username', 'نام کاربری')->ltr()->tab('اتصال'), Field::secret('credentials.password', 'رمز')->tab('اتصال')] : []),
            ...(in_array('ssh', $auth, true) ? [Field::text('credentials.ssh_host', 'آدرس SSH')->ltr()->tab('اتصال'), Field::number('credentials.ssh_port', 'پورت SSH')->default(22)->tab('اتصال'), Field::text('credentials.ssh_user', 'کاربر SSH')->ltr()->tab('اتصال'), Field::secret('credentials.ssh_password', 'رمز SSH')->tab('اتصال'), Field::secret('credentials.ssh_key', 'کلید خصوصی SSH')->tab('اتصال')] : []),
            Field::toggle('options.insecure_tls', 'گواهی SSL نامعتبر پذیرفته شود')->tab('اتصال'), ...array_map(fn (Field $f): Field => $f->prefixed('options.')->tab('اتصال'), $class !== null ? $class::optionFields() : []),
            Field::number('capacity', 'ظرفیت سرویس فعال')->help('با پر شدن، فروش روی این سرور متوقف می‌شود. خالی یعنی نامحدود.'), Field::number('weight', 'وزن در تقسیم بار')->default(1)->rules('min:1', 'max:100'), Field::money('monthly_cost', 'هزینه ماهانه')->default(0)->suffix('تومان')->help('برای محاسبه سود هر سرور'),
            Field::text('sub_domain', 'دامنه لینک اشتراک این سرور')->ltr()->rules('max:200')->placeholder('https://de.example.com'), Field::toggle('accepts_sales', 'فروش جدید روی این سرور')->default(true)->help('با خاموش کردن، سرویس‌های فعلی کار می‌کنند ولی سرویس تازه ساخته نمی‌شود.'), $this->botField('اختصاصی برای ربات'), ...Field::schedule(),
        ];
    }

    /** اطلاعات ورود و تنظیمات هر پنل فرق دارد؛ مستندات همه را کنار هم نشان می‌دهد. */
    public function documentedFields(): array
    {
        $all = [];
        foreach (array_keys(app(PanelRegistry::class)->all()) as $driver) {
            foreach ($this->fields(new Server(['driver' => $driver])) as $field) {
                $all[$field->name] ??= $field;
            }
        }

        return array_values($all);
    }

    public function columns(): array
    {
        $labels = app(PanelRegistry::class)->options();

        return [
            Column::text('name', 'نام')->sortable(), Column::text('driver', 'پنل')->value(fn (Server $s): string => ($labels[$s->driver] ?? $s->driver).($s->driver_version ? ' '.$s->driver_version : '')), Column::text('location', 'لوکیشن')->value(fn (Server $s): ?string => $s->location?->label()),
            Column::badge('status', 'وضعیت', self::STATUS), Column::text('load', 'سرویس فعال')->value(fn (Server $s): string => Fa::digits((int) $s->live_count).' از '.($s->capacity === null ? '∞' : Fa::digits($s->capacity))), Column::text('ping_ms', 'پینگ')->value(fn (Server $s): ?string => $s->ping_ms !== null ? Fa::digits($s->ping_ms).' ms' : null)->secondary(),
            Column::badge('accepts_sales', 'فروش', ['1' => ['باز', 'emerald'], '0' => ['بسته', 'slate']])->secondary(),
        ];
    }

    public function query(Builder $query): void
    {
        $query->withCount(['services as live_count' => fn ($q) => $q->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])]);
    }

    public function with(): array
    {
        return ['location', 'bot'];
    }

    public function filters(): array
    {
        return [Filter::make('driver', 'پنل', fn (): array => app(PanelRegistry::class)->options()), Filter::make('status', 'وضعیت', array_map(fn (array $s): string => $s[0], self::STATUS)), Filter::make('location_id', 'لوکیشن', fn (): array => Location::query()->pluck('name', 'id')->all())];
    }

    public function actions(): array
    {
        return [
            Action::make('check', 'بررسی اتصال', 'pulse', function (Server $s): string {
                app(ServerMonitor::class)->check($s);

                return $s->status === 'up' ? 'اتصال سالم است؛ پینگ '.Fa::digits((int) $s->ping_ms).' میلی‌ثانیه.' : throw new ShopException('سرور پاسخ نداد: '.$s->last_error);
            })->style('success')->bulk(),
            Action::make('detect', 'تشخیص دوباره پنل', 'magnifying-glass', function (Server $s): string {
                app(ServerMonitor::class)->redetect($s);

                return 'نسخه، ساختار و قابلیت‌های پنل به‌روز شد.';
            }),
            Action::make('sync', 'همگام‌سازی مصرف', 'arrows-clockwise', fn (Server $s): string => Fa::digits(app(ServiceManager::class)->syncServer($s)).' سرویس به‌روز شد.')->bulk(),
            Action::make('selftest', 'تست با کاربر آزمایشی', 'flask', function (Server $s): array {
                return ['message' => 'نتیجه تست', 'steps' => app(SmartConnector::class)->selfTest($s)];
            })->confirm('یک کاربر آزمایشی ساخته، خوانده و بلافاصله حذف می‌شود.'),
            Action::make('migrate', 'انتقال همه کاربران', 'swap', function (Server $s, array $in): string {
                if ((int) $in['target_id'] === $s->id) {
                    throw new ShopException('سرور مقصد باید متفاوت باشد.');
                }
                MigrateServer::dispatch($s->id, (int) $in['target_id']);

                return 'انتقال در پس‌زمینه شروع شد. لینک اشتراک کاربران عوض نمی‌شود.';
            })->fields(Field::relation('target_id', 'سرور مقصد', Server::class, 'name', fn ($q) => $q->active()->where('driver', '!=', 'manual'))->required())->confirm('همه سرویس‌های زنده روی سرور مقصد ساخته و از این سرور حذف می‌شوند.')->style('primary')->visible(fn (Server $s): bool => $s->driver !== 'manual'),
        ];
    }

    public function dependents(Model $record): array
    {
        return ['سرویس' => Service::query()->where('server_id', $record->getKey())->whereNotIn('status', [ServiceStatus::Deleted, ServiceStatus::Expired])->count()];
    }

    public static function duplicable(): bool
    {
        return false;
    }
}
