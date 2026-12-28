<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $t): void {
            $t->json('custom_permissions')->nullable()->after('role_id')->comment('دسترسی‌های اختصاصی؛ خالی یعنی طبق نقش');
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $t): void {
            $t->dropColumn('custom_permissions');
        });
    }
};
