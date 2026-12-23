<?php

declare(strict_types=1);

namespace App\Panel;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** فیلتر فهرست با گزینه‌های ثابت یا از دیتابیس. */
final class Filter
{
    /**
     * @param  array<int|string,string>|Closure():array<int|string,string>  $options
     * @param  Closure(Builder<Model>, string):mixed|null  $apply
     */
    private function __construct(public readonly string $name, public readonly string $label, private readonly array|Closure $options, private readonly ?Closure $apply) {}

    /**
     * @param  array<int|string,string>|Closure():array<int|string,string>  $options
     * @param  Closure(Builder<Model>, string):mixed|null  $apply
     */
    public static function make(string $name, string $label, array|Closure $options, ?Closure $apply = null): self
    {
        return new self($name, $label, $options, $apply);
    }

    /** @return array<int|string,string> */
    public function options(): array
    {
        return $this->options instanceof Closure ? ($this->options)() : $this->options;
    }

    /** @param Builder<Model> $query */
    public function apply(Builder $query, string $value): void
    {
        if (! array_key_exists($value, $this->options())) {
            return;
        }
        $this->apply !== null ? ($this->apply)($query, $value) : $query->where($query->qualifyColumn($this->name), $value);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $options = $this->options();

        return ['name' => $this->name, 'label' => $this->label, 'options' => array_map(fn ($value, $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), array_values($options))];
    }
}
