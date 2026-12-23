<?php

declare(strict_types=1);

namespace App\Panel;

use App\Core\Support\Fa;
use App\Telegram\Support\Screen;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/** تعریف یک فیلد فرم. فرم‌های پنل، تنظیمات، کلید درگاه‌ها و نصب‌کننده همگی از همین تعریف ساخته می‌شوند. */
final class Field
{
    public const MASK = '••••••••';

    /** @var array<string,mixed> */
    private array $attributes = [];

    /** @var list<mixed> */
    private array $rules = [];

    /** @var Closure|array<int|string,mixed>|null */
    private Closure|array|null $options = null;

    private bool $required = false;

    private bool $virtual = false;

    private function __construct(public readonly string $type, public readonly string $name, public readonly string $label) {}

    public static function make(string $type, string $name, string $label): self
    {
        $field = new self($type, $name, $label);
        $field->rules = match ($type) {
            'text', 'icon' => ['string', 'max:255'],
            // کلید گزینه‌ها گاهی عدد است (مثل شناسه ربات)، پس نوع متن اجباری نیست؛ درستی با قانون in سنجیده می‌شود
            'select' => ['max:255'],
            'textarea', 'html' => ['string', 'max:4096'],
            'secret' => ['string', 'max:5000'],
            // فقط فایل آپلودشده، شناسه فایل تلگرام یا آدرس https؛ مسیر دلخواه می‌توانست فایل‌های سرور (مثل .env) را به ربات بکشاند
            'image' => ['string', 'max:300', 'regex:'.Screen::MEDIA],
            'number' => ['integer', 'min:0', 'max:4000000000'],
            'decimal' => ['numeric', 'min:0', 'max:999999999'],
            'money' => ['integer', 'min:0', 'max:100000000000'],
            'gb' => ['numeric', 'min:0', 'max:1000000'],
            'toggle' => ['boolean'],
            'color' => ['regex:/^#[0-9a-fA-F]{6}$/'],
            'emoji' => ['string', 'max:16'],
            'date' => ['date'],
            'relation' => ['integer'],
            'multi', 'tags', 'keyvalue', 'repeater' => ['array', 'max:500'],
            default => [],
        };

        return $field;
    }

    public static function text(string $name, string $label): self
    {
        return self::make('text', $name, $label);
    }

    public static function textarea(string $name, string $label): self
    {
        return self::make('textarea', $name, $label);
    }

    public static function html(string $name, string $label): self
    {
        return self::make('html', $name, $label);
    }

    public static function number(string $name, string $label): self
    {
        return self::make('number', $name, $label);
    }

    public static function decimal(string $name, string $label): self
    {
        return self::make('decimal', $name, $label);
    }

    public static function money(string $name, string $label): self
    {
        return self::make('money', $name, $label);
    }

    public static function gb(string $name, string $label): self
    {
        return self::make('gb', $name, $label);
    }

    public static function toggle(string $name, string $label): self
    {
        return self::make('toggle', $name, $label);
    }

    /** @param array<int|string,string>|Closure $options */
    public static function select(string $name, string $label, array|Closure $options): self
    {
        return self::make('select', $name, $label)->options($options);
    }

    /** @param array<int|string,string>|Closure $options */
    public static function multi(string $name, string $label, array|Closure $options): self
    {
        return self::make('multi', $name, $label)->options($options);
    }

    /** @param class-string<Model> $model */
    public static function relation(string $name, string $label, string $model, string $title = 'name', ?Closure $scope = null): self
    {
        return self::make('relation', $name, $label)->rules('exists:'.(new $model)->getTable().',id')->options(function () use ($model, $title, $scope): array {
            $query = $model::query();
            if ($scope !== null) {
                $scope($query);
            }

            return $query->limit(500)->pluck($title, 'id')->all();
        });
    }

    public static function user(string $name, string $label): self
    {
        return self::make('user', $name, $label)->rules('integer', 'exists:users,id');
    }

    public static function secret(string $name, string $label): self
    {
        return self::make('secret', $name, $label)->ltr();
    }

    public static function date(string $name, string $label): self
    {
        return self::make('date', $name, $label);
    }

    public static function color(string $name, string $label): self
    {
        return self::make('color', $name, $label);
    }

    public static function emoji(string $name, string $label = 'ایموجی'): self
    {
        return self::make('emoji', $name, $label);
    }

    public static function image(string $name, string $label): self
    {
        return self::make('image', $name, $label);
    }

    public static function tags(string $name, string $label): self
    {
        return self::make('tags', $name, $label);
    }

    /** @param list<self> $fields */
    public static function repeater(string $name, string $label, array $fields): self
    {
        $field = self::make('repeater', $name, $label);
        $field->attributes['fields'] = $fields;

        return $field;
    }

    /** @return list<self> فیلدهای مشترک زمان‌بندی وضعیت */
    public static function schedule(string $tab = 'زمان‌بندی'): array
    {
        return [
            self::toggle('is_active', 'فعال')->default(true)->help('با خاموش کردن، از دید کاربر پنهان می‌شود ولی اطلاعات آن می‌ماند.'),
            self::date('active_from', 'فعال از')->tab($tab)->help('خالی یعنی همین حالا'),
            self::date('active_until', 'فعال تا')->tab($tab)->help('خالی یعنی بدون پایان'),
        ];
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function rules(mixed ...$rules): self
    {
        $this->rules = [...$this->rules, ...array_values($rules)];

        return $this;
    }

    /** @param array<int|string,string>|Closure $options */
    public function options(array|Closure $options): self
    {
        $this->options = $options;

        return $this;
    }

    public function default(mixed $value): self
    {
        return $this->with('default', $value);
    }

    public function help(string $text): self
    {
        return $this->with('help', $text);
    }

    public function tab(string $tab): self
    {
        return $this->with('tab', $tab);
    }

    public function icon(string $icon): self
    {
        return $this->with('icon', $icon);
    }

    public function placeholder(string $text): self
    {
        return $this->with('placeholder', $text);
    }

    public function suffix(string $text): self
    {
        return $this->with('suffix', $text);
    }

    public function ltr(): self
    {
        return $this->with('ltr', true);
    }

    public function full(): self
    {
        return $this->with('full', true);
    }

    /** نمایش فیلد فقط وقتی فیلد دیگری یکی از این مقدارها را دارد. */
    public function showIf(string $field, mixed ...$values): self
    {
        return $this->with('showIf', ['field' => $field, 'values' => array_values($values)]);
    }

    public function with(string $key, mixed $value): self
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    /** فیلدی که ستون ندارد و خود Resource آن را ذخیره می‌کند. */
    public function virtual(): self
    {
        $this->virtual = true;

        return $this;
    }

    public function isVirtual(): bool
    {
        return $this->virtual;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    /** نسخه‌ای از فیلد با پیشوند نام؛ مثلاً کلیدهای درگاه داخل ستون config. */
    public function prefixed(string $prefix): self
    {
        $copy = new self($this->type, $prefix.$this->name, $this->label);
        [$copy->attributes, $copy->rules, $copy->options, $copy->required, $copy->virtual] = [$this->attributes, $this->rules, $this->options, $this->required, $this->virtual];
        if (isset($copy->attributes['showIf'])) {
            $copy->attributes['showIf']['field'] = $prefix.$copy->attributes['showIf']['field'];
        }

        return $copy;
    }

    public function getDefault(): mixed
    {
        return $this->attributes['default'] ?? ($this->type === 'toggle' ? false : null);
    }

    /** @return array<int|string,string> */
    public function resolveOptions(): array
    {
        return $this->options instanceof Closure ? ($this->options)() : ($this->options ?? []);
    }

    /** @return list<string> گزینه‌هایی که در کد ثابت‌اند؛ گزینه‌های خوانده‌شده از دیتابیس در مستندات نمی‌آیند */
    public function staticOptions(): array
    {
        return is_array($this->options) ? array_map(strval(...), array_keys($this->options)) : [];
    }

    /** @return list<self> */
    public function children(): array
    {
        return $this->attributes['fields'] ?? [];
    }

    public function note(): string
    {
        return implode('. ', array_filter([$this->label, isset($this->attributes['suffix']) ? 'واحد: '.$this->attributes['suffix'] : null, isset($this->attributes['help']) ? rtrim((string) $this->attributes['help'], '.') : null]));
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $out = ['type' => $this->type, 'name' => $this->name, 'label' => $this->label, 'required' => $this->required, ...Arr::except($this->attributes, ['fields'])];
        if ($this->options !== null) {
            $out['options'] = array_map(fn ($value, $label): array => ['value' => $value, 'label' => $label], array_keys($options = $this->resolveOptions()), array_values($options));
        }
        if (isset($this->attributes['fields'])) {
            $out['fields'] = array_map(fn (self $f): array => $f->toArray(), $this->attributes['fields']);
        }

        return $out;
    }

    /** @return array<string,list<mixed>> */
    public function validation(?Model $record = null): array
    {
        $rules = array_map(fn ($rule) => $rule instanceof Closure ? $rule($record) : $rule, $this->rules);
        if ($this->options !== null && $this->type === 'select') {
            $rules[] = 'in:'.implode(',', array_keys($this->resolveOptions()));
        }
        $conditional = isset($this->attributes['showIf']);
        $presence = $this->required && ! $conditional && ! ($this->type === 'secret' && $record !== null) ? 'required' : 'nullable';
        $out = [$this->name => [$presence, ...$rules]];
        foreach ($this->attributes['fields'] ?? [] as $child) {
            foreach ($child->validation() as $name => $childRules) {
                $out["{$this->name}.*.{$name}"] = $childRules;
            }
        }

        return $out;
    }

    /** مقدار دیتابیس به مقدار فرم؛ رمزها هرگز به مرورگر فرستاده نمی‌شوند. */
    public function hydrate(mixed $value): mixed
    {
        return match ($this->type) {
            'secret' => $value === null || $value === '' ? null : self::MASK,
            'gb' => $value === null ? null : round((float) $value / 1024 ** 3, 3),
            'date' => $value === null ? null : CarbonImmutable::parse($value)->toIso8601String(),
            'toggle' => (bool) $value,
            'multi', 'tags', 'repeater' => array_values((array) ($value ?? [])),
            default => $value,
        };
    }

    public function dehydrate(mixed $value): mixed
    {
        return match ($this->type) {
            'gb' => $value === null ? 0 : (int) round((float) $value * 1024 ** 3),
            'number', 'money', 'relation', 'user' => $value === null || $value === '' ? null : (int) $value,
            'decimal' => $value === null || $value === '' ? null : (float) $value,
            'date' => $value === null || $value === '' ? null : CarbonImmutable::parse((string) $value)->utc(),
            'toggle' => (bool) $value,
            'multi', 'tags', 'repeater' => array_values(array_filter((array) $value, fn ($v) => $v !== null && $v !== '')),
            'text' => $value === null ? null : (isset($this->attributes['ltr']) ? trim(Fa::en((string) $value)) : trim((string) $value)),
            default => $value,
        };
    }

    /** ارقام فارسی و جداکننده هزارگان را پیش از اعتبارسنجی پاک می‌کند. */
    public function clean(mixed $value): mixed
    {
        if ($this->type === 'select' && (is_int($value) || is_float($value))) {
            return (string) $value;
        }
        if (! is_string($value)) {
            return $value;
        }

        if (in_array($this->type, ['number', 'money', 'decimal', 'gb'], true)) {
            $value = str_replace([',', ' ', '٬'], '', Fa::en($value));
        }

        // صفر مقدار معتبر است و با «خالی» فرق دارد
        return $value === '' ? null : $value;
    }
}
