<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t): void {
            $t->foreignId('owner_reseller_id')->nullable()->after('bot_id')->constrained('resellers')->nullOnDelete()
                ->comment('نماینده‌ای که این محصول را خودش تعریف کرده؛ خالی یعنی محصول مدیر');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('owner_reseller_id');
        });
    }
};
