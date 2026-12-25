<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use InvalidArgumentException;

/**
 * نوشتن کوتاه مستندات OpenAPI با آرایه PHP.
 *
 * نوع‌ها: string، integer، number، boolean، datetime، uri، uuid، object، any، enum:a,b و #نام برای ارجاع.
 * پسوند ? یعنی ممکن است null باشد و پسوند [] یعنی فهرست. توضیح بعد از | می‌آید.
 * آرایه کلیددار یعنی شیء (کلید با پسوند ? اختیاری است) و آرایه تک‌عضوی یعنی فهرستی از همان شیء.
 */
final class Spec
{
    /** @var array<string,mixed> */
    private array $document;

    /** @param array<string,mixed> $security */
    public function __construct(string $title, string $version, string $description, string $server, array $security)
    {
        $this->document = [
            'openapi' => '3.1.0', 'info' => ['title' => $title, 'version' => $version, 'description' => $description], 'servers' => [['url' => $server]], 'tags' => [], 'paths' => [],
            'components' => ['securitySchemes' => ['key' => $security], 'schemas' => []], 'security' => [['key' => []]],
        ];
        $this->schema('Error', ['message' => 'string|متن فارسی قابل نمایش به کاربر', 'error' => 'string|کد ثابت خطا برای تصمیم‌گیری برنامه', 'errors?' => 'object|خطای هر فیلد (فقط در اعتبارسنجی)']);
    }

    public function tag(string $name, string $description = ''): self
    {
        $this->document['tags'][] = array_filter(['name' => $name, 'description' => $description]);

        return $this;
    }

    /** @param array<int|string,mixed> $shape */
    public function schema(string $name, array $shape, string $description = ''): self
    {
        $this->document['components']['schemas'][$name] = [...self::shape($shape), ...($description !== '' ? ['description' => $description] : [])];

        return $this;
    }

    /** @param array<string,mixed> $schema ساختار آماده JSON Schema */
    public function raw(string $name, array $schema): self
    {
        $this->document['components']['schemas'][$name] = $schema;

        return $this;
    }

    /** @param array<string,mixed> $payload */
    public function webhook(string $name, string $summary, array $payload): self
    {
        $this->document['webhooks'][$name]['post'] = ['summary' => $summary, 'requestBody' => ['content' => ['application/json' => ['schema' => self::shape($payload)]]], 'responses' => ['200' => ['description' => 'هر پاسخ ۲xx یعنی رسید']]];

        return $this;
    }

    /**
     * @param  array{summary:string, tag:string, description?:string, query?:array<string,mixed>, body?:array<int|string,mixed>|string, file?:string, returns?:mixed, status?:int, errors?:array<int,string>, public?:bool, actions?:list<string>, sample?:array<string,mixed>, binary?:string}  $o
     */
    public function on(string $method, string $path, array $o): self
    {
        preg_match_all('/\{(\w+)\}/', $path, $names);
        $parameters = array_map(fn (string $n): array => ['name' => $n, 'in' => 'path', 'required' => true, 'schema' => ['type' => $n === 'id' ? 'integer' : 'string', ...(isset($o['actions']) && $n === 'action' ? ['enum' => $o['actions']] : [])]], $names[1]);
        foreach ($o['query'] ?? [] as $name => $type) {
            $schema = self::shape($type);
            $parameters[] = array_filter(['name' => rtrim($name, '?'), 'in' => 'query', 'required' => ! str_ends_with($name, '?'), 'description' => $schema['description'] ?? null, 'schema' => array_diff_key($schema, ['description' => 1])], fn ($v): bool => $v !== null);
        }
        // binary یعنی پاسخ یک فایل است، نه JSON؛ مثل application/pdf
        $content = isset($o['binary']) ? [$o['binary'] => ['schema' => ['type' => 'string', 'format' => 'binary']]] : ['application/json' => ['schema' => self::shape($o['returns'] ?? ['ok' => 'boolean'])]];
        $responses = [(string) ($o['status'] ?? 200) => ['description' => 'موفق', 'content' => $content]];
        $errors = ($o['errors'] ?? []) + (empty($o['public']) ? [401 => 'توکن نیست یا باطل شده است'] : []) + (isset($o['body']) || isset($o['query']) || $names[1] !== [] ? [422 => 'ورودی نامعتبر یا کاری که الان ممکن نیست'] : []) + ($names[1] !== [] ? [404 => 'پیدا نشد'] : []) + [429 => 'درخواست بیش از حد'];
        ksort($errors);
        foreach ($errors as $status => $text) {
            $responses[(string) $status] = ['description' => $text, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
        }
        $operation = array_filter(['tags' => [$o['tag']], 'summary' => $o['summary'], 'description' => $o['description'] ?? null, 'parameters' => $parameters, 'responses' => $responses], fn ($v): bool => $v !== null && $v !== []);
        if (isset($o['body'])) {
            $schema = self::shape($o['body']);
            if (isset($o['file'])) {
                $schema['properties'][$o['file']] = ['type' => 'string', 'format' => 'binary'];
            }
            $operation['requestBody'] = ['required' => isset($schema['$ref']) || ($schema['required'] ?? []) !== [], 'content' => [isset($o['file']) ? 'multipart/form-data' : 'application/json' => array_filter(['schema' => $schema, 'example' => $o['sample'] ?? null])]];
        }
        if (! empty($o['public'])) {
            $operation['security'] = [];
        }
        $this->document['paths'][$path][strtolower($method)] = $operation;

        return $this;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->document;
    }

    /** @return array<string,mixed> */
    public static function shape(mixed $shape): array
    {
        if (is_string($shape)) {
            return self::scalar($shape);
        }
        if (! is_array($shape) || $shape === []) {
            throw new InvalidArgumentException('ساختار مستندات نامعتبر است.');
        }
        if (array_is_list($shape)) {
            return ['type' => 'array', 'items' => self::shape($shape[0])];
        }
        $properties = $required = [];
        foreach ($shape as $key => $type) {
            $name = rtrim((string) $key, '?');
            $properties[$name] = self::shape($type);
            if ($name === $key) {
                $required[] = $name;
            }
        }

        return array_filter(['type' => 'object', 'properties' => $properties, 'required' => $required], fn ($v): bool => $v !== []);
    }

    /** @return array<string,mixed> */
    private static function scalar(string $text): array
    {
        [$type, $description] = array_pad(explode('|', $text, 2), 2, '');
        $extra = $description !== '' ? ['description' => $description] : [];
        if (str_ends_with($type, '[]')) {
            return ['type' => 'array', 'items' => self::scalar(substr($type, 0, -2)), ...$extra];
        }
        $nullable = str_ends_with($type, '?');
        $type = rtrim($type, '?');
        if (str_starts_with($type, '#')) {
            $ref = ['$ref' => '#/components/schemas/'.substr($type, 1)];

            return $nullable ? ['anyOf' => [$ref, ['type' => 'null']], ...$extra] : [...$ref, ...$extra];
        }
        if ($type === 'any') {
            return $extra;
        }
        $schema = match (true) {
            str_starts_with($type, 'enum:') => ['type' => 'string', 'enum' => explode(',', substr($type, 5))],
            $type === 'datetime' => ['type' => 'string', 'format' => 'date-time'], in_array($type, ['uri', 'uuid'], true) => ['type' => 'string', 'format' => $type],
            in_array($type, ['string', 'integer', 'number', 'boolean', 'object'], true) => ['type' => $type],
            default => throw new InvalidArgumentException('نوع ناشناخته در مستندات: '.$type),
        };
        if ($nullable) {
            $schema['type'] = [$schema['type'], 'null'];
            isset($schema['enum']) && $schema['enum'][] = null;
        }

        return [...$schema, ...$extra];
    }
}
