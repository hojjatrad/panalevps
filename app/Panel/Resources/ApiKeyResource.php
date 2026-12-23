<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Security\Permissions;
use App\Exceptions\ShopException;
use App\Models\ApiKey;
use App\Models\Bot;
use App\Models\Reseller;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class ApiKeyResource extends Resource
{
    public static function key(): string
    {
        return 'api-keys';
    }

    public static function model(): string
    {
        return ApiKey::class;
    }

    public static function label(): string
    {
        return 'کلید API';
    }

    public static function plural(): string
    {
        return 'کلیدهای API';
    }

    public static function permission(): string
    {
        return 'settings';
    }

    public static function icon(): string
    {
        return 'key';
    }

    public static function color(): string
    {
        return 'slate';
    }

    public static function help(): string
    {
        return 'برای فروش از راه سایت (مثل ووکامرس) یا وصل کردن برنامه دیگر. کلید فقط یک بار نمایش داده می‌شود.';
    }

    public static function links(): array
    {
        return [['label' => 'مستندات API', 'url' => '/docs/api', 'icon' => 'book-open-text']];
    }

    public static function inBot(): bool
    {
        return false;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        $limited = ($this->admin->bot_ids ?? []) !== [];

        return [
            Field::text('name', 'نام')->required()->rules('max:80')->placeholder('سایت فروشگاه'), $this->botField('فروش و دسترسی در ربات')->help($limited ? '' : 'خالی یعنی دسترسی به همه ربات‌ها و فروش در ربات اصلی.'),
            Field::make('permissions', 'abilities', 'دسترسی‌ها')->rules('array')->full()->with('sections', $this->sections())->with('explicit', $limited)->help('هر کلید را فقط با دسترسی‌های لازم بسازید.'),
            ...($limited ? [] : [Field::user('user_id', 'کیف پول نماینده')->help('اگر نماینده‌ای را انتخاب کنید، خریدهای این کلید با قیمت نمایندگی از کیف پول او کم می‌شود و کلید فقط اجازه فروش دارد.')]),
            Field::tags('allowed_ips', 'فقط از این آی‌پی‌ها')->with('ltr', true)->help('خالی یعنی همه. محدوده هم پذیرفته می‌شود، مثل 10.0.0.0/24'), Field::number('rate_limit', 'سقف درخواست در دقیقه')->default(60)->rules('min:1', 'max:6000'), Field::date('expires_at', 'انقضا')->help('خالی یعنی بدون انقضا'), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public function saving(array $data, ?Model $record): array
    {
        if ($record === null && ! setting('reseller.api', true) && Bot::query()->find((int) ($data['bot_id'] ?? 0))?->isReseller()) {
            throw new ShopException('ساخت کلید API برای نمایندگان خاموش است. به پشتیبانی پیام دهید.');
        }
        if (array_key_exists('abilities', $data)) {
            $valid = [...Permissions::keys(), ...array_map(fn (string $s): string => $s.'.*', array_keys(Permissions::ALL)), 'shop.sell', 'shop.*'];
            $data['abilities'] = array_values(array_intersect((array) $data['abilities'], $valid));
            if (array_filter(Permissions::expand($data['abilities']), fn (string $a): bool => ! $this->grantable($a)) !== []) {
                throw new ShopException('نمی‌توانید به کلید دسترسی‌ای بدهید که خودتان ندارید.');
            }
        }
        $owner = $data['user_id'] ?? null;
        if ($owner !== null) {
            if (Reseller::query()->where('user_id', $owner)->doesntExist()) {
                throw new ShopException('این کاربر نماینده نیست. اول او را از صفحه کاربر به نماینده تبدیل کنید.');
            }
            $data['abilities'] = ['shop.sell'];
        }
        if (($data['abilities'] ?? $record?->getAttribute('abilities') ?? []) === []) {
            throw new ShopException('حداقل یک دسترسی را انتخاب کنید.');
        }
        foreach ((array) ($data['allowed_ips'] ?? []) as $ip) {
            [$address, $mask] = array_pad(explode('/', (string) $ip, 2), 2, null);
            if (filter_var($address, FILTER_VALIDATE_IP) === false || ($mask !== null && (! ctype_digit($mask) || (int) $mask > (str_contains((string) $address, ':') ? 128 : 32)))) {
                throw new ShopException('آی‌پی «'.$ip.'» درست نیست.');
            }
        }

        return $data;
    }

    public function create(array $data, array $input): Model
    {
        [$key, $plain] = ApiKey::issue($data);
        session()->flash('copy', ['کلید API' => $plain]);
        $key->setAttribute('plain', $plain);
        $key->syncOriginal();

        return $key;
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام'), Column::code('prefix', 'شروع کلید')->value(fn (ApiKey $k): string => $k->prefix.'…'),
            Column::text('abilities', 'دسترسی‌ها')->value(fn (ApiKey $k): string => collect($k->abilities)->map(fn (string $a): string => $this->abilityLabel($a))->implode('، '))->secondary(),
            Column::text('user', 'کیف پول')->value(fn (ApiKey $k): string => $k->user?->displayName() ?? 'پرداخت در سایت')->secondary(), $this->botColumn(), Column::date('last_used_at', 'آخرین استفاده')->sortable(),
        ];
    }

    public function with(): array
    {
        return ['bot', 'user'];
    }

    public function actions(): array
    {
        return [
            Action::make('rotate', 'ساخت کلید تازه', 'arrows-clockwise', fn (ApiKey $k): array => ['message' => 'کلید تازه ساخته شد. کلید قبلی دیگر کار نمی‌کند.', 'copy' => ['کلید API' => $k->rotate()]])
                ->confirm('کلید فعلی همان لحظه از کار می‌افتد و باید کلید تازه را در سایت یا برنامه بگذارید.')->style('danger'),
        ];
    }

    /** @return array<string, array{label:string, actions:array<string,string>}> فقط چیزهایی که همین مدیر می‌تواند بدهد */
    private function sections(): array
    {
        $out = [];
        foreach (['shop' => ['label' => 'فروش از راه API', 'actions' => ['sell' => 'ثبت سفارش و تحویل سرویس']]] + Permissions::ALL as $key => $section) {
            $actions = array_filter($section['actions'], fn (string $action): bool => $this->grantable($key.'.'.$action), ARRAY_FILTER_USE_KEY);
            if ($actions !== []) {
                $out[$key] = ['label' => $section['label'], 'actions' => $actions];
            }
        }

        return $out;
    }

    /** فروش یعنی ثبت پول دریافت‌شده در سایت؛ پس فقط کسی آن را می‌دهد که خودش بتواند موجودی کاربر را تغییر دهد. */
    private function grantable(string $ability): bool
    {
        if ($this->admin === null) {
            return true;
        }

        return $this->admin->allowed($ability === 'shop.sell' ? 'users.balance' : $ability);
    }

    private function abilityLabel(string $ability): string
    {
        [$section, $action] = array_pad(explode('.', $ability, 2), 2, '*');

        return match (true) {
            $ability === '*' => 'همه بخش‌ها', $section === 'shop' => 'فروش', ! isset(Permissions::ALL[$section]) => $ability, default => Permissions::ALL[$section]['label'].($action === '*' ? '' : ' ('.(Permissions::ALL[$section]['actions'][$action] ?? $action).')'),
        };
    }
}
