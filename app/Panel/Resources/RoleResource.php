<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Security\Permissions;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Role;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class RoleResource extends Resource
{
    public static function key(): string
    {
        return 'roles';
    }

    public static function model(): string
    {
        return Role::class;
    }

    public static function label(): string
    {
        return 'نقش';
    }

    public static function plural(): string
    {
        return 'نقش‌ها و دسترسی‌ها';
    }

    public static function permission(): string
    {
        return 'admins';
    }

    public static function icon(): string
    {
        return 'shield-check';
    }

    public static function color(): string
    {
        return 'slate';
    }

    public static function help(): string
    {
        return 'هر مدیر یک نقش دارد. نقش «مدیر کل» همیشه همه دسترسی‌ها را دارد.';
    }

    public static function inBot(): bool
    {
        return false;
    }

    public static function scoped(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('name', 'نام نقش')->required()->rules('max:60'), Field::make('permissions', 'permissions', 'دسترسی‌ها')->rules('array')->full()->with('sections', Permissions::ALL)->with('explicit', $this->admin?->role?->slug !== 'super'), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function saving(array $data, ?Model $record): array
    {
        if ($record?->getAttribute('slug') === 'super') {
            return array_intersect_key($data, ['name' => 1]); // دسترسی مدیر کل قابل کم کردن نیست
        }
        if (array_key_exists('permissions', $data)) {
            $valid = [...Permissions::keys(), ...array_map(fn (string $s): string => $s.'.*', array_keys(Permissions::ALL))];
            $data['permissions'] = array_values(array_intersect((array) $data['permissions'], $valid));
            // هیچ مدیری نمی‌تواند نقشی با دسترسی بیشتر از خودش بسازد
            if (array_filter(Permissions::expand($data['permissions']), fn (string $p): bool => ! ($this->admin?->allowed($p) ?? false)) !== []) {
                throw new ShopException('نمی‌توانید دسترسی‌ای بدهید که خودتان ندارید.');
            }
        }
        if ($record === null) {
            $data['slug'] = 'role-'.Str::lower(Str::random(8));
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام'), Column::number('count', 'مدیر')->value(fn (Role $r): int => $r->admins()->count()), Column::text('sections', 'بخش‌ها')->value(fn (Role $r): string => in_array('*', $r->permissions ?? [], true) ? 'همه بخش‌ها' : collect($r->permissions)->map(fn (string $p): string => Permissions::ALL[explode('.', $p)[0]]['label'] ?? '')->unique()->filter()->implode('، '))->secondary()];
    }

    public function dependents(Model $record): array
    {
        return ['مدیر' => Admin::query()->where('role_id', $record->getKey())->count()];
    }

    public function trash(Model $record): void
    {
        if ($record->getAttribute('is_system')) {
            throw new ShopException('نقش پیش‌فرض سیستم حذف نمی‌شود.');
        }
        $record->delete();
    }

    public function toggle(Model $record, bool $active): void
    {
        if ($record->getAttribute('slug') === 'super') {
            throw new ShopException('نقش مدیر کل خاموش نمی‌شود.');
        }
        $record->update(['is_active' => $active]);
    }

    public function duplicated(Model $copy, Model $original): void
    {
        $copy->update(['is_system' => false]);
    }

    public static function duplicable(): bool
    {
        return false;
    }
}
