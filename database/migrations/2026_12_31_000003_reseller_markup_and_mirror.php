<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * درصد سود پیش‌فرض نماینده، حالت نمایش کل کاتالوگ ادمین، روشن/خاموش بودن محصول اختصاصی نماینده،
 * و درصد سود هر قیمت فروش در ربات نماینده.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $t): void {
            $t->unsignedSmallInteger('markup_percent')->nullable();
            $t->boolean('mirror_catalog')->default(false);
            $t->boolean('own_products_enabled')->default(true);
        });

        Schema::table('reseller_offers', function (Blueprint $t): void {
            $t->unsignedSmallInteger('markup_percent')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reseller_offers', fn (Blueprint $t) => $t->dropColumn('markup_percent'));
        Schema::table('resellers', fn (Blueprint $t) => $t->dropColumn(['markup_percent', 'mirror_catalog', 'own_products_enabled']));
    }
};
