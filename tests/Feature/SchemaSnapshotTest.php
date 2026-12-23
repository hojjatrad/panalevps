<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\System\SchemaSnapshot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** به‌روزرسانی ناموفق باید ساختار دیتابیس را هم دقیقاً به شکل قبل برگرداند. */
final class SchemaSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_half_applied_migrations_are_undone(): void
    {
        DB::rollBack(); // DDL در MySQL تراکنش تست را می‌بندد
        $migrations = DB::table('migrations')->count();
        $columns = Schema::getColumnListing('categories');
        $snapshot = SchemaSnapshot::take();
        try {
            Schema::create('new_in_version', fn (Blueprint $table) => $table->id());
            Schema::table('categories', fn (Blueprint $table) => $table->string('added_by_update')->default('x'));
            Schema::disableForeignKeyConstraints();
            Schema::drop('faqs');
            Schema::enableForeignKeyConstraints();
            DB::table('migrations')->insert(['migration' => '2030_01_01_000000_new', 'batch' => 99]);
        } finally {
            $changed = $snapshot->restore();
        }

        $this->assertContains('new_in_version', $changed);
        $this->assertContains('categories', $changed);
        $this->assertContains('faqs', $changed);
        $this->assertFalse(Schema::hasTable('new_in_version'));
        $this->assertTrue(Schema::hasTable('faqs'));
        $this->assertSame($columns, Schema::getColumnListing('categories'));
        $this->assertSame($migrations, DB::table('migrations')->count());
        $this->assertSame([], $snapshot->restore(), 'بعد از برگشت نباید هیچ تفاوتی مانده باشد');
    }
}
