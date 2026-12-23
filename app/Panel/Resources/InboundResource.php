<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Models\Inbound;
use App\Models\Server;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Vpn\InboundService;
use App\Vpn\PanelRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** ورودی‌های سرورها. خاموش کردن، فروش روی همان ورودی را متوقف می‌کند و به کاربران فعلی کاری ندارد. */
final class InboundResource extends Resource
{
    public const STATE = ['on' => ['روشن', 'emerald'], 'off' => ['خاموش روی پنل', 'slate'], 'gone' => ['از پنل حذف شده', 'rose']];

    public static function key(): string
    {
        return 'inbounds';
    }

    public static function model(): string
    {
        return Inbound::class;
    }

    public static function label(): string
    {
        return 'اینباند';
    }

    public static function plural(): string
    {
        return 'اینباندها';
    }

    public static function permission(): string
    {
        return 'servers';
    }

    public static function icon(): string
    {
        return 'plugs';
    }

    public static function color(): string
    {
        return 'teal';
    }

    public static function help(): string
    {
        return 'اینباندها، گروه‌ها یا سرویس‌هایی که روی پنل‌های شما هستند و خودکار خوانده می‌شوند. با خاموش کردن هرکدام، سرویس تازه‌ای روی آن ساخته نمی‌شود ولی کاربران فعلی وصل می‌مانند.';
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
        if ($record !== null && $record->exists) {
            return [Field::text('name', 'نام در پنل فروش')->required()->rules('max:120')->help('اگر «تغییر پروتکل» برای کاربران روشن باشد، همین نام را می‌بینند. نام روی خود پنل VPN عوض نمی‌شود.'), Field::text('note', 'یادداشت')->rules('max:300'), ...Field::schedule()];
        }
        $presets = $this->presets();

        return [
            Field::relation('server_id', 'سرور', Server::class, 'name', fn ($q) => $q->whereIn('driver', $this->inbounds()->managers()))->required()->help('ساخت از اینجا فقط برای پنل‌های خانواده X-UI ممکن است. در بقیه، اینباند را در خود پنل بسازید؛ خودش در این فهرست دیده می‌شود.'),
            Field::text('name', 'نام')->required()->rules('max:120')->placeholder('آلمان - Reality'), Field::select('preset', 'نوع', $presets)->required()->default((string) array_key_first($presets)), Field::number('port', 'پورت')->rules('min:1', 'max:65535')->help('خالی یعنی یک پورت آزاد خودکار انتخاب شود. پورت را در فایروال سرور هم باز کنید.'),
            Field::text('sni', 'دامنه پوششی (SNI)')->ltr()->placeholder('www.nvidia.com')->showIf('preset', 'vless_reality')->help('یک سایت معروف خارجی که TLS 1.3 دارد و در ایران فیلتر نیست.'), Field::text('path', 'مسیر WebSocket')->ltr()->placeholder('/ws')->showIf('preset', 'vless_ws', 'vmess_ws'), Field::text('host', 'دامنه')->ltr()->placeholder('cdn.example.com')->showIf('preset', 'vless_ws', 'vmess_ws', 'trojan_tls'),
            Field::text('cert', 'مسیر فایل گواهی روی سرور')->ltr()->placeholder('/root/cert/example.com/fullchain.pem')->showIf('preset', 'vless_ws', 'vmess_ws', 'trojan_tls'), Field::text('key', 'مسیر فایل کلید روی سرور')->ltr()->placeholder('/root/cert/example.com/privkey.pem')->showIf('preset', 'vless_ws', 'vmess_ws', 'trojan_tls'),
        ];
    }

    public function documentedFields(): array
    {
        $all = [];
        $existing = new Inbound;
        $existing->exists = true;
        foreach ([...$this->fields(null), ...$this->fields($existing)] as $field) {
            $all[$field->name] ??= $field;
        }

        return array_values($all);
    }

    public function create(array $data, array $input): Model
    {
        $server = Server::query()->whereKey((int) ($data['server_id'] ?? 0))->first() ?? throw new ShopException('سرور را انتخاب کنید.');

        return $this->inbounds()->create($server, $data + $input);
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام')->sortable(), Column::text('server', 'سرور')->value(fn (Inbound $i): ?string => $i->server?->name), Column::text('protocol', 'نوع')->value(fn (Inbound $i): string => trim($i->protocol.($i->port !== null ? ' • '.$i->port : ''))),
            Column::badge('state', 'روی پنل', self::STATE)->value(fn (Inbound $i): string => $i->missing_at !== null ? 'gone' : ($i->remote_enabled ? 'on' : 'off')), Column::text('note', 'یادداشت')->secondary(),
        ];
    }

    public function order(Builder $query): void
    {
        $query->orderBy('server_id')->orderBy('sort')->orderBy('id');
    }

    public function search(): array
    {
        return ['name', 'remote_id', 'server.name'];
    }

    public function with(): array
    {
        return ['server'];
    }

    public function filters(): array
    {
        return [Filter::make('server_id', 'سرور', fn (): array => Server::query()->orderBy('sort')->limit(300)->pluck('name', 'id')->all())];
    }

    public function actions(): array
    {
        $managed = fn (Inbound $i): bool => $i->missing_at === null && $this->inbounds()->manager($i->server) !== null;

        return [
            Action::make('refresh', 'خواندن دوباره از پنل', 'arrows-clockwise', fn (Inbound $i): string => Fa::digits($this->inbounds()->refresh($i->server ?? throw new ShopException('سرور این اینباند حذف شده است.'))).' اینباند از پنل خوانده شد.'),
            Action::make('remote_off', 'خاموش کردن روی پنل', 'pause-circle', function (Inbound $i): string {
                $this->inbounds()->switchRemote($i, false);

                return 'اینباند روی پنل خاموش شد.';
            })->confirm('همه کاربران این اینباند همین حالا قطع می‌شوند. اگر فقط می‌خواهید فروش متوقف شود، کلید فعال بودن را خاموش کنید.')->style('danger')->visible(fn (Inbound $i): bool => $i->remote_enabled && $managed($i)),
            Action::make('remote_on', 'روشن کردن روی پنل', 'pulse', function (Inbound $i): string {
                $this->inbounds()->switchRemote($i, true);

                return 'اینباند روی پنل روشن شد.';
            })->style('success')->visible(fn (Inbound $i): bool => ! $i->remote_enabled && $managed($i)),
        ];
    }

    public function dependents(Model $record): array
    {
        /** @var Inbound $record */
        return ['محصولی که فقط همین را دارد' => $this->inbounds()->productsRelyingOn($record)];
    }

    /** حذف دائمی، اینباند را از خود پنل هم پاک می‌کند؛ فقط وقتی کاربری روی آن نباشد. */
    public function destroy(Model $record): void
    {
        /** @var Inbound $record */
        $this->inbounds()->deleteRemote($record);
        $record->forceDelete();
    }

    /** @return array<string,string> */
    private function presets(): array
    {
        $out = [];
        foreach ($this->inbounds()->managers() as $driver) {
            $out += app(PanelRegistry::class)->all()[$driver]::inboundPresets();
        }

        return $out;
    }

    private function inbounds(): InboundService
    {
        return app(InboundService::class);
    }
}
