<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * کلاس محصول (اقتصادی، ویژه، و هر کلاس بعدی)، قیمت پایه‌ی هر گیگ برای هر کلاس روی نماینده،
 * و رمز قابل‌نمایش پنل نماینده.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_classes', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 60);
            $t->integer('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        $now = now();
        DB::table('product_classes')->insert([
            ['name' => 'اقتصادی', 'sort' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'ویژه', 'sort' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::table('products', function (Blueprint $t): void {
            $t->foreignId('product_class_id')->nullable()->after('category_id')->constrained('product_classes')->nullOnDelete();
        });

        // شکل: {"<id کلاس>": قیمت پایه‌ی هر گیگ}
        Schema::table('resellers', function (Blueprint $t): void {
            $t->json('class_rates')->nullable();
        });

        Schema::table('admins', function (Blueprint $t): void {
            $t->text('panel_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admins', fn (Blueprint $t) => $t->dropColumn('panel_password'));
        Schema::table('resellers', fn (Blueprint $t) => $t->dropColumn('class_rates'));
        Schema::table('products', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('product_class_id');
        });
        Schema::dropIfExists('product_classes');
    }
};
