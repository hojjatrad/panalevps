<?php

declare(strict_types=1);

namespace App\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/** ستون فهرست. متن نهایی همین‌جا فارسی می‌شود تا پنل وب، پنل داخل ربات و خروجی اکسل یک شکل باشند. */
final class Column
{
    private ?Closure $value = null;

    private ?string $sort = null;

    /** @var array<string|int, array{0:string,1:string}> */
    private array $states = [];

    private bool $secondary = false;

    private function __construct(public readonly string $type, public readonly string $name, public readonly string $label) {}

    public static function text(string $name, string $label): self
    {
        return new self('text', $name, $label);
    }

    /** متن چپ‌چین قابل کپی مثل کد و آدرس. */
    public static function code(string $name, string $label): self
    {
        return new self('code', $name, $label);
    }

    public static function money(string $name, string $label): self
    {
        return new self('money', $name, $label);
    }

    public static function number(string $name, string $label): self
    {
        return new self('number', $name, $label);
    }

    public static function bytes(string $name, string $label): self
    {
        return new self('bytes', $name, $label);
    }

    public static function date(string $name, string $label): self
    {
        return new self('date', $name, $label);
    }

    public static function color(string $name, string $label): self
    {
        return new self('color', $name, $label);
    }

    /** @param array<string|int, array{0:string,1:string}> $states مقدار => [متن، رنگ] */
    public static function badge(string $name, string $label, array $states = []): self
    {
        $column = new self('badge', $name, $label);
        $column->states = $states;

        return $column;
    }

    /** نوار درصد، مثل مصرف سرویس. */
    public static function progress(string $name, string $label): self
    {
        return new self('progress', $name, $label);
    }

    /** مقدار ستون از روی رکورد ساخته می‌شود. */
    public function value(Closure $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function sortable(?string $column = null): self
    {
        $this->sort = $column ?? $this->name;

        return $this;
    }

    /** در موبایل پنهان می‌شود. */
    public function secondary(): self
    {
        $this->secondary = true;

        return $this;
    }

    public function sortColumn(): ?string
    {
        return $this->sort;
    }

    public function raw(Model $model): mixed
    {
        $value = $this->value !== null ? ($this->value)($model) : data_get($model, $this->name);

        return $value instanceof DateTimeInterface ? Jalali::format($value) : ($value instanceof BackedEnum ? $value->value : $value);
    }

    /** مقدار خام برای API: مبلغ و حجم عدد، زمان ISO-8601 و وضعیت کد انگلیسی است. */
    public function plain(Model $model): mixed
    {
        $value = $this->value !== null ? ($this->value)($model) : data_get($model, $this->name);

        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc()->format('Y-m-d\\TH:i:s\\Z'), $value instanceof BackedEnum => $value->value, default => $value,
        };
    }

    /** @return array{t:string, v?:mixed, c?:string} */
    public function cell(Model $model): array
    {
        $value = $this->value !== null ? ($this->value)($model) : data_get($model, $this->name);
        if ($value instanceof BackedEnum && method_exists($value, 'label')) {
            return ['t' => $value->label(), 'c' => method_exists($value, 'color') ? $value->color() : 'slate'];
        }
        if ($this->type === 'badge') {
            [$text, $color] = $this->states[is_bool($value) ? (int) $value : (string) $value] ?? [(string) ($value ?? '—'), 'slate'];

            return ['t' => $text, 'c' => $color];
        }
        if ($value === null || $value === '') {
            return ['t' => '—'];
        }

        return match ($this->type) {
            'money' => ['t' => Fa::money((int) $value), 'c' => (int) $value < 0 ? 'rose' : ''],
            'number' => ['t' => Fa::number((float) $value, fmod((float) $value, 1.0) !== 0.0 ? 2 : 0)],
            'bytes' => ['t' => Fa::bytes((int) $value)],
            'date' => ['t' => $value instanceof DateTimeInterface ? Jalali::format($value) : (string) $value],
            'progress' => ['t' => Fa::digits((string) round((float) $value)).'٪', 'v' => min(100, max(0, (float) $value))],
            'color' => ['t' => (string) $value, 'v' => (string) $value],
            default => ['t' => (string) $value],
        };
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'name' => $this->name, 'label' => $this->label, 'sortable' => $this->sort !== null, 'secondary' => $this->secondary];
    }
}
