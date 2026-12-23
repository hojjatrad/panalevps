<?php

declare(strict_types=1);

namespace App\Services\System;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * عکس ساختار دیتابیس پیش از به‌روزرسانی. DDL در MySQL قابل rollback نیست؛ پس اگر migration نسخه تازه وسط کار بشکند،
 * فقط جدول‌هایی که ساختارشان عوض شده با تعریف قبلی دوباره ساخته می‌شوند و داده آن‌ها از بکاپ برمی‌گردد.
 */
final class SchemaSnapshot
{
    /**
     * @param  array<string,list<string>>  $tables  نام جدول و دستورهای ساخت آن
     * @param  list<array<string,mixed>>  $migrations
     */
    private function __construct(private readonly array $tables, private readonly array $migrations) {}

    public static function take(): self
    {
        $table = self::migrationsTable();

        return new self(self::read(), Schema::hasTable($table) ? array_values(DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all()) : []);
    }

    /** @return list<string> جدول‌هایی که تغییر کرده بودند و به شکل قبل برگشتند؛ خالی هستند و باید از بکاپ پر شوند */
    public function restore(): array
    {
        $now = self::read();
        $changed = array_keys(array_filter($now, fn (array $sql, string $name): bool => self::shape($this->tables[$name] ?? []) !== self::shape($sql), ARRAY_FILTER_USE_BOTH));
        $missing = array_keys(array_diff_key($this->tables, $now));
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($changed as $name) {
                DB::statement('DROP TABLE '.self::quote($name));
            }
            foreach ([...$changed, ...$missing] as $name) {
                foreach ($this->tables[$name] ?? [] as $statement) {
                    DB::statement($statement);
                }
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        // migration‌های نسخه ناموفق دوباره «اجرا نشده» به حساب می‌آیند
        DB::table(self::migrationsTable())->delete();
        foreach (array_chunk($this->migrations, 200) as $rows) {
            DB::table(self::migrationsTable())->insert($rows);
        }

        return array_values(array_unique([...$changed, ...$missing]));
    }

    /** @return array<string,list<string>> */
    private static function read(): array
    {
        $tables = [];
        if (DB::getDriverName() === 'sqlite') {
            foreach (DB::select("select tbl_name, sql from sqlite_master where sql is not null and tbl_name not like 'sqlite_%' order by case type when 'table' then 0 else 1 end, name") as $row) {
                $tables[(string) $row->tbl_name][] = (string) $row->sql;
            }

            return $tables;
        }
        foreach (Schema::getTables(DB::getDatabaseName()) as $table) {
            $name = (string) $table['name'];
            $row = (array) DB::selectOne('SHOW CREATE TABLE '.self::quote($name));
            // شمارنده خودکار با هر فروش عوض می‌شود و جزو ساختار نیست
            $tables[$name] = [(string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? ''))];
        }

        return $tables;
    }

    /**
     * تعریف جدول برای مقایسه. MySQL 8 بعد از ساخت دوباره همان جدول، CHARACTER SET پیش‌فرض ستون‌ها را هم می‌نویسد؛
     * این تفاوت نوشتاری است، نه تغییر ساختار.
     *
     * @param  list<string>  $statements
     * @return list<string>
     */
    private static function shape(array $statements): array
    {
        return array_map(fn (string $sql): string => (string) preg_replace(['/ CHARACTER SET \w+/i', '/\s+/'], ['', ' '], $sql), $statements);
    }

    private static function migrationsTable(): string
    {
        $table = config('database.migrations');

        return (string) (is_array($table) ? $table['table'] : $table);
    }

    private static function quote(string $name): string
    {
        $mark = DB::getDriverName() === 'sqlite' ? '"' : '`';

        return $mark.str_replace($mark, $mark.$mark, $name).$mark;
    }
}
