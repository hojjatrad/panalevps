<?php

declare(strict_types=1);

namespace App\Panel;

use App\Models\Admin;
use Closure;
use Illuminate\Database\Eloquent\Model;

/** عملیات ویژه روی یک یا چند رکورد؛ در پنل وب و پنل داخل ربات با همین تعریف اجرا می‌شود. */
final class Action
{
    /** @var list<Field> */
    private array $fields = [];

    private ?Closure $visible = null;

    private bool $bulk = false;

    private bool $row = true;

    private ?string $confirm = null;

    private string $style = 'default';

    private string $permission = 'edit';

    /** ورودی $run رکورد، مقدار فیلدها و مدیر است و پیام نتیجه (متن) یا داده (آرایه) برمی‌گرداند. */
    private function __construct(public readonly string $key, public readonly string $label, public readonly string $icon, private readonly Closure $run) {}

    public static function make(string $key, string $label, string $icon, Closure $run): self
    {
        return new self($key, $label, $icon, $run);
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = array_values($fields);

        return $this;
    }

    /** شرط نمایش برای هر رکورد. */
    public function visible(Closure $visible): self
    {
        $this->visible = $visible;

        return $this;
    }

    public function bulk(bool $only = false): self
    {
        $this->bulk = true;
        $this->row = ! $only;

        return $this;
    }

    public function confirm(string $text): self
    {
        $this->confirm = $text;

        return $this;
    }

    /** success، danger یا primary */
    public function style(string $style): self
    {
        $this->style = $style;

        return $this;
    }

    /** مجوز لازم؛ «بخش.عمل» یا فقط عمل از بخش خود Resource. */
    public function permission(string $permission): self
    {
        $this->permission = $permission;

        return $this;
    }

    public function permissionFor(string $section): string
    {
        return str_contains($this->permission, '.') ? $this->permission : $section.'.'.$this->permission;
    }

    public function isBulk(): bool
    {
        return $this->bulk;
    }

    public function isRow(): bool
    {
        return $this->row;
    }

    public function isVisible(Model $model): bool
    {
        return $this->visible === null || ($this->visible)($model);
    }

    /** @return list<Field> */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getConfirm(): ?string
    {
        return $this->confirm;
    }

    public function getStyle(): string
    {
        return $this->style;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return string|array<string,mixed>|null
     */
    public function run(Model $model, array $input, Admin $admin): string|array|null
    {
        return ($this->run)($model, $input, $admin);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'icon' => $this->icon, 'style' => $this->style, 'confirm' => $this->confirm, 'fields' => array_map(fn (Field $f): array => $f->toArray(), $this->fields)];
    }
}
