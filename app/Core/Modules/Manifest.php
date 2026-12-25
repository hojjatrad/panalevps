<?php

declare(strict_types=1);

namespace App\Core\Modules;

use InvalidArgumentException;

/** محتوای اعتبارسنجی‌شده module.json. */
final class Manifest
{
    /**
     * @param  array<string,string>  $requires
     * @param  list<class-string>  $gateways
     * @param  list<class-string>  $panels
     */
    private function __construct(
        public readonly string $id, public readonly string $name, public readonly string $version, public readonly string $type,
        public readonly string $description, public readonly string $core, public readonly array $requires, public readonly string $namespace,
        public readonly ?string $provider, public readonly array $gateways, public readonly array $panels, public readonly bool $enabledByDefault,
        public readonly string $icon, public readonly string $color, public readonly string $author, public readonly ?string $warning, public readonly string $path, public readonly ?string $license = null,
    ) {}

    public static function load(string $path): self
    {
        $json = json_decode((string) @file_get_contents($path.'/module.json'), true);
        if (! is_array($json)) {
            throw new InvalidArgumentException('فایل module.json پیدا نشد یا معتبر نیست.');
        }

        return self::fromArray($json, $path);
    }

    /** @param array<string,mixed> $json */
    public static function fromArray(array $json, string $path): self
    {
        foreach (['id', 'name', 'version', 'namespace'] as $key) {
            if (! is_string($json[$key] ?? null) || $json[$key] === '') {
                throw new InvalidArgumentException("فیلد «{$key}» در module.json لازم است.");
            }
        }
        if (! preg_match('/^[a-z0-9][a-z0-9\-]{1,60}$/', $json['id'])) {
            throw new InvalidArgumentException('شناسه ماژول فقط می‌تواند حروف کوچک انگلیسی، عدد و خط تیره باشد.');
        }
        if (! preg_match('/^Modules\\\\[A-Za-z0-9_\\\\]+\\\\$/', $json['namespace'])) {
            throw new InvalidArgumentException('namespace ماژول باید با Modules\\ شروع و با \\ تمام شود.');
        }

        return new self(
            $json['id'], $json['name'], $json['version'], (string) ($json['type'] ?? 'feature'), (string) ($json['description'] ?? ''),
            (string) ($json['core'] ?? '*'), (array) ($json['requires'] ?? []), $json['namespace'], $json['provider'] ?? null,
            array_values((array) ($json['gateways'] ?? [])), array_values((array) ($json['panels'] ?? [])), (bool) ($json['enabled'] ?? true),
            (string) ($json['icon'] ?? 'puzzle-piece'), (string) ($json['color'] ?? 'slate'), (string) ($json['author'] ?? ''), $json['warning'] ?? null, $path, self::licenseServer($json['license'] ?? null),
        );
    }

    /** آدرس بررسی لایسنس؛ فقط ماژول‌های پولی آن را دارند و باید HTTPS باشد تا کلید در راه دیده نشود. */
    private static function licenseServer(mixed $url): ?string
    {
        if ($url === null || $url === '' || $url === false) {
            return null;
        }
        if (! is_string($url) || ! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('فیلد license در module.json باید یک آدرس HTTPS باشد.');
        }

        return $url;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'version' => $this->version, 'type' => $this->type, 'description' => $this->description,
            'core' => $this->core, 'requires' => $this->requires, 'icon' => $this->icon, 'color' => $this->color, 'author' => $this->author, 'warning' => $this->warning,
        ];
    }
}
