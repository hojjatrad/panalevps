<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/** نگهبان هماهنگی مدل‌ها و جدول‌ها. */
final class SchemaTest extends TestCase
{
    /** @return list<class-string<Model>> */
    private function models(): array
    {
        $out = [];
        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! (new ReflectionClass($class))->isAbstract()) {
                $out[] = $class;
            }
        }

        return $out;
    }

    public function test_every_cast_has_a_column(): void
    {
        foreach ($this->models() as $class) {
            $model = new $class;
            $columns = Schema::getColumnListing($model->getTable());
            $this->assertNotEmpty($columns, $model->getTable());
            $this->assertSame([], array_values(array_diff(array_keys($model->getCasts()), $columns)), $class);
        }
    }

    public function test_new_models_know_the_database_defaults(): void
    {
        foreach ($this->models() as $class) {
            $model = new $class;
            foreach (Schema::getColumns($model->getTable()) as $column) {
                $default = $column['default'];
                if ($default === null || strtoupper((string) $default) === 'NULL' || $column['auto_increment'] || str_contains(strtolower((string) $default), 'current_timestamp')) {
                    continue;
                }
                $this->assertArrayHasKey($column['name'], $model->getAttributes(), "{$class}: مقدار پیش‌فرض «{$column['name']}» در مدل نیست");
            }
        }
    }
}
