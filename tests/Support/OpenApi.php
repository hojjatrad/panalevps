<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Assert;
use Throwable;

/** پاسخ واقعی API را با مستندات OpenAPI می‌سنجد: فیلد جاافتاده، فیلد مستندنشده و نوع اشتباه همگی خطا هستند. */
final class OpenApi
{
    /** @var array<string,true> مسیرهایی که دست‌کم یک پاسخ موفق داشته‌اند */
    public static array $seen = [];

    /** @param array<string,mixed> $document */
    public function __construct(private readonly array $document) {}

    public function check(string $method, string $path, int $status, mixed $json): void
    {
        $method = strtolower($method);
        $operation = $this->document['paths'][$path][$method] ?? null;
        Assert::assertNotNull($operation, "{$method} {$path} در مستندات نیست");
        // سفارش پرداخت‌شده از درگاه ۲۰۱ و از کیف پول ۲۰۰ برمی‌گرداند؛ هر دو یک ساختار دارند
        $response = $operation['responses'][(string) $status] ?? ($status === 201 ? $operation['responses']['200'] ?? null : null);
        Assert::assertNotNull($response, "پاسخ {$status} برای {$method} {$path} مستند نشده: ".json_encode($json, JSON_UNESCAPED_UNICODE));
        if ($status < 300) {
            self::$seen[$method.' '.$path] = true;
        }
        if (! isset($response['content']['application/json'])) {
            return; // پاسخ فایل است
        }
        $this->validate($response['content']['application/json']['schema'], $json, "{$method} {$path} {$status}", $status >= 400);
    }

    /** @param array<string,mixed> $schema */
    private function validate(array $schema, mixed $value, string $at, bool $loose = false): void
    {
        if (isset($schema['$ref'])) {
            $schema = $this->document['components']['schemas'][basename($schema['$ref'])];
        }
        if (isset($schema['anyOf'])) {
            if ($value === null) {
                return;
            }
            $schema = $this->document['components']['schemas'][basename($schema['anyOf'][0]['$ref'])];
        }
        $types = (array) ($schema['type'] ?? []);
        if ($types === []) {
            return;
        }
        $ok = match (true) {
            $value === null => in_array('null', $types, true), is_bool($value) => in_array('boolean', $types, true), is_int($value) => array_intersect(['integer', 'number'], $types) !== [], is_float($value) => in_array('number', $types, true),
            is_string($value) => in_array('string', $types, true), default => ($value === [] && array_intersect(['array', 'object'], $types) !== []) || in_array(array_is_list((array) $value) ? 'array' : 'object', $types, true),
        };
        Assert::assertTrue($ok, "{$at}: نوع ".json_encode($value, JSON_UNESCAPED_UNICODE).' باید '.implode('|', $types).' باشد');
        if (isset($schema['enum'])) {
            Assert::assertContains($value, $schema['enum'], "{$at}: مقدار مستندنشده");
        }
        if ($value !== null && ($schema['format'] ?? '') === 'date-time') {
            try {
                Assert::assertNotSame(0, CarbonImmutable::parse($value)->year);
                Assert::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/', $value, "{$at}: زمان");
            } catch (Throwable) {
                Assert::fail("{$at}: زمان نامعتبر {$value}");
            }
        }
        if (in_array('array', $types, true) && is_array($value)) {
            foreach ($value as $i => $item) {
                $this->validate($schema['items'], $item, "{$at}[{$i}]", $loose);
            }
        } elseif (isset($schema['properties']) && is_array($value)) {
            foreach ($schema['required'] ?? [] as $name) {
                Assert::assertArrayHasKey($name, $value, "{$at}: فیلد {$name} نیامده است");
            }
            foreach ($value as $name => $item) {
                if (! isset($schema['properties'][$name])) {
                    Assert::assertTrue($loose, "{$at}: فیلد {$name} در مستندات نیست");

                    continue;
                }
                $this->validate($schema['properties'][$name], $item, "{$at}.{$name}", $loose);
            }
        }
    }
}
