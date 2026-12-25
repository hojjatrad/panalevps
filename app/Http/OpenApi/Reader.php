<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use Illuminate\Support\Str;

/** سند OpenAPI را به شکلی درمی‌آورد که صفحه مستندات فارسی نشان می‌دهد: جدول فیلدها، نمونه پاسخ و دستور curl. */
final class Reader
{
    /** نمونه مقدار برای فیلدهای آشنا؛ بقیه از روی نوع ساخته می‌شوند. */
    private const SAMPLES = [
        'id' => 12, 'ref' => 'wc-1001', 'code' => 'R7K2M9XQ', 'username' => 'vpn482913', 'password' => 'Kd7pQ2wX', 'name' => '۳۰ گیگ یک‌ماهه', 'title' => '۳۰ گیگ یک‌ماهه', 'label' => 'عنوان', 'message' => 'انجام شد.', 'price' => 150000, 'amount' => 150000, 'total' => 150000, 'subtotal' => 150000, 'balance' => 40000, 'days' => 30, 'gb' => 30, 'units' => 10,
        'used' => 5368709120, 'remaining' => 26843545600, 'percent' => 16.7, 'subscription_url' => 'https://example.com/sub/Xy12…', 'config' => 'vless://…', 'type' => 'vless', 'host' => 'de.example.com', 'port' => 443, 'country' => 'DE', 'phone' => '09121234567', 'access_token' => 'pva_…', 'refresh_token' => 'pvr_…', 'expires_in' => 3600, 'device_id' => 'a1b2c3', 'device_name' => 'Galaxy S24', 'platform' => 'android', 'app_version' => '1.4.0',
        'page' => 1, 'pages' => 4, 'per_page' => 50, 'quantity' => 1, 'wait' => 10, 'volume' => 32212254720, 'device_limit' => 2, 'max' => 2, 'gateway' => 'zarinpal', 'payable_rial' => 1500000, 'bot_link' => 'https://t.me/your_bot?start=web_…', 'coupon' => 'NOWRUZ', 'reference' => '20391', 'fee' => 0, 'due' => 150000, 'qr' => 'data:image/png;base64,…', 'txid' => '9f2c…', 'to' => '@username', 'body' => 'متن پیام',
    ];

    /** @param array<string,mixed> $document */
    public function __construct(private readonly array $document) {}

    /** @return list<array{name:string, id:string, description:string, operations:list<array<string,mixed>>}> */
    public function sections(): array
    {
        $groups = [];
        foreach ($this->document['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $groups[$operation['tags'][0]][] = $this->operation((string) $method, (string) $path, $operation);
            }
        }

        $out = [];
        foreach ($this->document['tags'] as $i => $tag) {
            $out[] = ['name' => (string) $tag['name'], 'id' => 's'.((int) $i + 1), 'description' => (string) ($tag['description'] ?? ''), 'operations' => $groups[$tag['name']] ?? []];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function webhooks(): array
    {
        $out = [];
        foreach ($this->document['webhooks'] ?? [] as $name => $hook) {
            $schema = $hook['post']['requestBody']['content']['application/json']['schema'];
            $out[] = ['name' => (string) $name, 'summary' => $hook['post']['summary'], 'rows' => $this->rows($schema), 'example' => $this->json($this->example($schema, 'event', (string) $name))];
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $o
     * @return array<string,mixed>
     */
    private function operation(string $method, string $path, array $o): array
    {
        $content = $o['requestBody']['content'] ?? [];
        $body = $content !== [] ? $content[array_key_first($content)]['schema'] : null;
        $ok = $errors = [];
        foreach ($o['responses'] as $status => $response) {
            $row = ['status' => (string) $status, 'text' => $response['description']];
            (int) $status < 300 ? $ok = ['status' => (string) $status, 'schema' => reset($response['content'])['schema']] : $errors[] = $row;
        }

        return [
            'method' => $method, 'path' => $path, 'id' => Str::slug($method.' '.str_replace(['/', '{', '}'], ' ', $path)), 'summary' => $o['summary'], 'html' => isset($o['description']) ? Str::markdown($o['description'], ['html_input' => 'strip']) : '', 'public' => ($o['security'] ?? null) === [],
            'params' => array_map(fn (array $p): array => ['name' => $p['name'], 'in' => $p['in'] === 'path' ? 'آدرس' : 'کوئری', 'type' => $this->label($p['schema']), 'required' => $p['required'], 'text' => $p['description'] ?? $this->choices($p['schema'])], $o['parameters'] ?? []),
            'body' => $body !== null ? $this->rows($body) : [], 'status' => $ok['status'] ?? '200', 'returns' => $this->rows($ok['schema'] ?? []), 'example' => $this->json($this->example($ok['schema'] ?? [])), 'errors' => $errors, 'curl' => $this->curl($method, $path, $o, $body, array_key_first($content), $content !== [] ? $content[array_key_first($content)]['example'] ?? null : null),
        ];
    }

    /**
     * @param  array<string,mixed>  $schema
     * @return list<array{name:string, type:string, required:bool, text:string, depth:int}>
     */
    private function rows(array $schema, int $depth = 0): array
    {
        $schema = $this->resolve($schema);
        if (($schema['type'] ?? '') === 'array') {
            $schema = $this->resolve($schema['items'] ?? []);
        }
        $out = [];
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $inner = $this->resolve($property);
            $out[] = ['name' => (string) $name, 'type' => $this->label($property), 'required' => in_array($name, $schema['required'] ?? [], true), 'text' => trim(($property['description'] ?? $inner['description'] ?? '').' '.$this->choices($inner)), 'depth' => $depth];
            if ($depth < 3 && (isset($inner['properties']) || isset($inner['items']))) {
                array_push($out, ...$this->rows($inner, $depth + 1));
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $schema */
    private function choices(array $schema): string
    {
        $values = array_filter($schema['enum'] ?? [], fn ($v): bool => $v !== null && $v !== '');

        return $values !== [] ? 'یکی از: '.implode('، ', $values) : '';
    }

    /** @param array<string,mixed> $schema */
    private function label(array $schema): string
    {
        $schema = $this->resolve($schema);
        $types = (array) ($schema['type'] ?? 'any');
        $base = (string) (array_values(array_diff($types, ['null']))[0] ?? 'any');
        $label = $base === 'array' ? $this->label($schema['items'] ?? []).'[]' : ($schema['format'] ?? $base);

        return $label.(in_array('null', $types, true) ? '?' : '');
    }

    /**
     * @param  array<string,mixed>  $schema
     * @return array<string,mixed>
     */
    private function resolve(array $schema): array
    {
        $extra = isset($schema['description']) ? ['description' => $schema['description']] : [];
        if (isset($schema['anyOf'])) {
            $inner = $this->resolve($schema['anyOf'][0]);

            return [...$inner, ...$extra, 'type' => [...(array) ($inner['type'] ?? 'object'), 'null']];
        }

        return isset($schema['$ref']) ? [...$this->document['components']['schemas'][basename((string) $schema['$ref'])], ...$extra] : $schema;
    }

    /** @param array<string,mixed> $schema */
    private function example(array $schema, string $name = '', string $event = '', int $depth = 0): mixed
    {
        $schema = $this->resolve($schema);
        $type = (string) (array_values(array_diff((array) ($schema['type'] ?? 'any'), ['null']))[0] ?? 'any');
        if (isset($schema['properties'])) {
            $out = [];
            foreach ($schema['properties'] as $key => $property) {
                $out[$key] = $event !== '' && $key === 'event' ? $event : $this->example($property, (string) $key, '', $depth + 1);
            }

            return $out;
        }
        if ($type === 'array') {
            return $depth < 5 ? [$this->example($schema['items'] ?? [], $name, '', $depth + 1)] : [];
        }
        $options = array_values(array_filter($schema['enum'] ?? [], fn ($v): bool => $v !== null && $v !== ''));

        return match (true) {
            $options !== [] => $options[0], ($schema['format'] ?? '') === 'date-time' => '2026-12-22T10:30:00Z', $type === 'boolean' => ! in_array($name, ['trashed', 'stale', 'is_test', 'is_file', 'disabled_by_support'], true),
            isset(self::SAMPLES[$name]) && ($type === 'any' || is_string(self::SAMPLES[$name]) === ($type === 'string')) => self::SAMPLES[$name], ($schema['format'] ?? '') === 'uuid' => '9c1f0c5e-2b7a-4c1e-9d3f-5a6b7c8d9e0f', ($schema['format'] ?? '') === 'uri' => 'https://example.com', ($schema['format'] ?? '') === 'binary' => '(file)',
            in_array($type, ['integer', 'number'], true) => str_ends_with($name, '_id') ? 7 : 0, $type === 'object' => (object) [], $type === 'string' => '…', default => null,
        };
    }

    /**
     * @param  array<string,mixed>  $o
     * @param  array<string,mixed>|null  $body
     * @param  array<string,mixed>|null  $sample
     */
    private function curl(string $method, string $path, array $o, ?array $body, ?string $type, ?array $sample): string
    {
        $url = $this->document['servers'][0]['url'].($path === '/' ? '' : strtr($path, ['{id}' => '12', '{ref}' => 'wc-1001', '{customer}' => 'wp-7', '{action}' => $o['parameters'][1]['schema']['enum'][0] ?? 'action']));
        $lines = ['curl'.($method === 'get' ? '' : ' -X '.strtoupper($method))." '{$url}'"];
        if (($o['security'] ?? null) !== []) {
            $lines[] = "-H 'Authorization: Bearer YOUR_TOKEN'";
        }
        if ($body !== null) {
            $resolved = $this->resolve($body);
            $required = array_intersect_key($resolved['properties'] ?? [], array_flip($resolved['required'] ?? []));
            $sample ??= $this->example([...$resolved, 'properties' => $required !== [] ? $required : array_slice($resolved['properties'] ?? [], 0, 2, true)]);
            if ($type === 'multipart/form-data') {
                foreach ((array) $sample as $key => $value) {
                    $lines[] = "-F '{$key}=".(is_scalar($value) && $value !== '(file)' ? $value : '@photo.jpg')."'";
                }
            } else {
                array_push($lines, "-H 'Content-Type: application/json'", "-d '".str_replace("'", "'\\''", $this->json($sample))."'");
            }
        }

        return implode(" \\\n  ", $lines);
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
