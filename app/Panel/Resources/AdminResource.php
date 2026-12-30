<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\Role;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class AdminResource extends Resource
{
    public static function key(): string
    {
        return 'admins';
    }

    public static function model(): string
    {
        return Admin::class;
    }

    public static function label(): string
    {
        return 'مدیر';
    }

    public static function plural(): string
    {
        return 'مدیران';
    }

    public static function permission(): string
    {
        return 'admins';
    }

    public static function icon(): string
    {
        return 'user-gear';
    }

    public static function color(): string
    {
        return 'slate';
    }

    public static function help(): string
    {
        return 'با وارد کردن آیدی عددی تلگرام، مدیر می‌تواند از داخل ربات هم کارها را انجام دهد و با تلگرام وارد پنل شود.';
    }

    public static function inBot(): bool
    {
        return false;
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
        return [
            Field::text('name', 'نام')->required()->rules('max:80'), Field::text('email', 'ایمیل یا نام کاربری ورود')->required()->ltr()->rules('max:120', fn (?Model $r) => Rule::unique('admins', 'email')->ignore($r?->getKey())), Field::secret('password', 'رمز عبور')->required()->rules(Password::min(10)->letters()->numbers()),
            Field::relation('role_id', 'نقش', Role::class)->required(), Field::number('telegram_id', 'آیدی عددی تلگرام')->rules('max:9999999999999')->ltr(), Field::multi('bot_ids', 'فقط این ربات‌ها', fn (): array => Bot::query()->pluck('name', 'id')->all())->help('خالی یعنی همه ربات‌ها'), Field::tags('allowed_ips', 'فقط از این آی‌پی‌ها')->with('ltr', true)->help('خالی یعنی همه جا'), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    /** رمز نماینده‌ای که ادمین عوض کند، برای نمایش در ربات هم ذخیره می‌شود. */
    public function saved(Model $record, array $input, bool $created): void
    {
        if ($record instanceof Admin && ! empty($input['password']) && $input['password'] !== Field::MASK && Reseller::query()->where('admin_id', $record->getKey())->exists()) {
            $record->forceFill(['panel_password' => (string) $input['password']])->saveQuietly();
        }
    }

    public function saving(array $data, ?Model $record): array
    {
        /** @var Admin|null $record */
        $super = Role::query()->where('slug', 'super')->value('id');
        if (! $this->admin?->isSuper() && (($data['role_id'] ?? null) === $super || $record?->isSuper())) {
            throw new ShopException('فقط مدیر کل می‌تواند مدیر کل دیگری بسازد یا ویرایش کند.');
        }
        if ($record !== null && $record->isSuper() && isset($data['role_id']) && $data['role_id'] !== $super) {
            $this->assertNotLastSuper($record);
        }
        if (isset($data['bot_ids'])) {
            $data['bot_ids'] = $data['bot_ids'] === [] ? null : array_map('intval', $data['bot_ids']);
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام'), Column::code('email', 'ورود'), Column::text('role', 'نقش')->value(fn (Admin $a): ?string => $a->role?->name), Column::badge('two_factor', 'ورود دومرحله‌ای', ['1' => ['روشن', 'emerald'], '0' => ['خاموش', 'slate']])->value(fn (Admin $a): string => $a->two_factor_at !== null ? '1' : '0'), Column::date('last_login_at', 'آخرین ورود')->sortable(), Column::code('last_login_ip', 'آی‌پی')->secondary()];
    }

    public function with(): array
    {
        return ['role'];
    }

    public function search(): array
    {
        return ['name', 'email', 'telegram_id'];
    }

    public function actions(): array
    {
        return [Action::make('reset_2fa', 'خاموش کردن ورود دومرحله‌ای', 'shield-slash', function (Admin $a): string {
            $a->update(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_at' => null]);

            return 'ورود دومرحله‌ای خاموش شد؛ مدیر باید دوباره آن را فعال کند.';
        })->style('danger')->confirm('فقط وقتی این کار را بکنید که مدیر به گوشی‌اش دسترسی ندارد.')->visible(fn (Admin $a): bool => $a->two_factor_at !== null)];
    }

    public function toggle(Model $record, bool $active): void
    {
        /** @var Admin $record */
        $active || $this->assertNotLastSuper($record);
        $record->update(['is_active' => $active]);
    }

    public function trash(Model $record): void
    {
        /** @var Admin $record */
        $this->assertNotLastSuper($record);
        $record->delete();
    }

    private function assertNotLastSuper(Admin $admin): void
    {
        if ($admin->id === $this->admin?->id) {
            throw new ShopException('حساب خودتان را نمی‌توانید غیرفعال یا حذف کنید.');
        }
        if ($admin->isSuper() && ! $this->admin?->isSuper()) {
            throw new ShopException('فقط مدیر کل می‌تواند این حساب را تغییر دهد.');
        }
        if ($admin->isSuper() && Admin::query()->active()->where('role_id', $admin->role_id)->whereKeyNot($admin->id)->doesntExist()) {
            throw new ShopException('حداقل یک مدیر کل فعال باید بماند.');
        }
    }
}
